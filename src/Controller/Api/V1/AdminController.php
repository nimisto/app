<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Repository\UserRepository;
use App\Service\NsGroupService;
use App\Service\NsServerService;
use App\Service\UserGroupService;
use App\Service\UserManagementService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * REST v1 admin endpoint: `/api/v1/admin/{users,stats,ns-groups,ns-servers}` –
 * operator-only user lifecycle, platform stats, and nameserver group/server
 * management. **Every action requires `ROLE_ADMIN`** (via
 * `denyAccessUnlessGranted`), which an API key carries only when it holds the
 * `admin` scope; lacking it yields a 403 from the firewall. Unlike the v1 zone/
 * record/webhook controllers, authorization here is a hard role gate, not a
 * per-resource scope check. Users are addressed by `uuid`; NS groups by `slug`;
 * NS servers by opaque public id.
 *
 * @see UserManagementService user suspend/resume/delete lifecycle
 * @see \App\Repository\UserRepository user reads (list / lookup by uuid)
 * @see NsGroupService nameserver-group management
 * @see NsServerService nameserver management
 */
#[Route('/api/v1/admin')]
class AdminController extends AbstractApiController
{
    public function __construct(
        private UserRepository $userRepository,
        private UserManagementService $userManagementService,
        private NsGroupService $nsGroupService,
        private NsServerService $nsServerService,
        private UserGroupService $userGroupService,
    ) {
    }

    // ---- Users ----

    /**
     * Paginated user list with optional `search` / `status` filters.
     *
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException without ROLE_ADMIN (403)
     */
    #[Route('/users', name: 'api_admin_users_list', methods: ['GET'])]
    public function userList(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        [$page, $perPage] = $this->paginationParams($request);
        $search = $request->query->get('search');
        $status = $request->query->get('status');

        $total = $this->userRepository->countAll($search, $status);
        $totalPages = $total > 0 ? (int) ceil($total / $perPage) : 1;
        $users = $this->userRepository->findPaginated($page, $perPage, $search, $status);

        $data = array_map(fn(array $u): array => $this->formatUser($u), $users);

        return $this->successList($data, [
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'last_page' => $totalPages,
        ]);
    }

    /**
     * Single user by `uuid`, with `domains_count`; 404 if unknown.
     *
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException without ROLE_ADMIN (403)
     */
    #[Route('/users/{id}', name: 'api_admin_user_show', methods: ['GET'], requirements: ['id' => '[a-zA-Z0-9-]+'])]
    public function userShow(string $id): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $user = $this->userRepository->findByUuid($id);

        if ($user === null) {
            return $this->notFound('User not found.');
        }

        $data = $this->formatUser($user);
        $data['domains_count'] = $this->userRepository->countDomains((int) $user['id']);

