<?php

declare(strict_types=1);

namespace App\Controllers\Web;

use App\Auth\{AuthManager, RbacService, TenantContext};
use App\Support\Session;
use Doctrine\DBAL\Connection;
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Twig\Environment as Twig;

final class DashboardController
{
    public function __construct(
        private readonly Connection    $db,
        private readonly Twig          $twig,
        private readonly Session       $session,
        private readonly AuthManager   $auth,
        private readonly TenantContext $tenant,
        private readonly RbacService   $rbac,
    ) {}

    public function index(Request $request, Response $response): Response
    {
        $user  = $request->getAttribute('user');
        $org   = $request->getAttribute('organization');
        $orgId = (int) $org['id'];

        // ── KPI counts ────────────────────────────────────────────────────────
        $kpis = [
            'total_products'  => (int) $this->db->fetchOne(
                "SELECT COUNT(*) FROM products WHERE organization_id = ? AND status = 'active' AND deleted_at IS NULL",
                [$orgId]
            ),
            'total_batches'   => (int) $this->db->fetchOne(
                "SELECT COUNT(*) FROM batches WHERE organization_id = ? AND status = 'active'",
                [$orgId]
            ),
            'total_users'     => (int) $this->db->fetchOne(
                "SELECT COUNT(*) FROM users WHERE organization_id = ? AND status != 'suspended' AND deleted_at IS NULL",
                [$orgId]
            ),
            'products_trend'  => $this->productsTrend($orgId),
        ];

        // ── Expiry band counts ────────────────────────────────────────────────
        $expiry_counts = [
            'safe'     => (int) $this->db->fetchOne(
                "SELECT COUNT(*) FROM batches WHERE organization_id = ? AND status='active' AND expiry_status_cache='safe'",
                [$orgId]
            ),
            'near'     => (int) $this->db->fetchOne(
                "SELECT COUNT(*) FROM batches WHERE organization_id = ? AND status='active' AND expiry_status_cache='near'",
                [$orgId]
            ),
            'critical' => (int) $this->db->fetchOne(
                "SELECT COUNT(*) FROM batches WHERE organization_id = ? AND status='active' AND expiry_status_cache='critical'",
                [$orgId]
            ),
            'expired'  => (int) $this->db->fetchOne(
                "SELECT COUNT(*) FROM batches WHERE organization_id = ? AND status='active' AND expiry_status_cache='expired'",
                [$orgId]
            ),
        ];

        // ── Batches expiring within 30 days ───────────────────────────────────
        $expiring_soon = $this->db->fetchAllAssociative(
            "SELECT b.uuid, b.batch_number, b.expiry_date, b.quantity_remaining,
                    p.name AS product_name,
                    DATEDIFF(b.expiry_date, CURDATE()) AS days_until_expiry
             FROM batches b
             JOIN products p ON p.id = b.product_id
             WHERE b.organization_id = ?
               AND b.status = 'active'
               AND b.expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)
             ORDER BY b.expiry_date ASC
             LIMIT 10",
            [$orgId]
        );

        // ── Recent audit activity ─────────────────────────────────────────────
        $recent_activity = $this->db->fetchAllAssociative(
            "SELECT al.action, al.created_at, al.auditable_type,
                    COALESCE(u.name, 'System') AS user_name
             FROM audit_logs al
             LEFT JOIN users u ON u.id = al.user_id
             WHERE al.organization_id = ?
             ORDER BY al.created_at DESC
             LIMIT 8",
            [$orgId]
        );

        // Map raw action slugs to human labels
        $action_labels = [
            'product.created'  => 'added a product',
            'product.updated'  => 'updated a product',
            'product.archived' => 'archived a product',
            'batch.created'    => 'recorded a batch',
            'batch.updated'    => 'updated a batch',
            'batch.disposed'   => 'disposed a batch',
            'batch.quantity_updated' => 'updated batch quantity',
            'user.invited'     => 'invited a user',
            'user.role_changed'=> 'changed a user role',
            'subscription.created' => 'subscribed to a plan',
        ];
        foreach ($recent_activity as &$log) {
            $log['action_label'] = $action_labels[$log['action']] ?? $log['action'];
        }
        unset($log);

        // ── Unread in-app notifications count ─────────────────────────────────
        $unread_notifications = (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM in_app_notifications WHERE user_id = ? AND read_at IS NULL",
            [(int) $user['id']]
        );

        // ── Current subscription ───────────────────────────────────────────────
        $subscription = $request->getAttribute('subscription');

        // ── Quantity movement chart data (last 7 days) ────────────────────────
        $movement_chart = $this->db->fetchAllAssociative(
            "SELECT DATE(created_at) AS day,
                    SUM(CASE WHEN type='intake' THEN quantity ELSE 0 END) AS intake,
                    SUM(CASE WHEN type='sale' THEN ABS(quantity) ELSE 0 END) AS sales,
                    SUM(CASE WHEN type='disposal' THEN ABS(quantity) ELSE 0 END) AS disposals
             FROM batch_movements
             WHERE organization_id = ?
               AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
             GROUP BY DATE(created_at)
             ORDER BY day ASC",
            [$orgId]
        );

        // ── Plan limits summary ───────────────────────────────────────────────
        $plan = null;
        if ($subscription) {
            $plan = $this->db->fetchAssociative(
                "SELECT * FROM plans WHERE id = ?",
                [(int) $subscription['plan_id']]
            );
        }

        $html = $this->twig->render('dashboard/index.twig', [
            'current_user'        => $user,
            'current_org'         => $org,
            'csrf_token'          => $this->session->getCsrfToken(),
            'nav_permissions' => $request->getAttribute('nav_permissions', []),
            'flash'               => $this->session->pullFlash(),
            'kpis'                => $kpis,
            'expiry_counts'       => $expiry_counts,
            'expiring_soon'       => $expiring_soon,
            'recent_activity'     => $recent_activity,
            'unread_notifications'=> $unread_notifications,
            'subscription'        => $subscription,
            'plan'                => $plan,
            'movement_chart'      => json_encode($movement_chart),
            'current_route'       => 'dashboard',
        ]);

        $response->getBody()->write($html);
        return $response;
    }

    private function productsTrend(int $orgId): float
    {
        $thisMonth = (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM products WHERE organization_id = ? AND created_at >= DATE_FORMAT(NOW(),'%Y-%m-01')",
            [$orgId]
        );
        $lastMonth = (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM products WHERE organization_id = ?
             AND created_at >= DATE_FORMAT(DATE_SUB(NOW(), INTERVAL 1 MONTH),'%Y-%m-01')
             AND created_at < DATE_FORMAT(NOW(),'%Y-%m-01')",
            [$orgId]
        );
        if ($lastMonth === 0) return 0;
        return round((($thisMonth - $lastMonth) / $lastMonth) * 100, 1);
    }
}
