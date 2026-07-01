<?php

declare(strict_types=1);

namespace App\Controllers\Web;

use App\Auth\TenantContext;
use App\Support\Session;
use Doctrine\DBAL\Connection;
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Twig\Environment as Twig;

final class ReportController
{
    public function __construct(
        private readonly Connection    $db,
        private readonly Twig          $twig,
        private readonly Session       $session,
        private readonly TenantContext $tenant,
    ) {}

    // ── Reports index ─────────────────────────────────────────────────────────

    public function index(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $org  = $request->getAttribute('organization');

        $html = $this->twig->render('reports/index.twig', [
            'current_user'        => $user,
            'current_org'         => $org,
            'csrf_token'          => $this->session->getCsrfToken(),
            'nav_permissions' => $request->getAttribute('nav_permissions', []),
            'flash'               => $this->session->pullFlash(),
            'unread_notifications'=> 0,
            'current_route'       => 'reports.index',
        ]);
        $response->getBody()->write($html);
        return $response;
    }

    // ── Expiry report (product curve by expiry band) ───────────────────────────

    public function expiry(Request $request, Response $response): Response
    {
        $user  = $request->getAttribute('user');
        $org   = $request->getAttribute('organization');
        $orgId = (int) $org['id'];
        $params = $request->getQueryParams();

        $dateFrom = $params['date_from'] ?? date('Y-m-d', strtotime('-90 days'));
        $dateTo   = $params['date_to']   ?? date('Y-m-d', strtotime('+90 days'));
        $category = (int) ($params['category_id'] ?? 0);

        $categoryFilter = $category ? "AND p.category_id = {$category}" : '';

        // Monthly expiry volume curve
        $expiry_curve = $this->db->fetchAllAssociative(
            "SELECT DATE_FORMAT(b.expiry_date, '%Y-%m') AS month,
                    COUNT(*) AS batch_count,
                    SUM(b.quantity_remaining) AS total_quantity,
                    SUM(CASE WHEN b.expiry_status_cache = 'expired'  THEN 1 ELSE 0 END) AS expired,
                    SUM(CASE WHEN b.expiry_status_cache = 'critical' THEN 1 ELSE 0 END) AS critical,
                    SUM(CASE WHEN b.expiry_status_cache = 'near'     THEN 1 ELSE 0 END) AS near,
                    SUM(CASE WHEN b.expiry_status_cache = 'safe'     THEN 1 ELSE 0 END) AS safe
             FROM batches b
             JOIN products p ON p.id = b.product_id
             WHERE b.organization_id = ?
               AND b.expiry_date BETWEEN ? AND ?
               AND b.status = 'active'
               {$categoryFilter}
             GROUP BY DATE_FORMAT(b.expiry_date, '%Y-%m')
             ORDER BY month ASC",
            [$orgId, $dateFrom, $dateTo]
        );

        // Expiring batches detail table
        $expiring_batches = $this->db->fetchAllAssociative(
            "SELECT b.uuid, b.batch_number, b.expiry_date, b.quantity_remaining,
                    b.expiry_status_cache, b.warehouse_location,
                    p.name AS product_name, p.sku,
                    c.name AS category_name,
                    DATEDIFF(b.expiry_date, CURDATE()) AS days_until_expiry
             FROM batches b
             JOIN products p ON p.id = b.product_id
             LEFT JOIN categories c ON c.id = p.category_id
             WHERE b.organization_id = ?
               AND b.expiry_date BETWEEN ? AND ?
               AND b.status = 'active'
               {$categoryFilter}
             ORDER BY b.expiry_date ASC
             LIMIT 200",
            [$orgId, $dateFrom, $dateTo]
        );

        $categories = $this->db->fetchAllAssociative(
            "SELECT id, name FROM categories WHERE organization_id = ? ORDER BY name",
            [$orgId]
        );

        // Summary totals
        $summary = [
            'total_value_at_risk' => $this->db->fetchOne(
                "SELECT SUM(b.quantity_remaining)
                 FROM batches b WHERE b.organization_id = ?
                 AND b.expiry_status_cache IN ('critical','expired') AND b.status='active'",
                [$orgId]
            ) ?? 0,
            'total_critical' => $this->db->fetchOne(
                "SELECT COUNT(*) FROM batches WHERE organization_id = ? AND expiry_status_cache='critical' AND status='active'",
                [$orgId]
            ) ?? 0,
            'total_expired' => $this->db->fetchOne(
                "SELECT COUNT(*) FROM batches WHERE organization_id = ? AND expiry_status_cache='expired' AND status='active'",
                [$orgId]
            ) ?? 0,
        ];

        $html = $this->twig->render('reports/expiry.twig', [
            'current_user'        => $user,
            'current_org'         => $org,
            'csrf_token'          => $this->session->getCsrfToken(),
            'nav_permissions' => $request->getAttribute('nav_permissions', []),
            'flash'               => $this->session->pullFlash(),
            'expiry_curve'        => json_encode($expiry_curve),
            'expiring_batches'    => $expiring_batches,
            'categories'          => $categories,
            'summary'             => $summary,
            'filters'             => ['date_from' => $dateFrom, 'date_to' => $dateTo, 'category_id' => $category],
            'unread_notifications'=> 0,
            'current_route'       => 'reports.expiry',
        ]);
        $response->getBody()->write($html);
        return $response;
    }

