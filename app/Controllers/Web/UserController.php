<?php

declare(strict_types=1);

namespace App\Controllers\Web;

use App\Auth\{RbacService, TenantContext};
use App\Services\AuditService;
use App\Support\Session;
use Doctrine\DBAL\Connection;
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Ramsey\Uuid\Uuid;
use Twig\Environment as Twig;

final class UserController
{
    public function __construct(
        private readonly Connection    $db,
        private readonly Twig          $twig,
        private readonly Session       $session,
        private readonly RbacService   $rbac,
        private readonly TenantContext $tenant,
        private readonly AuditService  $audit,
    ) {}

    // ── List users in the organization ────────────────────────────────────────

    public function index(Request $req, Response $res): Response
    {
        $user  = $req->getAttribute('user');
        $org   = $req->getAttribute('organization');
        $orgId = (int) $org['id'];

        $users = $this->db->fetchAllAssociative(
            "SELECT u.*, r.name AS role_name, r.slug AS role_slug
             FROM users u
             LEFT JOIN user_roles ur ON ur.user_id = u.id
             LEFT JOIN roles r ON r.id = ur.role_id
             WHERE u.organization_id = ? AND u.deleted_at IS NULL
             ORDER BY u.created_at ASC",
            [$orgId]
        );

        $roles = $this->db->fetchAllAssociative(
            "SELECT * FROM roles WHERE organization_id = ? OR is_system = 1 ORDER BY name",
            [$orgId]
        );

        $html = $this->twig->render('users/index.twig', [
            'current_user'        => $user,
            'current_org'         => $org,
            'csrf_token'          => $this->session->getCsrfToken(),
            'flash'               => $this->session->pullFlash(),
            'users'               => $users,
            'roles'               => $roles,
            'can_manage'          => $this->rbac->can((int) $user['id'], 'users.manage'),
            'unread_notifications'=> 0,
            'nav_permissions'     => $req->getAttribute('nav_permissions', []),
            'current_route'       => 'users.index',
        ]);
        $res->getBody()->write($html);
        return $res;
    }

    // ── Invite form ───────────────────────────────────────────────────────────

    public function inviteForm(Request $req, Response $res): Response
    {
        $user  = $req->getAttribute('user');
        $org   = $req->getAttribute('organization');
        $orgId = (int) $org['id'];

        $roles = $this->db->fetchAllAssociative(
            "SELECT * FROM roles WHERE organization_id = ? OR is_system = 1 ORDER BY name",
            [$orgId]
        );

        $html = $this->twig->render('users/invite.twig', [
            'current_user'        => $user,
            'current_org'         => $org,
            'csrf_token'          => $this->session->getCsrfToken(),
            'flash'               => $this->session->pullFlash(),
            'roles'               => $roles,
            'unread_notifications'=> 0,
            'nav_permissions'     => $req->getAttribute('nav_permissions', []),
            'current_route'       => 'users.invite',
        ]);
        $res->getBody()->write($html);
        return $res;
    }

    // ── Send invite ───────────────────────────────────────────────────────────

