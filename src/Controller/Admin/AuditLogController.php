<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Redirect from `/admin/audit-log`, the address in the admin menu. The operator audit
 * trail is served by the unified activity screen (`settings_activity`,
 * pre-filtered to all users); this action only 302s there. The trail itself is
 * written/read by AuditLogService. Operator-only (`^/admin` firewall +
 * `ROLE_ADMIN`); not a client screen.
 *
 * @see \App\Controller\Settings\ActivityController the activity/audit screen
 * @see \App\Service\AuditLogService audit-trail writer/reader
 */
#[IsGranted('ROLE_ADMIN')]
class AuditLogController extends AbstractController
{
    /** Redirect to the activity screen showing every user's audited actions. */
    #[Route('/admin/audit-log', name: 'admin_audit_log', methods: ['GET'])]
    public function list(): Response
    {
        return $this->redirectToRoute('settings_activity', ['user_filter' => 'all']);
    }
}