    // ── Inventory report (quantity updates & recount analytics) ──────────────

    public function inventory(Request $request, Response $response): Response
    {
        $user  = $request->getAttribute('user');
        $org   = $request->getAttribute('organization');
        $orgId = (int) $org['id'];
        $params = $request->getQueryParams();

        $dateFrom = $params['date_from'] ?? date('Y-m-d', strtotime('-30 days'));
        $dateTo   = $params['date_to']   ?? date('Y-m-d');

        // Movement summary per day
        $movement_trend = $this->db->fetchAllAssociative(
            "SELECT DATE(bm.created_at) AS day,
                    SUM(CASE WHEN bm.type='intake'      THEN bm.quantity ELSE 0 END) AS intake,
                    SUM(CASE WHEN bm.type='sale'        THEN ABS(bm.quantity) ELSE 0 END) AS sales,
                    SUM(CASE WHEN bm.type='adjustment'  THEN ABS(bm.quantity) ELSE 0 END) AS adjustments,
                    SUM(CASE WHEN bm.type='disposal'    THEN ABS(bm.quantity) ELSE 0 END) AS disposals
             FROM batch_movements bm
             WHERE bm.organization_id = ?
               AND DATE(bm.created_at) BETWEEN ? AND ?
             GROUP BY DATE(bm.created_at)
             ORDER BY day ASC",
            [$orgId, $dateFrom, $dateTo]
        );

        // Top products by movement volume
        $top_products = $this->db->fetchAllAssociative(
            "SELECT p.name, p.sku,
                    SUM(ABS(bm.quantity)) AS total_movement,
                    SUM(CASE WHEN bm.type='intake'  THEN bm.quantity ELSE 0 END) AS total_in,
                    SUM(CASE WHEN bm.type='sale'    THEN ABS(bm.quantity) ELSE 0 END) AS total_out,
                    COUNT(DISTINCT bm.batch_id) AS batch_count
             FROM batch_movements bm
             JOIN batches bat ON bat.id = bm.batch_id
             JOIN products p ON p.id = bat.product_id
             WHERE bm.organization_id = ?
               AND DATE(bm.created_at) BETWEEN ? AND ?
             GROUP BY p.id, p.name, p.sku
             ORDER BY total_movement DESC
             LIMIT 15",
            [$orgId, $dateFrom, $dateTo]
        );

        // Quantity recount log (adjustments)
        $recount_log = $this->db->fetchAllAssociative(
            "SELECT bm.created_at, bm.quantity, bm.note, bm.type,
                    p.name AS product_name, b.batch_number,
                    COALESCE(u.name, 'System') AS user_name
             FROM batch_movements bm
             JOIN batches b ON b.id = bm.batch_id
             JOIN products p ON p.id = b.product_id
             LEFT JOIN users u ON u.id = bm.created_by
             WHERE bm.organization_id = ?
               AND bm.type = 'adjustment'
               AND DATE(bm.created_at) BETWEEN ? AND ?
             ORDER BY bm.created_at DESC
             LIMIT 100",
            [$orgId, $dateFrom, $dateTo]
        );

        // Current stock snapshot
        $stock_snapshot = $this->db->fetchAllAssociative(
            "SELECT p.name, p.sku, p.unit_of_measure,
                    SUM(b.quantity_remaining) AS stock_on_hand,
                    COUNT(DISTINCT b.id) AS active_batches,
                    MIN(b.expiry_date) AS earliest_expiry
             FROM products p
             JOIN batches b ON b.product_id = p.id
             WHERE p.organization_id = ?
               AND p.status = 'active' AND p.deleted_at IS NULL
               AND b.status = 'active'
             GROUP BY p.id, p.name, p.sku, p.unit_of_measure
             ORDER BY stock_on_hand ASC
             LIMIT 50",
            [$orgId]
        );

        $html = $this->twig->render('reports/inventory.twig', [
            'current_user'        => $user,
            'current_org'         => $org,
            'csrf_token'          => $this->session->getCsrfToken(),
            'nav_permissions' => $request->getAttribute('nav_permissions', []),
            'flash'               => $this->session->pullFlash(),
            'movement_trend'      => json_encode($movement_trend),
            'top_products'        => $top_products,
            'recount_log'         => $recount_log,
            'stock_snapshot'      => $stock_snapshot,
            'filters'             => ['date_from' => $dateFrom, 'date_to' => $dateTo],
            'unread_notifications'=> 0,
            'current_route'       => 'reports.inventory',
        ]);
        $response->getBody()->write($html);
        return $response;
    }

