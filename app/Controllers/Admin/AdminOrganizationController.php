<?php declare(strict_types=1);
namespace App\Controllers\Admin;

use Doctrine\DBAL\Connection;
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Twig\Environment as Twig;
use App\Support\Session;
use App\Services\AuditService;

final class AdminOrganizationController
{
    public function __construct(
        private readonly Connection    $db,
        private readonly Twig          $twig,
        private readonly Session       $session,
        private readonly AuditService  $audit,
    ) {}

    public function index(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $search = trim((string)($params['q'] ?? ''));
        $status = $params['status'] ?? '';

        $conditions = ['o.deleted_at IS NULL'];
        $binds = [];
        if ($search) { $conditions[] = "(o.name LIKE ? OR o.email LIKE ?)"; $binds[] = "%$search%"; $binds[] = "%$search%"; }
        if ($status)  { $conditions[] = "o.status = ?"; $binds[] = $status; }
        $where = implode(' AND ', $conditions);

        $orgs = $this->db->fetchAllAssociative(
            "SELECT o.*, p.name AS plan_name, s.status AS sub_status, s.current_period_end,
                    (SELECT COUNT(*) FROM users u WHERE u.organization_id = o.id AND u.deleted_at IS NULL) AS user_count
             FROM organizations o
             LEFT JOIN subscriptions s ON s.organization_id = o.id AND s.id = (
                 SELECT id FROM subscriptions s2 WHERE s2.organization_id = o.id ORDER BY id DESC LIMIT 1
             )
             LEFT JOIN plans p ON p.id = s.plan_id
             WHERE $where ORDER BY o.created_at DESC", $binds
        );

        $html = $this->twig->render('admin/organizations.twig', [
            'admin' => $request->getAttribute('admin_user'),
            'orgs'  => $orgs, 'search' => $search, 'status_filter' => $status,
            'csrf_token' => $this->session->getCsrfToken(),
        ]);
        $response->getBody()->write($html);
        return $response;
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        $org = $this->db->fetchAssociative(
            "SELECT o.*, p.name AS plan_name, s.status AS sub_status,
                    s.billing_cycle, s.current_period_start, s.current_period_end
             FROM organizations o
             LEFT JOIN subscriptions s ON s.organization_id = o.id AND s.id = (
                 SELECT id FROM subscriptions s2 WHERE s2.organization_id = o.id ORDER BY id DESC LIMIT 1
             )
             LEFT JOIN plans p ON p.id = s.plan_id
             WHERE o.uuid = ? AND o.deleted_at IS NULL", [$args['uuid']]
        );
        if (!$org) { $response->getBody()->write('Not found'); return $response->withStatus(404); }

        $users = $this->db->fetchAllAssociative(
            "SELECT u.*, r.name AS role_name FROM users u
             LEFT JOIN user_roles ur ON ur.user_id = u.id
             LEFT JOIN roles r ON r.id = ur.role_id
             WHERE u.organization_id = ? AND u.deleted_at IS NULL ORDER BY u.created_at ASC",
            [(int)$org['id']]
        );
        $invoices = $this->db->fetchAllAssociative(
            "SELECT * FROM invoices WHERE organization_id = ? ORDER BY created_at DESC LIMIT 10",
            [(int)$org['id']]
        );
        $audit_logs = $this->db->fetchAllAssociative(
            "SELECT al.*, COALESCE(u.name,'System') AS user_name FROM audit_logs al
             LEFT JOIN users u ON u.id = al.user_id
             WHERE al.organization_id = ? ORDER BY al.created_at DESC LIMIT 30",
            [(int)$org['id']]
        );
        $stats = [
            'products' => $this->db->fetchOne("SELECT COUNT(*) FROM products WHERE organization_id = ? AND deleted_at IS NULL", [(int)$org['id']]),
            'batches'  => $this->db->fetchOne("SELECT COUNT(*) FROM batches WHERE organization_id = ? AND status='active'", [(int)$org['id']]),
        ];

        $html = $this->twig->render('admin/organization_show.twig', [
            'admin' => $request->getAttribute('admin_user'), 'org' => $org,
            'users' => $users, 'invoices' => $invoices, 'audit_logs' => $audit_logs, 'stats' => $stats,
            'csrf_token' => $this->session->getCsrfToken(), 'flash' => $this->session->pullFlash(),
        ]);
        $response->getBody()->write($html);
        return $response;
    }

    public function suspend(Request $request, Response $response, array $args): Response
    {
        $admin = $request->getAttribute('admin_user');
        $org = $this->db->fetchAssociative("SELECT * FROM organizations WHERE uuid = ?", [$args['uuid']]);
        if (!$org) { $response->getBody()->write('Not found'); return $response->withStatus(404); }

        $newStatus = $org['status'] === 'suspended' ? 'active' : 'suspended';
        $this->db->executeStatement(
            "UPDATE organizations SET status = ?, updated_at = NOW() WHERE id = ?",
            [$newStatus, $org['id']]
        );

        // Use audit with null tenant context (platform-level action)
        $this->db->insert('audit_logs', [
            'organization_id' => (int)$org['id'],
            'admin_user_id'   => (int)$admin['id'],
            'action'          => "organization.{$newStatus}",
            'auditable_type'  => 'organizations',
            'auditable_id'    => (int)$org['id'],
            'ip_address'      => substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45),
            'created_at'      => date('Y-m-d H:i:s'),
        ]);

        $this->session->flash('success', "Organization {$newStatus}.");
        return $response->withHeader('Location', "/admin/organizations/{$args['uuid']}")->withStatus(302);
    }
}