        return $this->success($data);
    }

    /**
     * Suspend a user. Refuses suspending yourself or the last admin (403).
     *
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException without ROLE_ADMIN (403)
     */
    #[Route('/users/{id}/suspend', name: 'api_admin_user_suspend', methods: ['POST'], requirements: ['id' => '[a-zA-Z0-9-]+'])]
    public function userSuspend(string $id): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $user = $this->userRepository->findByUuid($id);

        if ($user === null) {
            return $this->notFound('User not found.');
        }

        $userId = (int) $user['id'];

        if ($userId === $this->apiUser()->getId()) {
            return $this->error('forbidden', 'Cannot suspend your own account.', Response::HTTP_FORBIDDEN);
        }

        if ($this->userRepository->isLastActiveAdmin($user)) {
            return $this->error('forbidden', 'Cannot suspend the last admin account.', Response::HTTP_FORBIDDEN);
        }

        $result = $this->userManagementService->suspendUser($userId);
        if ($result !== true) {
            return $this->error('suspend_failed', $this->english($result), Response::HTTP_BAD_REQUEST);
        }

        return $this->success(['status' => 'suspended']);
    }

    /**
     * Clear a user's suspension; 404 if unknown, 409 if deleted.
     *
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException without ROLE_ADMIN (403)
     */
    #[Route('/users/{id}/resume', name: 'api_admin_user_resume', methods: ['POST'], requirements: ['id' => '[a-zA-Z0-9-]+'])]
    public function userResume(string $id): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $user = $this->userRepository->findByUuid($id);

        if ($user === null) {
            return $this->notFound('User not found.');
        }

        $userId = (int) $user['id'];

        if (!$this->userManagementService->resumeUser($userId)) {
            return $this->conflict('A deleted user cannot be resumed.');
        }

        return $this->success(['status' => 'active']);
    }

    /**
     * Delete a user (soft-delete with hard side effects – see
     * {@see UserManagementService::deleteUser()}). Refuses deleting yourself or
     * the last admin (403). 204 on success.
     *
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException without ROLE_ADMIN (403)
     */
    #[Route('/users/{id}', name: 'api_admin_user_delete', methods: ['DELETE'], requirements: ['id' => '[a-zA-Z0-9-]+'])]
    public function userDelete(string $id): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $user = $this->userRepository->findByUuid($id);

        if ($user === null) {
            return $this->notFound('User not found.');
        }

        $userId = (int) $user['id'];

        // Prevent deleting self
        if ($userId === $this->apiUser()->getId()) {
            return $this->error('forbidden', 'Cannot delete your own account.', Response::HTTP_FORBIDDEN);
        }

        if ($this->userRepository->isLastActiveAdmin($user)) {
            return $this->error('forbidden', 'Cannot delete the last admin account.', Response::HTTP_FORBIDDEN);
        }

        $result = $this->userManagementService->deleteUser($userId);
        if ($result !== true) {
            return $this->error('delete_failed', $this->english($result), Response::HTTP_BAD_REQUEST);
        }

        return $this->noContent();
    }

    // ---- Stats ----

    /**
     * Platform user counts (total + active).
     *
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException without ROLE_ADMIN (403)
     */
    #[Route('/stats', name: 'api_admin_stats', methods: ['GET'])]
    public function stats(): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $totalUsers = $this->userRepository->countAll(null, null);
        $activeUsers = $this->userRepository->countAll(null, 'active');

        return $this->success([
            'users' => [
                'total' => $totalUsers,
                'active' => $activeUsers,
            ],
        ]);
    }

    // ---- NS Groups ----

    /**
     * All nameserver groups (including inactive), keyed by `slug`.
     *
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException without ROLE_ADMIN (403)
     */
    #[Route('/ns-groups', name: 'api_admin_ns_groups_list', methods: ['GET'])]
    public function nsGroupList(): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $groups = $this->nsGroupService->getAllGroups();

        return $this->success(array_map(fn(array $g): array => [
            'id' => $g['slug'],
            'name' => $g['name'],
            'slug' => $g['slug'],
            'description' => $g['description'] ?? null,
            'is_active' => (bool) $g['is_active'],
            'sort_order' => (int) $g['sort_order'],
        ], $groups));
    }

    /**
     * One nameserver group by `slug`, with its member servers; 404 if unknown.
     *
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException without ROLE_ADMIN (403)
     */
    #[Route('/ns-groups/{id}', name: 'api_admin_ns_group_show', methods: ['GET'], requirements: ['id' => '[a-zA-Z0-9_-]+'])]
    public function nsGroupShow(string $id): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $group = $this->nsGroupService->getGroupBySlug($id);

        if ($group === null) {
            return $this->notFound('NS group not found.');
        }

        return $this->success($this->formatNsGroup($group));
    }

    /**
     * A nameserver group with its members, the answer of show, create and update.
     *
     * @param array<string, mixed> $group an `ns_groups` row
     * @return array<string, mixed> public fields, `servers` and `user_groups` (slugs, empty = open to all)
     */
    private function formatNsGroup(array $group): array
    {
        $groupId = (int) $group['id'];
        $allowed = $this->nsGroupService->getGroupUserGroupIds($groupId);

        return [
            'id' => $group['slug'],
            'name' => $group['name'],
            'slug' => $group['slug'],
            'description' => $group['description'] ?? null,
            'admin_email' => $group['admin_email'],
            'master_server_ip' => $group['master_server_ip'],
            'master_server_ipv6' => $group['master_server_ipv6'],
            'default_ttl' => (int) $group['default_ttl'],
            'is_active' => (bool) $group['is_active'],
            'sort_order' => (int) $group['sort_order'],
            'servers' => array_map(fn(array $s): array => [
                'id' => $this->encodePublicId('ns_server', (int) $s['id']),
                'name' => $s['name'],
                'hostname' => $s['hostname'],
            ], $this->nsGroupService->getGroupServers($groupId)),
            'user_groups' => array_column(array_filter(
                $this->userGroupService->getAll(),
                static fn(array $g): bool => in_array((int) $g['id'], $allowed, true),
            ), 'slug'),
        ];
    }

    /**
     * The members named in a group payload: `servers` by public id, `user_groups` by slug.
     * An unknown one is an error and never skipped: no user groups at all means open to everybody.
     *
     * @param array<string, mixed> $payload
     * @return array{list<int>|null, list<int>|null, array<string, list<string>>} server ids and user group ids
     *         (null when the field is absent), then errors by field
     */
    private function groupMembers(array $payload): array
    {
        $errors = [];
        $resolve = static function (string $field, callable $find) use ($payload, &$errors): ?array {
            if (!isset($payload[$field])) {
                return null;
            }
            $ids = [];
            foreach (is_array($payload[$field]) ? $payload[$field] : [$payload[$field]] as $name) {
                $id = is_string($name) ? $find($name) : null;
                if ($id === null) {
                    $errors[$field] = ['Unknown: ' . (is_scalar($name) ? (string) $name : gettype($name))];
                } else {
                    $ids[] = (int) $id;
                }
            }

            return $ids;
        };

        $servers = $resolve('servers', function (string $id): ?int {
            $serverId = $this->resolveEntityId('ns_server', $id);

            return $serverId !== null && $this->nsServerService->getServerById($serverId) !== null ? $serverId : null;
        });
        $userGroups = $resolve('user_groups', fn(string $slug): ?int => ($group = $this->userGroupService->getBySlug($slug)) !== null ? (int) $group['id'] : null);

        return [$servers, $userGroups, $errors];
    }

    /**
     * Create a nameserver group from the JSON payload; a validation-error map
     * returns 400. On success returns the created group.
     *
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException without ROLE_ADMIN (403)
     */
    #[Route('/ns-groups', name: 'api_admin_ns_groups_create', methods: ['POST'])]
    public function nsGroupCreate(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $p = $this->getJsonPayload($request);
        [$serverIds, $userGroupIds, $unknown] = $this->groupMembers($p);
        if ($unknown !== []) {
            return $this->validationError($unknown);
        }

        $result = $this->nsGroupService->createGroup(
            trim($p['name'] ?? ''),
            trim($p['slug'] ?? ''),
            $p['description'] ?? null,
            $p['admin_email'] ?? null,
            $p['master_server_ip'] ?? null,
            $p['master_server_ipv6'] ?? null,
            (int) ($p['default_ttl'] ?? 3600),
            (bool) ($p['is_active'] ?? true),
            (int) ($p['sort_order'] ?? 0),
            $serverIds ?? [],
            $userGroupIds ?? [],
        );

        if (is_array($result)) {
            return $this->validationError($this->englishErrors($result));
        }

        $group = $this->nsGroupService->getGroupById($result);

        return $this->created($this->formatNsGroup($group ?? []));
    }

    /**
     * Update a nameserver group by `slug`; each field falls back to the existing
     * value when omitted. 404 if unknown, 400 on validation error.
     *
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException without ROLE_ADMIN (403)
     */
    #[Route('/ns-groups/{id}', name: 'api_admin_ns_group_update', methods: ['PUT'], requirements: ['id' => '[a-zA-Z0-9_-]+'])]
    public function nsGroupUpdate(Request $request, string $id): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $existing = $this->nsGroupService->getGroupBySlug($id);

        if ($existing === null) {
            return $this->notFound('NS group not found.');
        }

        $groupId = (int) $existing['id'];
        $p = $this->getJsonPayload($request);
        [$serverIds, $userGroupIds, $unknown] = $this->groupMembers($p);
        if ($unknown !== []) {
            return $this->validationError($unknown);
        }

        $errors = $this->nsGroupService->updateGroup(
            $groupId,
            trim($p['name'] ?? $existing['name']),
            trim($p['slug'] ?? $existing['slug']),
            $p['description'] ?? $existing['description'],
            $p['admin_email'] ?? ($existing['admin_email'] ?? null),
            $p['master_server_ip'] ?? ($existing['master_server_ip'] ?? null),
            $p['master_server_ipv6'] ?? ($existing['master_server_ipv6'] ?? null),
            (int) ($p['default_ttl'] ?? ($existing['default_ttl'] ?? 3600)),
            (bool) ($p['is_active'] ?? $existing['is_active']),
            (int) ($p['sort_order'] ?? $existing['sort_order']),
            $serverIds ?? $this->nsGroupService->getGroupServerIds($groupId),
            $userGroupIds ?? $this->nsGroupService->getGroupUserGroupIds($groupId),
        );

        if ($errors !== []) {
            return $this->validationError($this->englishErrors($errors));
        }

        return $this->success($this->formatNsGroup($this->nsGroupService->getGroupById($groupId) ?? []));
    }

    /**
     * Delete a nameserver group by `slug`; a group still in use returns 409. 204 on success.
     *
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException without ROLE_ADMIN (403)
     */
    #[Route('/ns-groups/{id}', name: 'api_admin_ns_group_delete', methods: ['DELETE'], requirements: ['id' => '[a-zA-Z0-9_-]+'])]
    public function nsGroupDelete(string $id): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $group = $this->nsGroupService->getGroupBySlug($id);

        if ($group === null) {
            return $this->notFound('NS group not found.');
        }

        $result = $this->nsGroupService->deleteGroup((int) $group['id']);
        if ($result !== null) {
            return $this->error('conflict', $this->english($result), Response::HTTP_CONFLICT);
        }

        return $this->noContent();
    }

    // ---- NS Servers ----

    /**
     * All nameservers (public ids), with location and active flag.
     *
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException without ROLE_ADMIN (403)
     */
    #[Route('/ns-servers', name: 'api_admin_ns_servers_list', methods: ['GET'])]
    public function nsServerList(): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $servers = $this->nsServerService->getAllServers();

        return $this->success(array_map($this->formatNsServer(...), $servers));
    }

    /**
     * The public fields of a nameserver. The key of its PowerDNS API is never among them.
     *
     * @param array<string, mixed> $server an `ns_servers` row
     * @return array{id: string, name: string, hostname: string, ip_address: string, location: string|null, is_active: bool}
     */
    private function formatNsServer(array $server): array
    {
        return [
            'id' => $this->encodePublicId('ns_server', (int) $server['id']),
            'name' => $server['name'],
            'hostname' => $server['hostname'],
            'ip_address' => $server['ip_address'],
            'location' => $server['location'] ?? null,
            'is_active' => (bool) $server['is_active'],
        ];
    }

    /**
     * One nameserver by public id, without its API key; 404 if unknown.
     *
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException without ROLE_ADMIN (403)
     */
    #[Route('/ns-servers/{id}', name: 'api_admin_ns_server_show', methods: ['GET'], requirements: ['id' => '[a-zA-Z0-9]+'])]
    public function nsServerShow(string $id): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $resolvedId = $this->resolveEntityId('ns_server', $id);
        if ($resolvedId === null) {
            return $this->notFound('NS server not found.');
        }

        $server = $this->nsServerService->getServerById($resolvedId);
        if ($server === null) {
            return $this->notFound('NS server not found.');
        }

        return $this->success($this->formatNsServer($server) + [
            'ipv6_address' => $server['ipv6_address'],
            'api_url' => $server['api_url'],
            'is_master' => (bool) $server['is_master'],
            'sort_order' => (int) $server['sort_order'],
            'health_status' => $server['health_status'],
            'health_checked_at' => $server['health_checked_at'],
            'health_error' => $server['health_error'],
            'created_at' => $server['created_at'],
            'updated_at' => $server['updated_at'],
        ]);
    }

    /**
     * Test connectivity to a nameserver and return the probe result; 404 if unknown.
     *
     * @throws \Symfony\Component\Security\Core\Exception\AccessDeniedException without ROLE_ADMIN (403)
     */
    #[Route('/ns-servers/{id}/test', name: 'api_admin_ns_server_test', methods: ['POST'], requirements: ['id' => '[a-zA-Z0-9]+'])]
    public function nsServerTest(string $id): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $resolvedId = $this->resolveEntityId('ns_server', $id);
        if ($resolvedId === null) {
            return $this->notFound('NS server not found.');
        }

        $result = $this->nsServerService->testConnection($resolvedId);

        return $this->success($result);
    }

    /**
     * @param array<string, mixed> $user
     *
     * @return array<string, mixed>
     */
    private function formatUser(array $user): array
    {
        return [
            'id' => $user['uuid'],
            'uuid' => $user['uuid'],
            'email' => $user['email'],
            'name' => $user['name'],
            'role' => $user['role'],
            'status' => $user['status'],
            'language' => $user['language'] ?? 'en',
            'country' => $user['country'] ?? null,
            'created_at' => $user['created_at'],
            'last_login_at' => $user['last_login_at'] ?? null,
        ];
    }
}
