<?php declare(strict_types=1);
namespace App\Middleware;

use App\Auth\AuthManager;
use App\Auth\TenantContext;
use App\Auth\RbacService;
use App\Support\{Session, Cache, Config};
use Doctrine\DBAL\Connection;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};
use Slim\Psr7\Response;

// ── AuthMiddleware ────────────────────────────────────────────────────────────
// Ensures the request has a valid authenticated session.
// Attaches the user to request attributes for downstream use.

final class AuthMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly AuthManager $auth,
        private readonly Session     $session,
    ) {}

    public function process(ServerRequestInterface $req, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->session->start();

        $user = $this->auth->user();

        if (! $user) {
            $response = new Response();
            return $response->withHeader('Location', '/login')->withStatus(302);
        }

        // Attach resolved user to request attributes
        $req = $req->withAttribute('user', $user);
        $req = $req->withAttribute('user_id', (int) $user['id']);

        return $handler->handle($req);
    }
}

// ── GuestMiddleware ───────────────────────────────────────────────────────────
// Redirects logged-in users away from guest-only pages (login, register).

final class GuestMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly AuthManager $auth,
        private readonly Session     $session,
    ) {}

    public function process(ServerRequestInterface $req, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->session->start();

        if ($this->auth->check()) {
            $response = new Response();
            return $response->withHeader('Location', '/')->withStatus(302);
        }

        return $handler->handle($req);
    }
}

// ── TenantMiddleware ──────────────────────────────────────────────────────────
// Resolves and binds the active tenant to TenantContext.
// MUST run after AuthMiddleware so user is available.

final class TenantMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly Connection    $db,
        private readonly \App\Auth\RbacService $rbac,
    ) {}

    public function process(ServerRequestInterface $req, RequestHandlerInterface $handler): ResponseInterface
    {
        $user = $req->getAttribute('user');

        if (! $user) {
            // Should not reach here if AuthMiddleware ran first
            $response = new Response();
            return $response->withHeader('Location', '/login')->withStatus(302);
        }

        // Fetch full organization row
        $org = $this->db->fetchAssociative(
            "SELECT * FROM organizations WHERE id = ? AND deleted_at IS NULL",
            [(int) $user['organization_id']]
        );

        if (! $org) {
            $response = new Response();
            $response->getBody()->write('Organization not found');
            return $response->withStatus(404);
        }

        $this->tenantContext->set($org);
        $req = $req->withAttribute('organization', $org);

        // Pre-compute nav permission flags once per request — every controller
        // passes this through to the layout via 'nav_permissions' so the
        // sidebar can gate links without each controller remembering to
        // pass the right slug. Avoids the slug-mismatch bug where nav items
        // and RbacService disagreed on permission names (products.view vs
        // view_products) and silently always rendered, or always hid.
        $userId = (int) $user['id'];
        $req = $req->withAttribute('nav_permissions', [
            'products.view' => $this->rbac->can($userId, 'products.view'),
            'batches.view'  => $this->rbac->can($userId, 'batches.view'),
            'reports.view'  => $this->rbac->can($userId, 'reports.view'),
            'users.view'    => $this->rbac->can($userId, 'users.view'),
            'billing.view'  => $this->rbac->can($userId, 'billing.view'),
        ]);

        return $handler->handle($req);
    }
}

// ── CsrfMiddleware ────────────────────────────────────────────────────────────
// Validates CSRF token on state-mutating requests (POST/PUT/DELETE/PATCH).
// Token is stored in session and submitted in form field '_csrf' or header 'X-CSRF-Token'.

final class CsrfMiddleware implements MiddlewareInterface
{
    private const EXEMPT_PATHS = ['/webhooks']; // Prefix match

    public function __construct(private readonly Session $session) {}

    public function process(ServerRequestInterface $req, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->session->start();

        $method = strtoupper($req->getMethod());
        $path   = $req->getUri()->getPath();

        // Only validate mutating requests
        if (! in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $handler->handle($req);
        }

        // Exempt webhook paths
        foreach (self::EXEMPT_PATHS as $exempt) {
            if (str_starts_with($path, $exempt)) {
                return $handler->handle($req);
            }
        }

        $token    = $this->session->getCsrfToken();
        $body     = (array) $req->getParsedBody();
        $submitted = $body['_csrf'] ?? $req->getHeaderLine('X-CSRF-Token');

        if (! $submitted || ! hash_equals($token, $submitted)) {
            $response = new Response();
            $response->getBody()->write('Invalid or missing CSRF token. Go back and try again.');
            return $response->withStatus(419);
        }

        return $handler->handle($req);
    }
}

// ── RateLimitMiddleware ───────────────────────────────────────────────────────
// Applies per-IP rate limiting for sensitive routes.

