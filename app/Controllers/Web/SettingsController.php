<?php

declare(strict_types=1);

namespace App\Controllers\Web;

use App\Auth\TenantContext;
use App\Services\AuditService;
use App\Support\Session;
use Doctrine\DBAL\Connection;
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Twig\Environment as Twig;

final class SettingsController
{
    public function __construct(
        private readonly Connection    $db,
        private readonly Twig          $twig,
        private readonly Session       $session,
        private readonly TenantContext $tenant,
        private readonly AuditService  $audit,
    ) {}

    // ── Settings overview (org + notification preferences) ───────────────────

    public function index(Request $req, Response $res): Response
    {
        $user  = $req->getAttribute('user');
        $org   = $req->getAttribute('organization');

        $notificationRules = $this->db->fetchAllAssociative(
            "SELECT * FROM notification_rules WHERE organization_id = ? ORDER BY days_before DESC",
            [(int) $org['id']]
        );

        $html = $this->twig->render('settings/index.twig', [
            'current_user'         => $user,
            'current_org'          => $org,
            'csrf_token'           => $this->session->getCsrfToken(),
            'flash'                => $this->session->pullFlash(),
            'notification_rules'   => $notificationRules,
            'two_factor_enabled'   => (bool) $user['two_factor_enabled'],
            'unread_notifications' => 0,
            'nav_permissions'      => $req->getAttribute('nav_permissions', []),
            'current_route'        => 'settings.index',
        ]);
        $res->getBody()->write($html);
        return $res;
    }

    // ── Update organization profile ───────────────────────────────────────────

    public function updateOrganization(Request $req, Response $res): Response
    {
        $user  = $req->getAttribute('user');
        $org   = $req->getAttribute('organization');
        $body  = (array) $req->getParsedBody();

        $name     = trim((string) ($body['name'] ?? ''));
        $email    = trim((string) ($body['email'] ?? ''));
        $timezone = trim((string) ($body['timezone'] ?? 'Africa/Kampala'));
        $currency = trim((string) ($body['currency'] ?? 'UGX'));

        if (! $name) {
            $this->session->flash('error', 'Organization name is required.');
            return $res->withHeader('Location', '/settings')->withStatus(302);
        }

        $this->db->executeStatement(
            "UPDATE organizations SET name = ?, email = ?, timezone = ?, currency = ?, updated_at = NOW() WHERE id = ?",
            [$name, $email, $timezone, $currency, (int) $org['id']]
        );

        $this->audit->log('organization.updated', 'organizations', (int) $org['id'],
            ['name' => $org['name']], ['name' => $name], (int) $user['id']
        );

        $this->session->flash('success', 'Organization settings updated.');
        return $res->withHeader('Location', '/settings')->withStatus(302);
    }

    // ── Update notification preferences (toggle existing rules on/off) ───────

    public function updateNotifications(Request $req, Response $res): Response
    {
        $user = $req->getAttribute('user');
        $org  = $req->getAttribute('organization');
        $body = (array) $req->getParsedBody();

        $enabledRuleIds = array_map('intval', (array) ($body['active_rules'] ?? []));

        $allRules = $this->db->fetchAllAssociative(
            "SELECT id FROM notification_rules WHERE organization_id = ?", [(int) $org['id']]
        );

        foreach ($allRules as $rule) {
            $isActive = in_array((int) $rule['id'], $enabledRuleIds, true);
            $this->db->executeStatement(
                "UPDATE notification_rules SET is_active = ?, updated_at = NOW() WHERE id = ?",
                [(int) $isActive, $rule['id']]
            );
        }

        $this->audit->log('notification_rules.updated', 'notification_rules', null, null,
            ['active_rule_ids' => $enabledRuleIds], (int) $user['id']
        );

        $this->session->flash('success', 'Notification preferences updated.');
        return $res->withHeader('Location', '/settings')->withStatus(302);
    }

    // ── Update security (password change) ─────────────────────────────────────

