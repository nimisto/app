<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\AuditLogRepository;
use App\Repository\SettingsRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;

/**
 * Writes and reads the operator audit trail (`audit_log`): security-relevant
 * and administrative actions with the acting user, IP, and user-agent. Most
 * callers use logAction(), which resolves the current user and request context
 * automatically; subscribers without a live request (login events) call log()
 * with explicit IP/agent. The paginated read backs the admin activity screen.
 *
 * @see AuditLogRepository `audit_log` row shape (see findPaginated())
 */
class AuditLogService
{
    private const DEFAULT_PER_PAGE = 25;

    public function __construct(
        private AuditLogRepository $auditLogRepository,
        private SettingsRepository $settingsRepository,
        private RequestStack $requestStack,
        private Security $security,
    ) {
    }

    private function getPerPage(): int
    {
        $value = $this->settingsRepository->get('pagination.items_per_page');

        return $value !== null ? (int) $value : self::DEFAULT_PER_PAGE;
    }

    /**
     * Record an action, auto-filling the acting user (from the security token
     * unless `$userId` is given) and the IP/user-agent from the current request
     * (`0.0.0.0` / null when there is none). While an administrator acts as the
     * user, `details.impersonated_by` holds the administrator's uuid.
     *
     * @param string                    $action     dotted action key (e.g. `webhook.create`, `admin.switch_user.start`)
     * @param string                    $entityType subject type (`webhook`, `user`, ...)
     * @param array<string, mixed>|null $details    extra context, JSON-encoded into the row
     */
    public function logAction(
        string $action,
        string $entityType,
        ?string $entityId = null,
        ?array $details = null,
        ?int $userId = null,
    ): void {
        if ($userId === null) {
            $user = $this->security->getUser();
            if ($user instanceof \App\Entity\User) {
                $userId = $user->getId();
            }
        }

        $token = $this->security->getToken();
        if ($token instanceof SwitchUserToken) {
            $administrator = $token->getOriginalToken()->getUser();
            if ($administrator instanceof \App\Entity\User) {
                $details = ($details ?? []) + ['impersonated_by' => $administrator->getUuid()];
            }
        }

        $request = $this->requestStack->getCurrentRequest();
        $ip = $request?->getClientIp() ?? '0.0.0.0';
        $userAgent = $request?->headers->get('User-Agent');

        $this->log($userId, $action, $entityType, $entityId, $details, $ip, $userAgent);
    }

    /**
     * Low-level write with the user, IP, and user-agent supplied explicitly –
     * for callers outside a request context (e.g. login subscribers).
     *
     * @param array<string, mixed>|null $details extra context, JSON-encoded into the row
     */
    public function log(
        ?int $userId,
        string $action,
        string $entityType,
        ?string $entityId,
        ?array $details,
        string $ip,
        ?string $userAgent,
    ): void {
        $this->auditLogRepository->create([
            'user_id' => $userId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'details' => $details !== null ? json_encode($details) : null,
            'ip_address' => $ip,
            'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 512) : null,
            'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Filtered, paginated audit-log read for the admin activity screen. The
     * page is clamped into range; filters match user name/email, exact action,
     * and a created-at date range.
     *
     * @return array{
     *     logs: list<array<string, mixed>>,
     *     page: int,
     *     per_page: int,
     *     total: int,
     *     total_pages: int
     * } each `logs` entry is an `audit_log` row joined with the user – see AuditLogRepository::findPaginated()
     */
    public function getLogsPaginated(
        int $page,
        ?string $search,
        ?string $action,
        ?string $dateFrom,
        ?string $dateTo,
        string $sort = 'newest',
    ): array {
        $perPage = $this->getPerPage();

        if ($page < 1) {
            $page = 1;
        }

        $total = $this->auditLogRepository->countFiltered(null, $search, $action, $dateFrom, $dateTo);
        $totalPages = $total > 0 ? (int) ceil($total / $perPage) : 1;

        if ($page > $totalPages) {
            $page = $totalPages;
        }

        $logs = $this->auditLogRepository->findPaginated($page, $perPage, null, $search, $action, $dateFrom, $dateTo, $sort);

        return [
            'logs' => $logs,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => $totalPages,
        ];
    }

    /**
     * @return list<string>
     */
    public function getDistinctActions(): array
    {
        return $this->auditLogRepository->getDistinctActions();
    }
}
