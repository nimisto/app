<?php

declare(strict_types=1);

namespace App\Controller\Api\Compat;

use App\Entity\User;
use App\Exception\DomainBlacklistedException;
use App\Exception\DomainConflictException;
use App\Exception\InvalidMasterIpException;
use App\Exception\FeatureNotAvailableException;
use App\Exception\PowerDnsException;
use App\Exception\QuotaExceededException;
use App\Exception\RecordValidationException;
use App\Exception\ZoneAlreadyExistsException;
use App\Exception\ZoneExistsOnServerException;
use App\Repository\NsGroupRepository;
use App\Repository\NsGroupServerRepository;
use App\Security\CompatAuthenticator;
use App\Security\CompatErrorResponse;
use App\Security\CompatSessionStore;
use App\Service\Dns\IdnNormalizer;
use App\Service\NsServerService;
use App\Service\RecordService;
use App\Service\UserGroupService;
use App\Service\ZoneService;
use App\Validator\DomainNameValidator;
use App\Validator\ValidationHelper;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Legacy DNSmanager-compatibility API: lets ISPmanager talk to Nimisto as if it
 * were an ISPsystem DNSmanager instance. Unlike the v1 REST API, this is a single
 * `/dnsmgr` endpoint that multiplexes every operation through a `func` query/POST
 * parameter and answers in DNSmanager's own XML envelope (`out=json` switches to a
 * JSON mirror). It does not extend {@see \App\Controller\Api\V1\AbstractApiController}
 * and shares none of the v1 response contract.
 *
 * Differences from v1:
 * - **Transport:** `func`-dispatched `/dnsmgr`, not REST resources; default
 *   response is XML (`<doc>`), JSON only when `out=json`.
 * - **Auth:** handled by {@see \App\Security\CompatAuthenticator} on the stateless
 *   `compat` firewall, not a Bearer key. `func=auth` logs in with
 *   username + password and is answered here by issuing an opaque token (returned
 *   as `<auth id>` and as the `nimisto_compat` cookie); every other func authenticates
 *   from that token (the `auth` parameter or the cookie) or from re-sent credentials.
 * - **Errors:** a DNSmanager `<error code type object><msg>` shape with numeric
 *   codes, not the v1 `{status:error,...}` envelope.
 * - **Identity:** zones are addressed by **domain name** (`elid`/`name`), not by
 *   opaque public id; this controller exposes no DNSSEC/admin surface.
 *
 * @see \App\Security\CompatAuthenticator auth for the compat firewall
 * @see ZoneService zone create/list/delete
 * @see RecordService record validation + persistence
 * @see docs/api/02-ispmanager-compatibility.md function + envelope reference
 */