    public function updateSecurity(Request $req, Response $res): Response
    {
        $user = $req->getAttribute('user');
        $body = (array) $req->getParsedBody();

        $current = (string) ($body['current_password'] ?? '');
        $new     = (string) ($body['new_password'] ?? '');
        $confirm = (string) ($body['confirm_password'] ?? '');

        $fullUser = $this->db->fetchAssociative("SELECT * FROM users WHERE id = ?", [(int) $user['id']]);

        if (! $fullUser || ! password_verify($current, $fullUser['password'])) {
            $this->session->flash('error', 'Current password is incorrect.');
            return $res->withHeader('Location', '/settings')->withStatus(302);
        }
        if (strlen($new) < 8) {
            $this->session->flash('error', 'New password must be at least 8 characters.');
            return $res->withHeader('Location', '/settings')->withStatus(302);
        }
        if ($new !== $confirm) {
            $this->session->flash('error', 'New password and confirmation do not match.');
            return $res->withHeader('Location', '/settings')->withStatus(302);
        }

        $hash = password_hash($new, PASSWORD_ARGON2ID, [
            'memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1,
        ]);

        $this->db->executeStatement(
            "UPDATE users SET password = ?, updated_at = NOW() WHERE id = ?",
            [$hash, (int) $user['id']]
        );

        $this->audit->log('user.password_changed', 'users', (int) $user['id'], null, null, (int) $user['id']);

        $this->session->flash('success', 'Password changed successfully.');
        return $res->withHeader('Location', '/settings')->withStatus(302);
    }

    // ── User profile (view + update own name/email) ───────────────────────────

    public function profile(Request $req, Response $res): Response
    {
        $user = $req->getAttribute('user');
        $org  = $req->getAttribute('organization');

        $recentActivity = $this->db->fetchAllAssociative(
            "SELECT * FROM audit_logs WHERE user_id = ? ORDER BY created_at DESC LIMIT 20",
            [(int) $user['id']]
        );

        $roles = $this->db->fetchAllAssociative(
            "SELECT r.name FROM roles r JOIN user_roles ur ON ur.role_id = r.id WHERE ur.user_id = ?",
            [(int) $user['id']]
        );

        $html = $this->twig->render('settings/profile.twig', [
            'current_user'         => $user,
            'current_org'          => $org,
            'csrf_token'           => $this->session->getCsrfToken(),
            'flash'                => $this->session->pullFlash(),
            'recent_activity'      => $recentActivity,
            'roles'                => array_column($roles, 'name'),
            'two_factor_enabled'   => (bool) $user['two_factor_enabled'],
            'unread_notifications' => 0,
            'nav_permissions'      => $req->getAttribute('nav_permissions', []),
            'current_route'        => 'settings.profile',
        ]);
        $res->getBody()->write($html);
        return $res;
    }

    // ── Update own profile ────────────────────────────────────────────────────

    public function updateProfile(Request $req, Response $res): Response
    {
        $user = $req->getAttribute('user');
        $body = (array) $req->getParsedBody();

        $name  = trim((string) ($body['name'] ?? ''));
        $email = trim((string) ($body['email'] ?? ''));

        if (! $name || ! $email) {
            $this->session->flash('error', 'Name and email are required.');
            return $res->withHeader('Location', '/profile')->withStatus(302);
        }

        $emailTaken = $this->db->fetchOne(
            "SELECT id FROM users WHERE email = ? AND id != ?", [$email, (int) $user['id']]
        );
        if ($emailTaken) {
            $this->session->flash('error', 'That email is already in use by another account.');
            return $res->withHeader('Location', '/profile')->withStatus(302);
        }

        $this->db->executeStatement(
            "UPDATE users SET name = ?, email = ?, updated_at = NOW() WHERE id = ?",
            [$name, $email, (int) $user['id']]
        );

        $this->audit->log('user.profile_updated', 'users', (int) $user['id'],
            ['name' => $user['name'], 'email' => $user['email']],
            ['name' => $name, 'email' => $email],
            (int) $user['id']
        );

        $this->session->flash('success', 'Profile updated.');
        return $res->withHeader('Location', '/profile')->withStatus(302);
    }
}