final class RateLimitMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly Cache  $cache,
        private readonly Config $config,
    ) {}

    public function process(ServerRequestInterface $req, RequestHandlerInterface $handler): ResponseInterface
    {
        $ip      = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $path    = $req->getUri()->getPath();
        $key     = 'ratelimit_' . md5($ip . $path);
        $limit   = $this->config->get('security.rate_limit_login', 30);

        $count = $this->cache->increment($key, 60);

        if ($count > $limit) {
            $response = new Response();
            $response->getBody()->write(json_encode(['error' => 'Too many requests']));
            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withHeader('Retry-After', '60')
                ->withStatus(429);
        }

        return $handler->handle($req);
    }
}

// ── SubscriptionMiddleware ────────────────────────────────────────────────────
// Enforces subscription state. Grace period = read-only access.
// Suspended = redirect to billing with explanation.

final class SubscriptionMiddleware implements MiddlewareInterface
{
    private const READ_ONLY_PATHS = ['/batches', '/products', '/reports', '/notifications'];
    private const BYPASS_PATHS    = ['/billing', '/settings', '/logout'];

    public function __construct(private readonly Connection $db) {}

    public function process(ServerRequestInterface $req, RequestHandlerInterface $handler): ResponseInterface
    {
        $org  = $req->getAttribute('organization');
        $path = $req->getUri()->getPath();

        if (! $org) {
            return $handler->handle($req);
        }

        // Always allow billing and logout
        foreach (self::BYPASS_PATHS as $bypass) {
            if (str_starts_with($path, $bypass)) {
                return $handler->handle($req);
            }
        }

        $subscription = $this->db->fetchAssociative(
            "SELECT * FROM subscriptions WHERE organization_id = ? ORDER BY id DESC LIMIT 1",
            [(int) $org['id']]
        );

        // No subscription and trial expired → billing wall
        if (! $subscription) {
            $trialEnds = $org['trial_ends_at'] ? strtotime($org['trial_ends_at']) : 0;
            if ($trialEnds && $trialEnds < time()) {
                $response = new Response();
                return $response->withHeader('Location', '/billing/plans')->withStatus(302);
            }
            return $handler->handle($req);
        }

        $status = $subscription['status'];

        if ($status === 'suspended' || $status === 'cancelled') {
            $response = new Response();
            return $response->withHeader('Location', '/billing')->withStatus(302);
        }

        // Grace period: allow GETs to read-only paths, block mutations
        if ($status === 'grace') {
            if ($req->getMethod() !== 'GET') {
                $response = new Response();
                $response->getBody()->write(
                    '<p>Your subscription has expired. <a href="/billing">Renew now</a> to continue.</p>'
                );
                return $response->withStatus(402);
            }
        }

        $req = $req->withAttribute('subscription', $subscription);

        return $handler->handle($req);
    }
}

// ── ApiAuthMiddleware ─────────────────────────────────────────────────────────
// Validates Bearer token for API routes.

final class ApiAuthMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly Connection    $db,
        private readonly TenantContext $tenantContext,
    ) {}

    public function process(ServerRequestInterface $req, RequestHandlerInterface $handler): ResponseInterface
    {
        $authHeader = $req->getHeaderLine('Authorization');

        if (! str_starts_with($authHeader, 'Bearer ')) {
            return $this->unauthorized('Missing Bearer token');
        }

        $token = substr($authHeader, 7);
        $hash  = hash('sha256', $token);

        $apiToken = $this->db->fetchAssociative(
            "SELECT at.*, u.id AS user_id, u.organization_id, u.status AS user_status
             FROM api_tokens at
             JOIN users u ON u.id = at.user_id
             WHERE at.token_hash = ? AND (at.expires_at IS NULL OR at.expires_at > NOW())",
            [$hash]
        );

        if (! $apiToken || $apiToken['user_status'] !== 'active') {
            return $this->unauthorized('Invalid or expired token');
        }

        // Update last used
        $this->db->executeStatement(
            'UPDATE api_tokens SET last_used_at = NOW() WHERE id = ?',
            [$apiToken['id']]
        );

        $req = $req->withAttribute('user_id', (int) $apiToken['user_id'])
                   ->withAttribute('organization_id', (int) $apiToken['organization_id']);

        return $handler->handle($req);
    }

    private function unauthorized(string $msg): ResponseInterface
    {
        $response = new Response();
        $response->getBody()->write(json_encode(['error' => $msg]));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(401);
    }
}

// ── AdminAuthMiddleware ───────────────────────────────────────────────────────
// Separate guard for platform admin routes.