class CompatController extends AbstractController
{
    public function __construct(
        private ZoneService $zoneService,
        private RecordService $recordService,
        private NsGroupRepository $nsGroupRepository,
        private NsGroupServerRepository $nsGroupServerRepository,
        private NsServerService $nsServerService,
        private CompatSessionStore $sessionStore,
        private UserGroupService $userGroupService,
        private LoggerInterface $logger,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * The first message of an error map, in English as everything on this surface.
     *
     * @param array<string, string> $errors field => translation key
     */
    private function firstMessage(array $errors): string
    {
        $key = reset($errors);

        return $key === false ? 'Validation failed.' : $this->translator->trans($key, [], null, 'en');
    }

    /**
     * Single compat entry point: routes on the `func` parameter to the matching
     * DNSmanager operation (`domain`, `domain.edit`, `domain.delete`, `domain.refresh`,
     * `domain.record*`, `dnsparam`, `slaveserver`) and renders XML or JSON per `out`.
     * `func=auth` issues a token here (see {@see authResponse}). `domain.edit` with a
     * `masterip` (or `dtype=slave`) creates a SLAVE zone that AXFRs from the ISPmanager
     * master, and `domain.refresh` forces that zone to re-transfer (self-creating it if
     * ISPmanager refreshes a domain it never pushed). The master IP is resolved from an
     * explicit parameter or, failing that, the request's own client IP - see
     * {@see clientMasterIp}. An unauthenticated request
     * gets a code-1 auth error, an unknown func a code-3 error. Always returns a
     * built XML/JSON `Response`, never throws to Symfony.
 *
 * This surface is part of API access, so every request - `func=auth` included -
 * requires the `api_access` feature (admins exempt) and is otherwise
 * refused with a code-1 auth error naming the reason. Requests are metered against
 * the account's budget, sharing one bucket with the v1 API
 * ({@see \App\EventSubscriber\ApiRateLimitSubscriber}).
     */
    #[Route('/dnsmgr', name: 'compat_api', methods: ['GET', 'POST'])]
    public function dispatch(Request $request): Response
    {
        $func = $this->param($request, 'func');
        $format = $this->param($request, 'out', 'xml');

        // Auth function is handled by CompatAuthenticator
        if ($func === 'auth') {
            return $this->authResponse($request, $format);
        }

        // All other functions require authentication
        $user = $this->getUser();
        if (!$user instanceof User) {
            // Log the request shape (key names only, never values) so an ISPmanager
            // build that carries auth in an unexpected way can be diagnosed from logs.
            $this->logger->info('compat: unauthenticated DNSmanager request', [
                'func' => $func,
                'query_keys' => array_keys($request->query->all()),
                'body_keys' => array_keys($request->request->all()),
                'cookies' => array_keys($request->cookies->all()),
                'has_auth_header' => $request->headers->has('authorization'),
            ]);

            return $this->compatError(1, 'auth', 'auth', 'Not authenticated.', $format, Response::HTTP_UNAUTHORIZED);
        }

        // Checked per request, not only at func=auth: a token issued while the
        // group still granted API access must stop working when it no longer does.
        if (!$this->hasApiAccess($user)) {
            return $this->featureRequiredError($format);
        }

        // Observability for the ISPmanager/DNSmanager federation: log the function
        // and parameter key names only (never values - they may carry the auth
        // token or record data) so the live request flow can be traced from logs.
        $this->logger->info('compat: DNSmanager request', [
            'func' => $func,
            'query_keys' => array_keys($request->query->all()),
            'body_keys' => array_keys($request->request->all()),
        ]);

        return match ($func) {
            'domain' => $this->domainList($request, $user, $format),
            'domain.edit' => $this->domainEdit($request, $user, $format),
            'domain.delete' => $this->domainDelete($request, $user, $format),
            'domain.refresh' => $this->domainRefresh($request, $user, $format),
            'domain.record' => $this->recordList($request, $user, $format),
            'domain.record.edit' => $this->recordEdit($request, $user, $format),
            'domain.record.delete' => $this->recordDelete($request, $user, $format),
            'dnsparam' => $this->dnsParam($request, $user, $format),
            'slaveserver' => $this->slaveServerList($format),
            default => $this->compatError(3, 'unknown', 'func', 'Unknown function: ' . $func, $format),
        };
    }

    /**
     * Render the `func=auth` response. The `compat` firewall has authenticated the
     * request from the username + password, so issue an opaque token (the DNSmanager
     * `<auth id>`) that the client replays on every subsequent call. The token is
     * returned both in the body and as the `nimisto_compat` cookie, since ISPmanager
     * builds differ on whether they echo the `<auth id>` as the `auth` parameter or
     * keep a cookie jar.
     */
    private function authResponse(Request $request, string $format): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->compatError(1, 'auth', 'auth', 'Authentication failed.', $format, Response::HTTP_UNAUTHORIZED);
        }

        if (!$this->hasApiAccess($user)) {
            return $this->featureRequiredError($format);
        }

        $token = $this->sessionStore->create($user->getId(), (string) $user->getCompatSecretHash());

        if ($format === 'json') {
            $response = $this->jsonResponse(['doc' => ['auth' => ['$id' => $token]]]);
        } else {
            $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
                . '<doc><auth id="' . htmlspecialchars($token, \ENT_XML1) . '"/></doc>';
            $response = new Response($xml, 200, ['Content-Type' => 'application/xml']);
        }

        $response->headers->setCookie(
            Cookie::create(CompatAuthenticator::COOKIE, $token)
                ->withPath('/')
                ->withSecure(true)
                ->withHttpOnly(true)
                ->withSameSite(Cookie::SAMESITE_LAX)
                ->withExpires(time() + 86400)
        );