    public function invite(Request $req, Response $res): Response
    {
        $admin = $req->getAttribute('user');
        $org   = $req->getAttribute('organization');
        $orgId = (int) $org['id'];
        $body  = (array) $req->getParsedBody();

        $name    = trim((string) ($body['name'] ?? ''));
        $email   = trim((string) ($body['email'] ?? ''));
        $roleId  = (int) ($body['role_id'] ?? 0);

        if (! $name || ! $email || ! $roleId) {
            $this->session->flash('error', 'Name, email, and role are all required.');
            return $res->withHeader('Location', '/users/invite')->withStatus(302);
        }

        $existing = $this->db->fetchOne("SELECT id FROM users WHERE email = ?", [$email]);
        if ($existing) {
            $this->session->flash('error', 'A user with that email already exists.');
            return $res->withHeader('Location', '/users/invite')->withStatus(302);
        }

        // Plan limit check
        $subscription = $req->getAttribute('subscription');
        if ($subscription) {
            $plan = $this->db->fetchAssociative("SELECT max_users FROM plans WHERE id = ?", [(int) $subscription['plan_id']]);
            if ($plan && $plan['max_users'] !== null) {
                $currentCount = (int) $this->db->fetchOne(
                    "SELECT COUNT(*) FROM users WHERE organization_id = ? AND deleted_at IS NULL", [$orgId]
                );
                if ($currentCount >= (int) $plan['max_users']) {
                    $this->session->flash('error', "Your plan allows a maximum of {$plan['max_users']} users. Upgrade to invite more.");
                    return $res->withHeader('Location', '/users/invite')->withStatus(302);
                }
            }
        }

        $this->db->beginTransaction();
        try {
            $userUuid = Uuid::uuid4()->toString();
            // Temporary random password — user resets it via the invite-accept flow
            $tempPassword = bin2hex(random_bytes(16));

            $this->db->insert('users', [
                'organization_id' => $orgId,
                'uuid'            => $userUuid,
                'name'            => $name,
                'email'           => $email,
                'password'        => password_hash($tempPassword, PASSWORD_ARGON2ID),
                'status'          => 'invited',
                'created_at'      => date('Y-m-d H:i:s'),
                'updated_at'      => date('Y-m-d H:i:s'),
            ]);
            $newUserId = (int) $this->db->lastInsertId();

            $this->db->insert('user_roles', ['user_id' => $newUserId, 'role_id' => $roleId]);

            // Password-reset-style token doubles as the invite-acceptance link
            $token = bin2hex(random_bytes(32));
            $this->db->insert('password_resets', [
                'email'      => $email,
                'token'      => $token,
                'expires_at' => date('Y-m-d H:i:s', strtotime('+7 days')),
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            $this->db->insert('jobs', [
                'queue'        => 'default',
                'payload'      => json_encode([
                    'handler' => \App\Jobs\SendPasswordResetEmailJob::class,
                    'data'    => ['email' => $email, 'token' => $token, 'name' => $name, 'is_invite' => true],
                ]),
                'status'       => 'pending',
                'attempts'     => 0,
                'max_attempts' => 3,
                'available_at' => date('Y-m-d H:i:s'),
                'created_at'   => date('Y-m-d H:i:s'),
            ]);

            $this->db->commit();

            $this->audit->log('user.invited', 'users', $newUserId, null,
                ['email' => $email, 'role_id' => $roleId], (int) $admin['id']
            );

            $this->session->flash('success', "Invitation sent to {$email}.");
        } catch (\Throwable $e) {
            $this->db->rollBack();
            $this->session->flash('error', 'Could not send invitation. Try again.');
        }

        return $res->withHeader('Location', '/users')->withStatus(302);
    }

    // ── Suspend ───────────────────────────────────────────────────────────────

    public function suspend(Request $req, Response $res, array $args): Response
    {
        $admin = $req->getAttribute('user');
        $org   = $req->getAttribute('organization');
        $orgId = (int) $org['id'];

        $target = $this->db->fetchAssociative(
            "SELECT * FROM users WHERE uuid = ? AND organization_id = ?", [$args['uuid'], $orgId]
        );
        if (! $target) {
            $this->session->flash('error', 'User not found.');
            return $res->withHeader('Location', '/users')->withStatus(302);
        }
        if ((int) $target['id'] === (int) $admin['id']) {
            $this->session->flash('error', 'You cannot suspend your own account.');
            return $res->withHeader('Location', '/users')->withStatus(302);
        }

        $this->db->executeStatement(
            "UPDATE users SET status = 'suspended', updated_at = NOW() WHERE id = ?", [$target['id']]
        );

        $this->audit->log('user.suspended', 'users', (int) $target['id'],
            ['status' => $target['status']], ['status' => 'suspended'], (int) $admin['id']
        );

        $this->session->flash('success', "{$target['name']} has been suspended.");
        return $res->withHeader('Location', '/users')->withStatus(302);
    }

    // ── Activate ──────────────────────────────────────────────────────────────

    public function activate(Request $req, Response $res, array $args): Response
    {
        $admin = $req->getAttribute('user');
        $org   = $req->getAttribute('organization');
        $orgId = (int) $org['id'];

        $target = $this->db->fetchAssociative(
            "SELECT * FROM users WHERE uuid = ? AND organization_id = ?", [$args['uuid'], $orgId]
        );
        if (! $target) {
            $this->session->flash('error', 'User not found.');
            return $res->withHeader('Location', '/users')->withStatus(302);
        }

        $this->db->executeStatement(
            "UPDATE users SET status = 'active', updated_at = NOW() WHERE id = ?", [$target['id']]
        );

        $this->audit->log('user.activated', 'users', (int) $target['id'],
            ['status' => $target['status']], ['status' => 'active'], (int) $admin['id']
        );

        $this->session->flash('success', "{$target['name']} has been reactivated.");
        return $res->withHeader('Location', '/users')->withStatus(302);
    }

    // ── Assign role ───────────────────────────────────────────────────────────

    public function assignRole(Request $req, Response $res, array $args): Response
    {
        $admin = $req->getAttribute('user');
        $org   = $req->getAttribute('organization');
        $orgId = (int) $org['id'];
        $body  = (array) $req->getParsedBody();
        $roleId = (int) ($body['role_id'] ?? 0);

        $target = $this->db->fetchAssociative(
            "SELECT * FROM users WHERE uuid = ? AND organization_id = ?", [$args['uuid'], $orgId]
        );
        if (! $target || ! $roleId) {
            $this->session->flash('error', 'Invalid user or role.');
            return $res->withHeader('Location', '/users')->withStatus(302);
        }

        try {
            $this->rbac->assignRole((int) $target['id'], $roleId, $orgId);
            $this->audit->log('user.role_changed', 'users', (int) $target['id'], null,
                ['role_id' => $roleId], (int) $admin['id']
            );
            $this->session->flash('success', "Role updated for {$target['name']}.");
        } catch (\InvalidArgumentException $e) {
            $this->session->flash('error', $e->getMessage());
        }

        return $res->withHeader('Location', '/users')->withStatus(302);
    }

    // ── Activity log for a single user ────────────────────────────────────────

    public function activity(Request $req, Response $res, array $args): Response
    {
        $user  = $req->getAttribute('user');
        $org   = $req->getAttribute('organization');
        $orgId = (int) $org['id'];

        $target = $this->db->fetchAssociative(
            "SELECT * FROM users WHERE uuid = ? AND organization_id = ?", [$args['uuid'], $orgId]
        );
        if (! $target) {
            $res->getBody()->write('User not found.');
            return $res->withStatus(404);
        }

        $logs = $this->db->fetchAllAssociative(
            "SELECT * FROM audit_logs WHERE user_id = ? AND organization_id = ?
             ORDER BY created_at DESC LIMIT 200",
            [(int) $target['id'], $orgId]
        );

        $html = $this->twig->render('users/activity.twig', [
            'current_user'        => $user,
            'current_org'         => $org,
            'csrf_token'          => $this->session->getCsrfToken(),
            'flash'               => $this->session->pullFlash(),
            'target_user'         => $target,
            'logs'                => $logs,
            'unread_notifications'=> 0,
            'nav_permissions'     => $req->getAttribute('nav_permissions', []),
            'current_route'       => 'users.activity',
        ]);
        $res->getBody()->write($html);
        return $res;
    }
}