final class AdminAuthMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly Session    $session,
        private readonly Connection $db,
        private readonly \App\Auth\RbacService $rbac,
    ) {}

    public function process(ServerRequestInterface $req, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->session->start();
        $adminId = $this->session->get('_admin_user_id');

        // Prefer unified session user (migrated users) — fall back to legacy admin session
        $userId = $this->session->getUserId();

        if ($userId) {
            // Use RBAC to check platform_admin role
            if (! $this->rbac->hasRole((int) $userId, 'platform_admin')) {
                $response = new Response();
                $response->getBody()->write('Forbidden — platform admin role required.');
                return $response->withStatus(403);
            }
            $user = $this->db->fetchAssociative('SELECT * FROM users WHERE id = ? AND status = "active"', [(int) $userId]);
            $req = $req->withAttribute('admin_user', $user);
            return $handler->handle($req);
        }

        // Legacy fallback: keep supporting direct admin_users session until migration verified
        if (! $adminId) {
            $response = new Response();
            return $response->withHeader('Location', '/admin/login')->withStatus(302);
        }

        $admin = $this->db->fetchAssociative(
            'SELECT * FROM admin_users WHERE id = ? AND is_active = 1',
            [(int) $adminId]
        );

        if (! $admin) {
            $response = new Response();
            return $response->withHeader('Location', '/admin/login')->withStatus(302);
        }

        $req = $req->withAttribute('admin_user', $admin);
        return $handler->handle($req);
    }
}

// ── RoutePermissionMiddleware ───────────────────────────────────────────────
// Maps the matched route name to a required permission slug and enforces it
// server-side, after AuthMiddleware has resolved the user. This closes the
// gap where controllers only used RbacService::can() to hide UI elements
// (e.g. 'can_edit' template flags) without blocking the underlying action —
// previously an authenticated user of ANY role could POST directly to a
// mutating route regardless of what the UI showed them.
//
// Must run after AuthMiddleware (needs user_id) and Slim's routing middleware
// (needs the matched route). Route names not listed in MAP are allowed
// through unchecked — every authenticated user can view/act on them
// (e.g. dashboard, own profile, notifications).

final class RoutePermissionMiddleware implements MiddlewareInterface
{
    /** route name => required permission slug */
    private const MAP = [
        // Billing — only owners/billing managers should commit org spend
        'billing.subscribe'        => 'billing.manage',
        'billing.pay'              => 'billing.manage',
        'billing.plans'            => 'billing.view',
        'billing.index'            => 'billing.view',
        'billing.invoices'         => 'billing.view',
        'billing.invoice'          => 'billing.view',

        // Reports — financial and audit data is sensitive
        'reports.financial'        => 'billing.view',
        'reports.audit'            => 'audit.view',
        'reports.export'           => 'reports.view',
        'reports.expiry'           => 'reports.view',
        'reports.inventory'        => 'reports.view',
        'reports.index'            => 'reports.view',

        // Users & roles
        'users.index'              => 'users.view',
        'users.invite'             => 'users.manage',
        'users.invite.send'        => 'users.manage',
        'users.suspend'            => 'users.manage',
        'users.activate'           => 'users.manage',
        'users.role'               => 'users.manage',
        'users.activity'           => 'users.view',

        // Settings
        'settings.org'             => 'settings.manage',
        'settings.security'        => 'settings.manage',
        'settings.notifications'   => 'settings.manage',

        // Notification rule management (not viewing your own in-app feed)
        'notifications.rules'        => 'notifications.manage',
        'notifications.rules.create' => 'notifications.manage',
        'notifications.rules.store'  => 'notifications.manage',
        'notifications.rules.update' => 'notifications.manage',
        'notifications.rules.delete' => 'notifications.manage',
        'notifications.logs'         => 'notifications.manage',

        // Batch quantity mutation and disposal
        'batches.quantity'         => 'batches.edit',
        'batches.dispose'          => 'batches.edit',
        'batches.store'            => 'batches.create',
        'batches.update'           => 'batches.edit',

        'products.store'           => 'products.create',
        'products.update'          => 'products.edit',
        'products.archive'         => 'products.delete',
        'products.import'         => 'products.create',
    ];

    public function __construct(private readonly RbacService $rbac) {}

    public function process(ServerRequestInterface $req, RequestHandlerInterface $handler): ResponseInterface
    {
        $route = \Slim\Routing\RouteContext::fromRequest($req)->getRoute();
        $name  = $route?->getName();

        if ($name === null || ! isset(self::MAP[$name])) {
            // No mapping = no extra restriction beyond "must be logged in"
            return $handler->handle($req);
        }

        $userId = (int) $req->getAttribute('user_id');
        if (! $this->rbac->can($userId, self::MAP[$name])) {
            $response = new Response();
            $response->getBody()->write(
                'Forbidden — you do not have permission to perform this action.'
            );
            return $response->withStatus(403);
        }

        return $handler->handle($req);
    }
}