        return $response;
    }

    // ---- Domain functions ----

    private function domainList(Request $request, User $user, string $format): Response
    {
        $result = $this->zoneService->getZonesForUser($user->getId(), 1, 10000, null);
        $zones = $result['zones'];

        $elements = [];
        foreach ($zones as $zone) {
            $el = [
                'name' => $zone['domain_name'],
                'dtype' => $zone['type'] ?? 'master',
                'dnssec' => 'off',
                'rnum' => '0',
            ];

            // Try to get record count
            try {
                $records = $this->recordService->getRecordsForZone($zone['domain_name'] . '.');
                $el['rnum'] = (string) count($records);
            } catch (PowerDnsException) {
                // Non-fatal
            }

            $elements[] = $el;
        }

        return $this->compatResponse($elements, $format);
    }

    private function domainEdit(Request $request, User $user, string $format): Response
    {
        $sok = $this->param($request, 'sok');
        $name = $this->param($request, 'name');

        // View mode (no sok) – return domain info
        if ($sok !== 'ok') {
            if ($name === '') {
                return $this->compatResponse([], $format);
            }

            $zone = $this->findUserZoneByName($user->getId(), $name);
            if ($zone === null) {
                return $this->compatError(2, 'notfound', 'domain', 'Domain not found: ' . $name, $format, Response::HTTP_NOT_FOUND);
            }

            return $this->compatResponse([[
                'name' => $zone['domain_name'],
                'dtype' => $zone['type'] ?? 'master',
                'email' => 'admin@' . $zone['domain_name'],
                'dnssec' => 'off',
            ]], $format);
        }

        // Create mode.
        // ISPmanager's ispdns_slave ends a full secondary sync with a trailing
        // domain.edit that carries an empty name (an off-by-one terminator in its
        // per-domain loop, sent once after the last real domain). It is not a real
        // domain - answer with a benign no-op so ISPmanager does not register a
        // spurious "Domain name is required" problem after every successful sync.
        if ($name === '') {
            return $this->compatOk($format);
        }

        // ISPmanager's secondary-DNS integration creates a SLAVE zone that AXFRs
        // from its own master; a request without any slave signal falls back to a
        // master zone (the records-pushed-via-API model). The master IP comes from
        // an explicit request parameter when present, otherwise from the request's
        // own client IP - the ISPmanager server is the master (see clientMasterIp()).
        $explicitMaster = $this->extractExplicitMaster($request);
        // A private master address still says "secondary", only not from where.
        $isSlave = $explicitMaster !== null
            || strtolower($this->param($request, 'dtype')) === 'slave'
            || $this->param($request, 'masterip') !== '';

        // domain.edit is idempotent: ISPmanager re-issues it for an existing zone.
        if ($this->findUserZoneByName($user->getId(), $name) !== null) {
            return $this->compatOk($format);
        }

        // Validate before creating (IDN-aware). The v1 API and web path validate
        // via DomainNameValidator; the compat path previously did not, so a
        // syntactically invalid name could reach PowerDNS sync.
        if (!DomainNameValidator::isValid(rtrim($name, '.'))) {
            return $this->compatError(4, 'value', 'domain', 'Domain name is not valid.', $format);
        }

        if ($isSlave) {
            return $this->createSlaveDomain($user, $name, $explicitMaster ?? $this->clientMasterIp($request), $format);
        }

        try {
            $this->zoneService->create($user, $name, null);
        } catch (ZoneAlreadyExistsException) {
            return $this->compatError(2, 'exists', 'domain', 'Domain already exists: ' . $name, $format, Response::HTTP_CONFLICT);
        } catch (DomainConflictException) {
            return $this->compatError(2, 'exists', 'domain', 'Domain overlaps an existing zone: ' . $name, $format, Response::HTTP_CONFLICT);
        } catch (ZoneExistsOnServerException $e) {
            return $this->compatError(2, 'exists', 'domain', 'Domain already exists on DNS server: ' . $e->getServerHostname(), $format, Response::HTTP_CONFLICT);
        } catch (QuotaExceededException) {
            return $this->compatError(2, 'value', 'domain', 'Domain quota exceeded for this account.', $format, Response::HTTP_CONFLICT);
        } catch (PowerDnsException $e) {
            $this->logger->error('Failed to create domain: {error}', ['error' => $e->getMessage(), 'domain' => $name]);

            return $this->compatError(5, 'internal', 'domain', 'An internal error occurred.', $format);
        }

        return $this->compatOk($format);
    }

    /**
     * Create a slave zone that AXFRs from the ISPmanager master, enforcing the
     * `slave_zones` feature. Renders the DNSmanager `<ok/>` on success.
     *
     * Both service-level refusals are caught and reworded for this surface: a
     * missing feature stays a code-2 `access` error and a non-public master
     * IP a code-4 `value` error on `masterip`, rather than falling through to
     * the generic code-5 `internal`.
     *
     * @param ?string $masterIp the already-resolved master IP (see
     *                          {@see extractExplicitMaster} / {@see clientMasterIp});
     *                          null means no usable master was found and yields a
     *                          `value` error
     */
    private function createSlaveDomain(User $user, string $name, ?string $masterIp, string $format): Response
    {
        if (!$user->isAdmin() && !$this->userGroupService->hasFeature($user->getId(), 'slave_zones')) {
            return $this->compatError(2, 'access', 'domain', 'Secondary (slave) DNS is not enabled for this account.', $format, Response::HTTP_FORBIDDEN);
        }

        if ($masterIp === null) {
            return $this->compatError(4, 'value', 'masterip', 'A valid master IP address is required for a slave zone.', $format);
        }

        try {
            $this->zoneService->createSlaveZone($user, $name, $masterIp, null);
        } catch (FeatureNotAvailableException) {
            // The service is the choke point for the same rule checked above; this
            // branch keeps the refusal a code-2 access error rather than letting the
            // \Throwable catch below report it as an internal failure.
            return $this->compatError(2, 'access', 'domain', 'Secondary (slave) DNS is not enabled for this account.', $format, Response::HTTP_FORBIDDEN);
        } catch (InvalidMasterIpException) {
            // Same backstop role as the branch above: firstValidIp() already
            // filters the masterip list through the shared rule, so this cannot
            // fire today. It is here so that if it ever does, the surface words
            // it as the masterip field error it is, instead of falling through
            // to the \Throwable catch and reporting a code-5 internal failure
            // for a value ISPmanager sent.
            return $this->compatError(4, 'value', 'masterip', 'A valid master IP address is required for a slave zone.', $format);
        } catch (ZoneAlreadyExistsException) {
            // Repeating the request for the caller's own zone is fine; another account's
            // zone is not, or ISPmanager would believe that the domain is served.
            return $this->findUserZoneByName($user->getId(), $name) !== null
                ? $this->compatOk($format)
                : $this->compatError(2, 'exists', 'domain', 'Domain already exists: ' . $name, $format, Response::HTTP_CONFLICT);
        } catch (ZoneExistsOnServerException $e) {
            return $this->compatError(2, 'exists', 'domain', 'Domain already exists on DNS server: ' . $e->getServerHostname(), $format, Response::HTTP_CONFLICT);
        } catch (DomainConflictException) {
            return $this->compatError(2, 'exists', 'domain', 'Domain overlaps an existing zone: ' . $name, $format, Response::HTTP_CONFLICT);
        } catch (QuotaExceededException) {
            return $this->compatError(2, 'value', 'domain', 'Domain quota exceeded for this account.', $format, Response::HTTP_CONFLICT);
        } catch (DomainBlacklistedException) {
            return $this->compatError(4, 'value', 'domain', 'This domain is not allowed.', $format);
        } catch (\InvalidArgumentException) {
            return $this->compatError(4, 'value', 'domain', 'Domain name is not valid.', $format);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to create slave domain: {error}', ['error' => $e->getMessage(), 'domain' => $name]);

            return $this->compatError(5, 'internal', 'domain', 'An internal error occurred.', $format);
        }

        return $this->compatOk($format);
    }

    /**
     * First usable master IP from a `masterip` value. ISPmanager sends the master
     * address as a comma-separated list (sometimes the same IP twice), so a plain
     * {@see filter_var} on the whole string would reject it.
     *
     * "Usable" excludes private and reserved ranges: the value becomes an
     * AXFR target for our nameservers, and an ISPmanager instance that reports its
     * own LAN address would otherwise have us probe internal hosts on TCP 53. A
     * list whose entries are all private yields null, which falls through to the
     * request's own public client IP – the address the zone can actually transfer
     * from ({@see clientMasterIp}).
     */
    private function firstValidIp(string $value): ?string
    {
        foreach (array_map('trim', explode(',', $value)) as $candidate) {
            if ($candidate !== '' && ValidationHelper::isPublicIpAddress($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Master IP taken from an explicit request parameter, or null when none is a
     * valid IP. ISPmanager builds differ on the key, so a few known aliases are
     * tried; each may carry a comma-separated list (see {@see firstValidIp}).
     */
    private function extractExplicitMaster(Request $request): ?string
    {
        foreach (['masterip', 'master', 'masterservers', 'masterserver', 'master_ip', 'ip'] as $key) {
            $ip = $this->firstValidIp($this->param($request, $key));
            if ($ip !== null) {
                return $ip;
            }
        }

        return null;
    }

    /**
     * The request's client IP when it is a usable public address, else null.
     * ISPmanager does not forward its master IP on `domain.refresh` /
     * `slaveserver.fix` for a pre-existing domain, but the request originates from
     * the ISPmanager server itself, so its public source IP is the master to AXFR
     * from. Private/loopback/proxy addresses are rejected (null) rather than used
     * to create a slave zone that could never transfer.
     */
    private function clientMasterIp(Request $request): ?string
    {
        $ip = $request->getClientIp();
        if ($ip !== null && ValidationHelper::isPublicIpAddress($ip)) {
            return $ip;
        }

        return null;
    }

    /**
     * `domain.refresh`: force the named slave zone(s) to re-transfer (AXFR) from
     * their master; a no-op for master zones. ISPmanager calls this after changing
     * records on its own master so the secondary picks them up immediately. The zone
     * normally already exists (from `domain.edit`), but ISPmanager's "Send to
     * DNSmanager" / `slaveserver.fix` issues `domain.refresh` for a pre-existing
     * domain it never pushed and without forwarding its master IP; in that case the
     * slave zone is created on demand, taking the master IP from an explicit
     * parameter or the request's client IP ({@see clientMasterIp}), then transferred.
     * `elid` (or `name`) is a single domain or a comma-separated list.
     */
    private function domainRefresh(Request $request, User $user, string $format): Response
    {
        $elid = $this->param($request, 'elid');
        if ($elid === '') {
            $elid = $this->param($request, 'name');
        }
        if ($elid === '') {
            return $this->compatError(4, 'missed', 'elid', 'Domain name is required.', $format);
        }

        foreach (array_filter(array_map('trim', explode(',', $elid))) as $domainName) {
            $zone = $this->findUserZoneByName($user->getId(), $domainName);

            // Self-heal: ISPmanager's "Send to DNSmanager" / slaveserver.fix issues
            // domain.refresh for a pre-existing domain without ever creating it on
            // the secondary, and without forwarding its master IP. Provision the
            // slave zone on demand: from an explicit master parameter if present,
            // otherwise from the request's own client IP (the ISPmanager server is
            // the AXFR master - see clientMasterIp()).
            if ($zone === null) {
                $masterIp = $this->extractExplicitMaster($request) ?? $this->clientMasterIp($request);
                if ($masterIp === null) {
                    // No usable master (no param and the client IP is not a public
                    // address). Log the request shape + client IP - no secrets - so
                    // the cause is visible from the logs.
                    $this->logger->warning('compat domain.refresh: domain not found and no usable master IP', [
                        'domain' => $domainName,
                        'client_ip' => $request->getClientIp(),
                        'query_keys' => array_keys($request->query->all()),
                        'body_keys' => array_keys($request->request->all()),
                    ]);

                    return $this->compatError(2, 'notexist', 'domain', 'Domain not found: ' . $domainName, $format, Response::HTTP_NOT_FOUND);
                }

                $created = $this->createSlaveDomain($user, $domainName, $masterIp, $format);
                if ($created->getStatusCode() !== Response::HTTP_OK) {
                    return $created; // surface feature-gate / validation / internal errors as-is
                }

                $zone = $this->findUserZoneByName($user->getId(), $domainName);
                if ($zone === null) {
                    continue; // created; transfer will run on PowerDNS's schedule
                }
            }

            if ($zone['status'] !== 'active') {
                return $this->compatError(2, 'access', 'domain', 'Domain is suspended: ' . $domainName, $format, Response::HTTP_FORBIDDEN);
            }

            try {
                $this->zoneService->retransferZone((int) $zone['id']);
            } catch (\Throwable $e) {
                $this->logger->error('Failed to refresh zone: {error}', ['error' => $e->getMessage(), 'domain' => $domainName]);

                return $this->compatError(5, 'internal', 'domain', 'Failed to refresh the domain.', $format);
            }
        }

        return $this->compatOk($format);
    }

    private function domainDelete(Request $request, User $user, string $format): Response
    {
        $elid = $this->param($request, 'elid');

        if ($elid === '') {
            return $this->compatError(4, 'missed', 'elid', 'Domain name is required.', $format);
        }

        $zone = $this->findUserZoneByName($user->getId(), $elid);
        if ($zone === null) {
            return $this->compatError(2, 'notfound', 'domain', 'Domain not found: ' . $elid, $format, Response::HTTP_NOT_FOUND);
        }
        if ($zone['status'] !== 'active') {
            return $this->compatError(2, 'access', 'domain', 'Domain is suspended: ' . $elid, $format, Response::HTTP_FORBIDDEN);
        }

        try {
            $this->zoneService->delete((int) $zone['id']);
        } catch (PowerDnsException $e) {
            $this->logger->error('Failed to delete domain: {error}', ['error' => $e->getMessage(), 'domain' => $elid]);

            return $this->compatError(5, 'internal', 'domain', 'An internal error occurred.', $format);
        }

        return $this->compatOk($format);
    }

    // ---- Record functions ----

    private function recordList(Request $request, User $user, string $format): Response
    {
        $elid = $this->param($request, 'elid');

        if ($elid === '') {
            return $this->compatError(4, 'missed', 'elid', 'Domain name is required.', $format);
        }

        $zone = $this->findUserZoneByName($user->getId(), $elid);
        if ($zone === null) {
            return $this->compatError(2, 'notfound', 'domain', 'Domain not found: ' . $elid, $format, Response::HTTP_NOT_FOUND);
        }

        $pdnsName = $zone['domain_name'] . '.';

        try {
            $records = $this->recordService->getRecordsForZone($pdnsName);
        } catch (PowerDnsException $e) {
            return $this->compatError(5, 'internal', 'record', 'Failed to load records.', $format);
        }

        $elements = [];
        foreach ($records as $record) {
            $priority = '';
            if (in_array($record['type'], ['MX', 'SRV'], true)) {
                $priority = (string) ($record['fields']['priority'] ?? '');
            }

            $elements[] = [
                'rkey' => $record['id'],
                'name' => $record['name'],
                'type' => $record['type'],
                'ttl' => (string) $record['ttl'],
                'value' => $record['content'],
                'prio' => $priority,
            ];
        }

        return $this->compatResponse($elements, $format);
    }

    private function recordEdit(Request $request, User $user, string $format): Response
    {
        $sok = $this->param($request, 'sok');

        if ($sok !== 'ok') {
            return $this->compatResponse([], $format);
        }

        $elid = $this->param($request, 'elid');

        if ($elid === '') {
            return $this->compatError(4, 'missed', 'elid', 'Domain name is required.', $format);
        }

        $zone = $this->findUserZoneByName($user->getId(), $elid);
        if ($zone === null) {
            return $this->compatError(2, 'notfound', 'domain', 'Domain not found: ' . $elid, $format, Response::HTTP_NOT_FOUND);
        }
        if ($zone['status'] !== 'active') {
            return $this->compatError(2, 'access', 'domain', 'Domain is suspended: ' . $elid, $format, Response::HTTP_FORBIDDEN);
        }

        $pdnsName = $zone['domain_name'] . '.';
        $type = strtoupper($this->param($request, 'type'));
        $name = $this->param($request, 'name', '@');
        $ttl = (int) $this->param($request, 'ttl', '3600');
        $rkey = $this->param($request, 'rkey');

        // Build content based on type and compat parameters
        $fields = $this->compatParamsToFields($type, $request);

        $canManageNs = $user->isAdmin();

        $errors = $this->recordService->validateRecord($type, $name, $ttl, $fields, $pdnsName, $canManageNs);
        if ($errors !== []) {
            $firstError = $this->firstMessage($errors);

            return $this->compatError(4, 'validation', 'record', $firstError, $format);
        }

        $content = $this->recordService->buildContent($type, $fields);

        try {
            if ($rkey !== '') {
                // Update existing record
                $this->recordService->updateRecord($pdnsName, $rkey, $name, $type, $ttl, $content, $canManageNs);
            } else {
                // Create new record (enforce the record quota on the compat path too)
                $this->recordService->createRecord($pdnsName, $type, $name, $ttl, $content, $user->getId(), $canManageNs);
            }
        } catch (RecordValidationException $e) {
            $firstError = $this->firstMessage($e->getErrors());

            return $this->compatError(4, 'validation', 'record', $firstError, $format);
        } catch (QuotaExceededException) {
            return $this->compatError(2, 'value', 'record', 'Record quota exceeded for this account.', $format, Response::HTTP_CONFLICT);
        } catch (PowerDnsException $e) {
            $this->logger->error('Failed to save record: {error}', ['error' => $e->getMessage(), 'domain' => $elid]);

            return $this->compatError(5, 'internal', 'record', 'An internal error occurred.', $format);
        }

        return $this->compatOk($format);
    }

    private function recordDelete(Request $request, User $user, string $format): Response
    {
        $elid = $this->param($request, 'elid');
        $rkey = $this->param($request, 'rkey');

        if ($elid === '' || $rkey === '') {
            return $this->compatError(4, 'missed', 'param', 'Domain name and record key are required.', $format);
        }

        $zone = $this->findUserZoneByName($user->getId(), $elid);
        if ($zone === null) {
            return $this->compatError(2, 'notfound', 'domain', 'Domain not found: ' . $elid, $format, Response::HTTP_NOT_FOUND);
        }
        if ($zone['status'] !== 'active') {
            return $this->compatError(2, 'access', 'domain', 'Domain is suspended: ' . $elid, $format, Response::HTTP_FORBIDDEN);
        }

        $pdnsName = $zone['domain_name'] . '.';

        try {
            $this->recordService->deleteRecord($pdnsName, $rkey, $user->isAdmin());
        } catch (RecordValidationException $e) {
            $firstError = $this->firstMessage($e->getErrors());

            return $this->compatError(4, 'validation', 'record', $firstError, $format);
        } catch (PowerDnsException $e) {
            return $this->compatError(5, 'internal', 'record', 'Failed to delete record.', $format);
        }

        return $this->compatOk($format);
    }

    // ---- System functions ----

    private function dnsParam(Request $request, User $user, string $format): Response
    {
        // Return nameserver info for the user's default NS group. The default group is
        // the first active group, matching ZoneService::create()'s group resolution.
        $defaultGroup = $this->nsGroupRepository->findActive()[0] ?? null;
        $servers = [];

        if ($defaultGroup !== null) {
            $groupServers = $this->nsGroupServerRepository->findServersByGroupId((int) $defaultGroup['id']);
            $servers = array_map(fn(array $s): string => rtrim($s['hostname'], '.'), $groupServers);
        }

        $data = [];
        foreach ($servers as $i => $hostname) {
            $data['ns' . ($i + 1)] = $hostname;
        }
        $data['email'] = 'admin@' . ($user->getEmail() ? explode('@', $user->getEmail())[1] : 'example.com');

        return $this->compatResponse([$data], $format);
    }

    private function slaveServerList(string $format): Response
    {
        $servers = $this->nsServerService->getAllServers();
        $elements = [];

        foreach ($servers as $server) {
            if (!(bool) $server['is_active']) {
                continue;
            }
            $elements[] = [
                'name' => $server['hostname'],
                'ip' => $server['ip_address'],
            ];
        }

        return $this->compatResponse($elements, $format);
    }

    // ---- Helpers ----

    /**
     * @return array<string, mixed>|null
     */
    private function findUserZoneByName(int $userId, string $name): ?array
    {
        $name = mb_strtolower(trim($name));
        $name = rtrim($name, '.');

        // Zones are stored under their ACE (punycode) name; normalize an
        // incoming Unicode-or-ACE name to ACE so a zone created earlier is still
        // found when ISPmanager re-sends the Unicode form (idempotency guard).
        $name = IdnNormalizer::toAscii($name) ?? $name;

        // Search through user's zones
        $result = $this->zoneService->getZonesForUser($userId, 1, 10000, $name);

        foreach ($result['zones'] as $zone) {
            if ($zone['domain_name'] === $name) {
                return $zone;
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function compatParamsToFields(string $type, Request $request): array
    {
        return match ($type) {
            'A' => ['address' => $this->param($request, 'ip', $this->param($request, 'value'))],
            'AAAA' => ['address' => $this->param($request, 'ip', $this->param($request, 'value'))],
            'CNAME', 'NS', 'PTR', 'ALIAS', 'DNAME' => ['hostname' => $this->param($request, 'value')],
            'MX' => [
                'priority' => $this->param($request, 'priority', '10'),
                'host' => $this->param($request, 'value'),
            ],
            'SRV' => [
                'priority' => $this->param($request, 'priority', '0'),
                'weight' => $this->param($request, 'weight', '0'),
                'port' => $this->param($request, 'port', '0'),
                'target' => $this->param($request, 'value'),
            ],
            'CAA' => [
                'flags' => $this->param($request, 'flag', '0'),
                'tag' => $this->param($request, 'tag', 'issue'),
                'value' => $this->param($request, 'caa_value', $this->param($request, 'value')),
            ],
            'TXT' => ['value' => $this->param($request, 'value')],
            'DS' => [
                'keytag' => $this->param($request, 'ds_keytag', '0'),
                'algorithm' => $this->param($request, 'ds_algorithm', '0'),
                'digest_type' => $this->param($request, 'ds_digesttype', '0'),
                'digest' => $this->param($request, 'ds_digest', $this->param($request, 'value')),
            ],
            'TLSA' => [
                'usage' => $this->param($request, 'usage', '0'),
                'selector' => $this->param($request, 'selector', '0'),
                'matching_type' => $this->param($request, 'matching_type', '0'),
                'certificate' => $this->param($request, 'value'),
            ],
            default => ['content' => $this->param($request, 'value')],
        };
    }

    private function param(Request $request, string $name, string $default = ''): string
    {
        return $request->request->get($name, $request->query->get($name, $default));
    }

    /**
     * @param list<array<string, mixed>> $elements
     */
    private function compatResponse(array $elements, string $format): Response
    {
        if ($format === 'json') {
            return $this->jsonResponse(['doc' => ['elem' => $elements]]);
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<doc>';
        foreach ($elements as $elem) {
            $xml .= '<elem>';
            foreach ($elem as $key => $value) {
                $xml .= '<' . $key . '>' . htmlspecialchars((string) $value, \ENT_XML1) . '</' . $key . '>';
            }
            $xml .= '</elem>';
        }
        $xml .= '</doc>';

        return new Response($xml, 200, ['Content-Type' => 'application/xml']);
    }

    private function compatOk(string $format): Response
    {
        if ($format === 'json') {
            return $this->jsonResponse(['doc' => ['ok' => true]]);
        }

        return new Response(
            '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<doc><ok/></doc>',
            200,
            ['Content-Type' => 'application/xml']
        );
    }

    /**
     * Whether the account's group grants API access, which the ISPmanager
     * surface is part of. Admins are exempt, as with every feature.
     */
    private function hasApiAccess(User $user): bool
    {
        return $user->isAdmin() || $this->userGroupService->hasFeature($user->getId(), 'api_access');
    }

    /**
     * The compat-shaped refusal for an account whose group does not grant API
     * access. ISPmanager shows the message verbatim, so it names the reason
     * rather than looking like a credentials failure.
     */
    private function featureRequiredError(string $format): Response
    {
        return $this->compatError(
            1,
            'auth',
            'auth',
            'API access is not enabled for this account.',
            $format,
            Response::HTTP_FORBIDDEN
        );
    }

    private function compatError(int $code, string $type, string $object, string $message, string $format, int $httpStatus = 400): Response
    {
        return CompatErrorResponse::create($code, $type, $object, $message, $format, $httpStatus);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function jsonResponse(array $data, int $status = 200): Response
    {
        return new Response(
            json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            $status,
            ['Content-Type' => 'application/json']
        );
    }
}