    // ── Financial report ──────────────────────────────────────────────────────

    public function financial(Request $request, Response $response): Response
    {
        $user  = $request->getAttribute('user');
        $org   = $request->getAttribute('organization');
        $orgId = (int) $org['id'];

        $invoices = $this->db->fetchAllAssociative(
            "SELECT i.*, p.name AS plan_name, s.billing_cycle
             FROM invoices i
             JOIN subscriptions s ON s.id = i.subscription_id
             JOIN plans p ON p.id = s.plan_id
             WHERE i.organization_id = ?
             ORDER BY i.created_at DESC",
            [$orgId]
        );

        $total_paid   = array_sum(array_column(array_filter($invoices, fn($i) => $i['status'] === 'paid'), 'amount'));
        $total_open   = array_sum(array_column(array_filter($invoices, fn($i) => $i['status'] === 'open'), 'amount'));

        $html = $this->twig->render('reports/financial.twig', [
            'current_user'        => $user,
            'current_org'         => $org,
            'csrf_token'          => $this->session->getCsrfToken(),
            'nav_permissions' => $request->getAttribute('nav_permissions', []),
            'flash'               => $this->session->pullFlash(),
            'invoices'            => $invoices,
            'total_paid'          => $total_paid,
            'total_open'          => $total_open,
            'unread_notifications'=> 0,
            'current_route'       => 'reports.financial',
        ]);
        $response->getBody()->write($html);
        return $response;
    }

    // ── Audit report ──────────────────────────────────────────────────────────

    public function audit(Request $request, Response $response): Response
    {
        $user  = $request->getAttribute('user');
        $org   = $request->getAttribute('organization');
        $orgId = (int) $org['id'];
        $params = $request->getQueryParams();

        $dateFrom      = $params['date_from']  ?? date('Y-m-d', strtotime('-7 days'));
        $dateTo        = $params['date_to']    ?? date('Y-m-d');
        $filterUser    = (int) ($params['user_id'] ?? 0);
        $filterAction  = $params['action']     ?? '';

        $conditions = ["al.organization_id = {$orgId}", "DATE(al.created_at) BETWEEN '{$dateFrom}' AND '{$dateTo}'"];
        if ($filterUser)   $conditions[] = "al.user_id = {$filterUser}";
        if ($filterAction) $conditions[] = "al.action LIKE '%{$filterAction}%'";
        $where = implode(' AND ', $conditions);

        $audit_logs = $this->db->fetchAllAssociative(
            "SELECT al.*, COALESCE(u.name, 'System') AS user_name, u.email AS user_email
             FROM audit_logs al
             LEFT JOIN users u ON u.id = al.user_id
             WHERE {$where}
             ORDER BY al.created_at DESC
             LIMIT 500"
        );

        $users_list = $this->db->fetchAllAssociative(
            "SELECT id, name, email FROM users WHERE organization_id = ? AND deleted_at IS NULL ORDER BY name",
            [$orgId]
        );

        $action_counts = $this->db->fetchAllAssociative(
            "SELECT action, COUNT(*) AS cnt
             FROM audit_logs WHERE organization_id = ?
             AND DATE(created_at) BETWEEN ? AND ?
             GROUP BY action ORDER BY cnt DESC LIMIT 10",
            [$orgId, $dateFrom, $dateTo]
        );

        $html = $this->twig->render('reports/audit.twig', [
            'current_user'        => $user,
            'current_org'         => $org,
            'csrf_token'          => $this->session->getCsrfToken(),
            'nav_permissions' => $request->getAttribute('nav_permissions', []),
            'flash'               => $this->session->pullFlash(),
            'audit_logs'          => $audit_logs,
            'users_list'          => $users_list,
            'action_counts'       => json_encode($action_counts),
            'filters'             => ['date_from' => $dateFrom, 'date_to' => $dateTo, 'user_id' => $filterUser, 'action' => $filterAction],
            'unread_notifications'=> 0,
            'current_route'       => 'reports.audit',
        ]);
        $response->getBody()->write($html);
        return $response;
    }

