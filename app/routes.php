<?php

declare(strict_types=1);

use Slim\App;
use Slim\Routing\RouteCollectorProxy;
use Psr\Container\ContainerInterface;
use App\Middleware\AuthMiddleware;
use App\Middleware\TenantMiddleware;
use App\Middleware\GuestMiddleware;
use App\Middleware\SubscriptionMiddleware;
use App\Middleware\RoutePermissionMiddleware;
use App\Middleware\RateLimitMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Controllers\Web\AuthController;
use App\Controllers\Web\DashboardController;
use App\Controllers\Web\ProductController;
use App\Controllers\Web\BatchController;
use App\Controllers\Web\NotificationController;
use App\Controllers\Web\BillingController;
use App\Controllers\Web\UserController;
use App\Controllers\Web\ReportController;
use App\Controllers\Web\SettingsController;
use App\Controllers\Webhooks\MarzPayWebhookController;
use App\Controllers\Api\V1\ProductApiController;
use App\Controllers\Api\V1\BatchApiController;
use App\Controllers\Admin\AdminDashboardController;
use App\Controllers\Admin\AdminOrganizationController;
use App\Controllers\Admin\AdminPlanController;
use App\Controllers\Admin\AdminMasterDataController;

return function (App $app, ContainerInterface $c): void {

    // ── Health check ──────────────────────────────────────────────────────────
    $app->get('/health', function ($req, $res) use ($c) {
        $db = $c->get(\Doctrine\DBAL\Connection::class);
        try {
            $db->executeQuery('SELECT 1');
            $status = ['status' => 'ok', 'db' => 'ok', 'time' => date('c')];
            $code   = 200;
        } catch (\Throwable $e) {
            $status = ['status' => 'degraded', 'db' => 'error'];
            $code   = 503;
        }
        $res->getBody()->write(json_encode($status));
        return $res->withHeader('Content-Type', 'application/json')->withStatus($code);
    });

    // ── Webhook (no CSRF, signature-verified in handler) ──────────────────────
    $app->post('/webhooks/marzpay/{secret}', [MarzPayWebhookController::class, 'handle']);

    // ── Guest routes ──────────────────────────────────────────────────────────
    $app->group('', function (RouteCollectorProxy $group) {
        $group->get('/login',                   [AuthController::class, 'loginForm'])->setName('login');
        $group->post('/login',                  [AuthController::class, 'login']);
        $group->get('/register',                [AuthController::class, 'registerForm'])->setName('register');
        $group->post('/register',               [AuthController::class, 'register']);
        $group->get('/forgot-password',         [AuthController::class, 'forgotForm'])->setName('password.forgot');
        $group->post('/forgot-password',        [AuthController::class, 'forgot']);
        $group->get('/reset-password/{token}',  [AuthController::class, 'resetForm'])->setName('password.reset');
        $group->post('/reset-password/{token}', [AuthController::class, 'reset']);
        $group->get('/verify-email/{token}',    [AuthController::class, 'verifyEmail'])->setName('email.verify');
        $group->get('/two-factor',              [AuthController::class, 'twoFactorForm'])->setName('2fa.challenge');
        $group->post('/two-factor',             [AuthController::class, 'twoFactor']);
    })->add($c->get(RateLimitMiddleware::class))
      ->add($c->get(CsrfMiddleware::class))
      ->add($c->get(GuestMiddleware::class));

    // ── Authenticated + tenant-scoped application routes ─────────────────────
    $app->group('', function (RouteCollectorProxy $group) {

        $group->post('/logout', [AuthController::class, 'logout'])->setName('logout');

        // 2FA settings
        $group->get('/settings/2fa/setup',    [AuthController::class, 'twoFactorSetupForm'])->setName('2fa.setup');
        $group->post('/settings/2fa/enable',  [AuthController::class, 'twoFactorEnable']);
        $group->post('/settings/2fa/disable', [AuthController::class, 'twoFactorDisable']);

        // ── Dashboard ─────────────────────────────────────────────────────────
        $group->get('/', [DashboardController::class, 'index'])->setName('dashboard');

        // ── Products ──────────────────────────────────────────────────────────
        $group->group('/products', function (RouteCollectorProxy $g) {
            $g->get('',                     [ProductController::class, 'index'])->setName('products.index');
            $g->get('/create',              [ProductController::class, 'create'])->setName('products.create');
            $g->post('',                    [ProductController::class, 'store'])->setName('products.store');
            $g->get('/import/form',         [ProductController::class, 'importForm'])->setName('products.import.form');
            $g->post('/import',             [ProductController::class, 'import'])->setName('products.import');
            $g->get('/export',              [ProductController::class, 'export'])->setName('products.export');
            $g->get('/{uuid:[0-9a-fA-F\-]+}',          [ProductController::class, 'show'])->setName('products.show');
            $g->get('/{uuid:[0-9a-fA-F\-]+}/edit',     [ProductController::class, 'edit'])->setName('products.edit');
            $g->post('/{uuid:[0-9a-fA-F\-]+}',         [ProductController::class, 'update'])->setName('products.update');
            $g->post('/{uuid:[0-9a-fA-F\-]+}/archive', [ProductController::class, 'archive'])->setName('products.archive');
        });

        // ── Batches ───────────────────────────────────────────────────────────
        $group->group('/batches', function (RouteCollectorProxy $g) {
            $g->get('',                      [BatchController::class, 'index'])->setName('batches.index');
            $g->get('/create',               [BatchController::class, 'create'])->setName('batches.create');
            $g->post('',                     [BatchController::class, 'store'])->setName('batches.store');
            $g->get('/expiring',             [BatchController::class, 'expiring'])->setName('batches.expiring');
            $g->get('/expired',              [BatchController::class, 'expired'])->setName('batches.expired');
            $g->get('/{uuid:[0-9a-fA-F\-]+}',          [BatchController::class, 'show'])->setName('batches.show');
            $g->get('/{uuid:[0-9a-fA-F\-]+}/edit',     [BatchController::class, 'edit'])->setName('batches.edit');
            $g->post('/{uuid:[0-9a-fA-F\-]+}',         [BatchController::class, 'update'])->setName('batches.update');
            $g->post('/{uuid:[0-9a-fA-F\-]+}/dispose', [BatchController::class, 'dispose'])->setName('batches.dispose');
            // Quantity update / recount
            $g->post('/{uuid:[0-9a-fA-F\-]+}/quantity',[BatchController::class, 'updateQuantity'])->setName('batches.quantity');
        });

        // ── Notifications ─────────────────────────────────────────────────────
        $group->group('/notifications', function (RouteCollectorProxy $g) {
            $g->get('',                    [NotificationController::class, 'index'])->setName('notifications.index');
            $g->get('/rules',              [NotificationController::class, 'rules'])->setName('notifications.rules');
            $g->get('/rules/create',       [NotificationController::class, 'createRule'])->setName('notifications.rules.create');
            $g->post('/rules',             [NotificationController::class, 'storeRule'])->setName('notifications.rules.store');
            $g->post('/rules/{id}',        [NotificationController::class, 'updateRule'])->setName('notifications.rules.update');
            $g->post('/rules/{id}/delete', [NotificationController::class, 'deleteRule'])->setName('notifications.rules.delete');
            $g->get('/logs',               [NotificationController::class, 'logs'])->setName('notifications.logs');
            // Mark in-app notification as read
            $g->post('/mark-read/{id}',    [NotificationController::class, 'markRead'])->setName('notifications.markRead');
            $g->post('/mark-all-read',     [NotificationController::class, 'markAllRead'])->setName('notifications.markAllRead');
        });

        // ── Billing ───────────────────────────────────────────────────────────
        $group->group('/billing', function (RouteCollectorProxy $g) {
            $g->get('',               [BillingController::class, 'index'])->setName('billing.index');
            $g->get('/plans',         [BillingController::class, 'plans'])->setName('billing.plans');
            $g->post('/subscribe',    [BillingController::class, 'subscribe'])->setName('billing.subscribe');
            $g->post('/pay/{invoice}',[BillingController::class, 'pay'])->setName('billing.pay');
            $g->get('/invoices',      [BillingController::class, 'invoices'])->setName('billing.invoices');
            $g->get('/invoices/{uuid}',[BillingController::class, 'invoice'])->setName('billing.invoice');
        });

        // ── Users & roles ─────────────────────────────────────────────────────
        $group->group('/users', function (RouteCollectorProxy $g) {
            $g->get('',                  [UserController::class, 'index'])->setName('users.index');
            $g->get('/invite',           [UserController::class, 'inviteForm'])->setName('users.invite');
            $g->post('/invite',          [UserController::class, 'invite'])->setName('users.invite.send');
            $g->post('/{uuid}/suspend',  [UserController::class, 'suspend'])->setName('users.suspend');
            $g->post('/{uuid}/activate', [UserController::class, 'activate'])->setName('users.activate');
            $g->post('/{uuid}/role',     [UserController::class, 'assignRole'])->setName('users.role');
            $g->get('/{uuid}/activity',  [UserController::class, 'activity'])->setName('users.activity');
        });

        // ── Reports ───────────────────────────────────────────────────────────
        $group->group('/reports', function (RouteCollectorProxy $g) {
            $g->get('',                            [ReportController::class, 'index'])->setName('reports.index');
            $g->get('/expiry',                     [ReportController::class, 'expiry'])->setName('reports.expiry');
            $g->get('/inventory',                  [ReportController::class, 'inventory'])->setName('reports.inventory');
            $g->get('/financial',                  [ReportController::class, 'financial'])->setName('reports.financial');
            $g->get('/audit',                      [ReportController::class, 'audit'])->setName('reports.audit');
            $g->get('/export/{type}/{format}',     [ReportController::class, 'export'])->setName('reports.export');
        });

        // ── Settings ──────────────────────────────────────────────────────────
        $group->group('/settings', function (RouteCollectorProxy $g) {
            $g->get('',                [SettingsController::class, 'index'])->setName('settings.index');
            $g->post('/organization',  [SettingsController::class, 'updateOrganization'])->setName('settings.org');
            $g->post('/notifications', [SettingsController::class, 'updateNotifications'])->setName('settings.notifications');
            $g->post('/security',      [SettingsController::class, 'updateSecurity'])->setName('settings.security');
        });

        // ── User profile ──────────────────────────────────────────────────────
        $group->get('/profile',  [SettingsController::class, 'profile'])->setName('profile');
        $group->post('/profile', [SettingsController::class, 'updateProfile'])->setName('profile.update');

    })->add($c->get(SubscriptionMiddleware::class))
      ->add($c->get(RoutePermissionMiddleware::class))
      ->add($c->get(TenantMiddleware::class))
      ->add($c->get(CsrfMiddleware::class))
      ->add($c->get(AuthMiddleware::class));

    // ── REST API v1 ───────────────────────────────────────────────────────────
    $app->group('/api/v1', function (RouteCollectorProxy $group) {
        $group->get('/products',         [ProductApiController::class, 'index']);
        $group->get('/products/{uuid}',  [ProductApiController::class, 'show']);
        $group->get('/batches',          [BatchApiController::class, 'index']);
        $group->get('/batches/expiring', [BatchApiController::class, 'expiring']);
        $group->get('/batches/{uuid}',   [BatchApiController::class, 'show']);
    })->add($c->get(\App\Middleware\ApiAuthMiddleware::class))
      ->add($c->get(TenantMiddleware::class))
      ->add($c->get(RateLimitMiddleware::class));

    // ── Platform Admin login (public) ──────────────────────────────────────────
    // Admin login now reuses the main login form but accepts role-based platform admins.
    // Keep legacy /admin/login POST behavior for backward compatibility: it will
    // still set '_admin_user_id' if an admin_users match occurs.
    $app->get('/admin/login', function ($req, $res) use ($c) {
        $session = $c->get(\App\Support\Session::class);
        $session->start();
        // Render the same login form but point to main /login action for unified flow
        $html = $c->get(\Twig\Environment::class)->render('auth/login.twig', [
            'csrf_token'  => $session->getCsrfToken(),
            'flash'       => $session->pullFlash(),
            'action'      => '/login',
            'button_text' => 'Sign In',
        ]);
        $res->getBody()->write($html);
        return $res;
    })->setName('admin.login');

    $app->post('/admin/login', function ($req, $res) use ($c) {
        // Legacy flow: allow admin_users to sign in and set admin session key
        $body     = (array) $req->getParsedBody();
        $email    = trim((string) ($body['email'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        $session  = $c->get(\App\Support\Session::class);
        $session->start();

        if (! $email || ! $password) {
            $session->flash('error', 'Email and password are required.');
            return $res->withHeader('Location', '/admin/login')->withStatus(302);
        }

        $db    = $c->get(\Doctrine\DBAL\Connection::class);
        $admin = $db->fetchAssociative('SELECT * FROM admin_users WHERE email = ? AND is_active = 1', [$email]);

        if ($admin && password_verify($password, $admin['password'])) {
            $session->set('_admin_user_id', (int) $admin['id']);
            $db->executeStatement('UPDATE admin_users SET last_login_at = NOW() WHERE id = ?', [$admin['id']]);
            return $res->withHeader('Location', '/admin')->withStatus(302);
        }

        // If legacy admin match failed, fall back to main user authentication — this
        // allows platform users (migrated into `users`) to sign in using the standard flow.
        try {
            $auth = $c->get(\App\Auth\AuthManager::class);
            $result = $auth->attempt($email, $password, $_SERVER['REMOTE_ADDR'] ?? '');

            if ($result['status'] === 'ok') {
                // If this user has platform_admin role, redirect to admin
                $user = $result['user'];
                $rbac = $c->get(\App\Auth\RbacService::class);
                if ($rbac->hasRole((int) $user['id'], 'platform_admin')) {
                    return $res->withHeader('Location', '/admin')->withStatus(302);
                }
                // Otherwise, go to main dashboard
                return $res->withHeader('Location', '/')->withStatus(302);
            }

            if ($result['status'] === '2fa_required') {
                // Redirect to main 2FA flow
                return $res->withHeader('Location', '/two-factor')->withStatus(302);
            }
        } catch (\Throwable $e) {
            // Fall through to error flash below
        }

        $session->flash('error', 'Invalid admin credentials.');
        return $res->withHeader('Location', '/admin/login')->withStatus(302);
    })->add($c->get(RateLimitMiddleware::class))
      ->add($c->get(CsrfMiddleware::class));

    // ── Platform Admin protected ───────────────────────────────────────────────
    $app->group('/admin', function (RouteCollectorProxy $group) {
        $group->get('',                              [AdminDashboardController::class, 'index'])->setName('admin.dashboard');
        $group->get('/organizations',                [AdminOrganizationController::class, 'index'])->setName('admin.orgs');
        $group->get('/organizations/{uuid}',         [AdminOrganizationController::class, 'show'])->setName('admin.orgs.show');
        $group->post('/organizations/{uuid}/suspend',[AdminOrganizationController::class, 'suspend']);
        $group->get('/plans',                        [AdminPlanController::class, 'index'])->setName('admin.plans');
        $group->post('/plans',                       [AdminPlanController::class, 'store'])->setName('admin.plans.store');
        $group->post('/plans/{id}',                  [AdminPlanController::class, 'update'])->setName('admin.plans.update');
        $group->get('/master-data/{type:categories|brands|suppliers}', [AdminMasterDataController::class, 'index'])->setName('admin.master-data');
        $group->post('/master-data/{type:categories|brands|suppliers}/store', [AdminMasterDataController::class, 'store']);
        $group->post('/master-data/{type:categories|brands|suppliers}/{id}/update', [AdminMasterDataController::class, 'update']);
        $group->post('/master-data/{type:categories|brands|suppliers}/{id}/delete', [AdminMasterDataController::class, 'delete']);
        // Admin audit log viewer
        $group->get('/audit',                        [AdminDashboardController::class, 'auditLog'])->setName('admin.audit');
    })->add($c->get(\App\Middleware\AdminAuthMiddleware::class));
};
