<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use Doctrine\DBAL\Connection;
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Twig\Environment as Twig;
use App\Support\Session;

final class AdminDashboardController
{
    public function __construct(
        private readonly Connection $db,
        private readonly Twig       $twig,
        private readonly Session    $session,
    ) {}

    public function index(Request $request, Response $response): Response
    {
        $admin = $request->getAttribute('admin_user');

        $stats = [
            'total_orgs'          => (int) $this->db->fetchOne("SELECT COUNT(*) FROM organizations WHERE deleted_at IS NULL"),
            'active_orgs'         => (int) $this->db->fetchOne("SELECT COUNT(*) FROM organizations WHERE status='active' AND deleted_at IS NULL"),
            'total_users'         => (int) $this->db->fetchOne("SELECT COUNT(*) FROM users WHERE deleted_at IS NULL"),
            'active_subscriptions'=> (int) $this->db->fetchOne("SELECT COUNT(*) FROM subscriptions WHERE status IN ('active','trialing')"),
            'revenue_this_month'  => (float) $this->db->fetchOne(
                "SELECT COALESCE(SUM(amount),0) FROM invoices WHERE status='paid' AND MONTH(paid_at)=MONTH(NOW()) AND YEAR(paid_at)=YEAR(NOW())"
            ),
            'open_invoices'       => (int) $this->db->fetchOne("SELECT COUNT(*) FROM invoices WHERE status='open'"),
        ];

        $summary = [
            'users' => (int) $this->db->fetchOne("SELECT COUNT(*) FROM users WHERE deleted_at IS NULL"),
            'subscriptions' => (int) $this->db->fetchOne("SELECT COUNT(*) FROM subscriptions WHERE status IN ('active','trialing')"),
            'plans' => (int) $this->db->fetchOne("SELECT COUNT(*) FROM plans WHERE is_active = 1"),
            'audit_events' => (int) $this->db->fetchOne("SELECT COUNT(*) FROM audit_logs"),
        ];

        $recent_orgs = $this->db->fetchAllAssociative(
            "SELECT o.*, p.name AS plan_name, s.status AS sub_status
             FROM organizations o
             LEFT JOIN subscriptions s ON s.organization_id = o.id AND s.id = (
                 SELECT id FROM subscriptions s2 WHERE s2.organization_id = o.id ORDER BY id DESC LIMIT 1
             )
             LEFT JOIN plans p ON p.id = s.plan_id
             WHERE o.deleted_at IS NULL
             ORDER BY o.created_at DESC LIMIT 10"
        );

        $recent_audit = $this->db->fetchAllAssociative(
            "SELECT al.*, COALESCE(u.name, 'System') AS user_name, o.name AS org_name
             FROM audit_logs al
             LEFT JOIN users u ON u.id = al.user_id
             LEFT JOIN organizations o ON o.id = al.organization_id
             ORDER BY al.created_at DESC LIMIT 20"
        );

        $html = $this->twig->render('admin/dashboard.twig', [
            'admin'       => $admin,
            'stats'       => $stats,
            'summary'     => $summary,
            'recent_orgs' => $recent_orgs,
            'recent_audit'=> $recent_audit,
            'csrf_token'  => $this->session->getCsrfToken(),
        ]);
        $response->getBody()->write($html);
        return $response;
    }

    public function auditLog(Request $request, Response $response): Response
    {
        $admin  = $request->getAttribute('admin_user');
        $params = $request->getQueryParams();

        $dateFrom    = $params['date_from'] ?? date('Y-m-d', strtotime('-7 days'));
        $dateTo      = $params['date_to']   ?? date('Y-m-d');
        $filterOrgId = (int) ($params['org_id'] ?? 0);
        $filterAction= $params['action'] ?? '';

        $conditions = ["DATE(al.created_at) BETWEEN '{$dateFrom}' AND '{$dateTo}'"];
        if ($filterOrgId)    $conditions[] = "al.organization_id = {$filterOrgId}";
        if ($filterAction)   $conditions[] = "al.action LIKE '%{$filterAction}%'";
        $where = implode(' AND ', $conditions);

        $logs = $this->db->fetchAllAssociative(
            "SELECT al.*, COALESCE(u.name,'System') AS user_name, u.email AS user_email,
                    o.name AS org_name, au.name AS admin_name
             FROM audit_logs al
             LEFT JOIN users u ON u.id = al.user_id
             LEFT JOIN organizations o ON o.id = al.organization_id
             LEFT JOIN admin_users au ON au.id = al.admin_user_id
             WHERE {$where}
             ORDER BY al.created_at DESC LIMIT 1000"
        );

        $orgs = $this->db->fetchAllAssociative("SELECT id, name FROM organizations WHERE deleted_at IS NULL ORDER BY name");

        $html = $this->twig->render('admin/audit.twig', [
            'admin'    => $admin,
            'logs'     => $logs,
            'orgs'     => $orgs,
            'filters'  => ['date_from' => $dateFrom, 'date_to' => $dateTo, 'org_id' => $filterOrgId, 'action' => $filterAction],
            'csrf_token' => $this->session->getCsrfToken(),
        ]);
        $response->getBody()->write($html);
        return $response;
    }
}