    // ── Export ────────────────────────────────────────────────────────────────

    public function export(Request $request, Response $response, array $args): Response
    {
        $org   = $request->getAttribute('organization');
        $orgId = (int) $org['id'];
        $type   = $args['type'];   // expiry | inventory | audit
        $format = $args['format']; // csv | pdf (pdf handled client-side via print)
        $params = $request->getQueryParams();

        if ($format !== 'csv') {
            $response->getBody()->write('Only CSV export is supported server-side. Use the print button for PDF.');
            return $response->withStatus(400);
        }

        $headers = [];
        $rows    = [];

        switch ($type) {
            case 'expiry':
                $headers = ['Batch#', 'Product', 'SKU', 'Expiry Date', 'Days Left', 'Qty Remaining', 'Status', 'Location'];
                $data = $this->db->fetchAllAssociative(
                    "SELECT b.batch_number, p.name, p.sku, b.expiry_date,
                            DATEDIFF(b.expiry_date, CURDATE()) AS days,
                            b.quantity_remaining, b.expiry_status_cache, b.warehouse_location
                     FROM batches b JOIN products p ON p.id = b.product_id
                     WHERE b.organization_id = ? AND b.status='active'
                     ORDER BY b.expiry_date ASC", [$orgId]
                );
                foreach ($data as $r) {
                    $rows[] = array_values($r);
                }
                break;

            case 'inventory':
                $headers = ['Product', 'SKU', 'Unit', 'Stock On Hand', 'Active Batches', 'Earliest Expiry'];
                $data = $this->db->fetchAllAssociative(
                    "SELECT p.name, p.sku, p.unit_of_measure,
                            SUM(b.quantity_remaining), COUNT(b.id), MIN(b.expiry_date)
                     FROM products p JOIN batches b ON b.product_id = p.id
                     WHERE p.organization_id = ? AND p.status='active' AND b.status='active'
                     GROUP BY p.id, p.name, p.sku, p.unit_of_measure
                     ORDER BY p.name", [$orgId]
                );
                foreach ($data as $r) {
                    $rows[] = array_values($r);
                }
                break;

            case 'audit':
                $headers = ['Date', 'User', 'Action', 'Entity', 'IP'];
                $data = $this->db->fetchAllAssociative(
                    "SELECT al.created_at, COALESCE(u.name,'System'), al.action,
                            al.auditable_type, al.ip_address
                     FROM audit_logs al LEFT JOIN users u ON u.id = al.user_id
                     WHERE al.organization_id = ? ORDER BY al.created_at DESC LIMIT 1000", [$orgId]
                );
                foreach ($data as $r) {
                    $rows[] = array_values($r);
                }
                break;

            default:
                $response->getBody()->write('Unknown export type.');
                return $response->withStatus(400);
        }

        $filename = "expirytrack_{$type}_" . date('Ymd') . '.csv';
        $csv = implode(',', $headers) . "\n";
        foreach ($rows as $row) {
            $csv .= implode(',', array_map(fn($v) => '"' . str_replace('"', '""', (string)$v) . '"', $row)) . "\n";
        }

        $response->getBody()->write($csv);
        return $response
            ->withHeader('Content-Type', 'text/csv')
            ->withHeader('Content-Disposition', "attachment; filename=\"{$filename}\"");
    }
}
