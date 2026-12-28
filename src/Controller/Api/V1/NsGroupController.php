<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Service\NsGroupService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * REST v1 nameserver-groups endpoint: `GET /api/v1/ns-groups`, the catalog of
 * groups the authenticated account may select when creating a zone. Read-only
 * and requires no scope (any valid key); each group is identified by its public
 * `slug`, never a numeric id. Admin NS-group management lives on
 * {@see AdminController}.
 *
 * @see NsGroupService nameserver-group catalog
 */
#[Route('/api/v1/ns-groups')]
class NsGroupController extends AbstractApiController
{
    public function __construct(
        private NsGroupService $nsGroupService,
    ) {
    }

    /**
     * List the active nameserver groups available to the authenticated account
     * (id = slug); admin keys see every active group. No scope required. This is
     * the same list `POST /api/v1/zones` accepts as `ns_group`.
     */
    #[Route('', name: 'api_ns_groups_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $groups = $this->nsGroupService->getAvailableForUser($this->apiUser());

        return $this->success(array_map(fn(array $g): array => [
            'id' => $g['slug'],
            'name' => $g['name'],
            'slug' => $g['slug'],
        ], $groups));
    }
}
