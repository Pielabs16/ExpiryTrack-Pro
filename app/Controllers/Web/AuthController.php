<?php

declare(strict_types=1);

namespace App\Controllers\Web;

use App\Auth\AuthManager;
use App\Exceptions\{AuthException, AccountLockedException};
use App\Support\Session;
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Twig\Environment as Twig;
use Respect\Validation\Validator as v;

final class AuthController
{
    public function __construct(
        private readonly AuthManager $auth,
        private readonly Session     $session,
        private readonly Twig        $twig,
    ) {}

    // ── Login ─────────────────────────────────────────────────────────────────

    public function loginForm(Request $req, Response $res): Response
    {
        $flash = $this->session->pullFlash();
        $html  = $this->twig->render('auth/login.twig', [
            'csrf_token' => $this->session->getCsrfToken(),
            'nav_permissions' => $req->getAttribute('nav_permissions', []),
            'flash'      => $flash,
        ]);
        $res->getBody()->write($html);
        return $res;
    }

    public function login(Request $req, Response $res): Response
    {
        $body  = (array) $req->getParsedBody();
        $email = trim((string) ($body['email'] ?? ''));
        $pass  = (string) ($body['password'] ?? '');
        $ip    = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

        // Basic validation
        if (! $email || ! $pass) {
            $this->session->flash('error', 'Email and password are required.');
            return $res->withHeader('Location', '/login')->withStatus(302);
        }

        try {
            $result = $this->auth->attempt($email, $pass, $ip);

            if ($result['status'] === '2fa_required') {
                return $res->withHeader('Location', '/two-factor')->withStatus(302);
            }

            // Redirect to intended URL or dashboard
            $intended = $this->session->get('_intended', '/');
            $this->session->forget('_intended');
            return $res->withHeader('Location', $intended)->withStatus(302);

        } catch (AccountLockedException $e) {
            $this->session->flash('error', $e->getMessage());
            return $res->withHeader('Location', '/login')->withStatus(302);
        } catch (AuthException $e) {
            $this->session->flash('error', $e->getMessage());
            return $res->withHeader('Location', '/login')->withStatus(302);
        }
    }

    // ── 2FA Challenge ─────────────────────────────────────────────────────────

    public function twoFactorForm(Request $req, Response $res): Response
    {
        if (! $this->session->getPending2FA()) {
            return $res->withHeader('Location', '/login')->withStatus(302);
        }

        $html = $this->twig->render('auth/two-factor.twig', [
            'csrf_token' => $this->session->getCsrfToken(),
            'nav_permissions' => $req->getAttribute('nav_permissions', []),
            'flash'      => $this->session->pullFlash(),
        ]);
        $res->getBody()->write($html);
        return $res;
    }

    public function twoFactor(Request $req, Response $res): Response
    {
        $body = (array) $req->getParsedBody();
        $code = trim((string) ($body['code'] ?? ''));

        try {
            $this->auth->verify2FA($code);
            return $res->withHeader('Location', '/')->withStatus(302);
        } catch (AuthException $e) {
            $this->session->flash('error', $e->getMessage());
            return $res->withHeader('Location', '/two-factor')->withStatus(302);
        }
    }

    // ── Register ──────────────────────────────────────────────────────────────

    public function registerForm(Request $req, Response $res): Response
    {
        $html = $this->twig->render('auth/register.twig', [
            'csrf_token' => $this->session->getCsrfToken(),
            'nav_permissions' => $req->getAttribute('nav_permissions', []),
            'flash'      => $this->session->pullFlash(),
            'timezones'  => \DateTimeZone::listIdentifiers(\DateTimeZone::AFRICA),
        ]);
        $res->getBody()->write($html);
        return $res;
    }

    public function register(Request $req, Response $res): Response
    {
        $body = (array) $req->getParsedBody();

        $errors = $this->validateRegistration($body);
        if ($errors) {
            $this->session->flash('error', implode(' ', $errors));
            $this->session->flash('old', $body);
            return $res->withHeader('Location', '/register')->withStatus(302);
        }

        try {
            $user = $this->auth->register([
                'org_name' => trim($body['org_name']),
                'name'     => trim($body['name']),
                'email'    => trim(strtolower($body['email'])),
                'password' => $body['password'],
                'timezone' => $body['timezone'] ?? 'Africa/Kampala',
            ]);

            // Auto-login after registration
            $this->session->regenerate();
            $this->session->setUser((int) $user['id'], (int) $user['organization_id']);

            $this->session->flash('success', 'Welcome! Your account has been created. Please verify your email.');
            return $res->withHeader('Location', '/')->withStatus(302);

        } catch (\Throwable $e) {
            // Check for duplicate email
            if (str_contains($e->getMessage(), 'Duplicate entry')) {
                $this->session->flash('error', 'That email is already registered. Try logging in.');
            } else {
                $this->session->flash('error', 'Registration failed. Please try again.');
            }
            return $res->withHeader('Location', '/register')->withStatus(302);
        }
    }

    // ── Password Reset ────────────────────────────────────────────────────────

    public function forgotForm(Request $req, Response $res): Response
    {
        $html = $this->twig->render('auth/forgot-password.twig', [
            'csrf_token' => $this->session->getCsrfToken(),
            'nav_permissions' => $req->getAttribute('nav_permissions', []),
            'flash'      => $this->session->pullFlash(),
        ]);
        $res->getBody()->write($html);
        return $res;
    }

    public function forgot(Request $req, Response $res): Response
    {
        $body  = (array) $req->getParsedBody();
        $email = trim(strtolower((string) ($body['email'] ?? '')));

        if ($email) {
            $this->auth->sendPasswordReset($email);
        }

        // Always show same message — prevents email enumeration
        $this->session->flash('success', 'If that email exists, a reset link has been sent.');
        return $res->withHeader('Location', '/forgot-password')->withStatus(302);
    }

    public function resetForm(Request $req, Response $res, array $args): Response
    {
        $html = $this->twig->render('auth/reset-password.twig', [
            'csrf_token' => $this->session->getCsrfToken(),
            'nav_permissions' => $req->getAttribute('nav_permissions', []),
            'token'      => $args['token'],
            'flash'      => $this->session->pullFlash(),
        ]);
        $res->getBody()->write($html);
        return $res;
    }

    public function reset(Request $req, Response $res, array $args): Response
    {
        $body     = (array) $req->getParsedBody();
        $password = (string) ($body['password'] ?? '');
        $confirm  = (string) ($body['password_confirm'] ?? '');
        $token    = $args['token'];

        if (strlen($password) < 10) {
            $this->session->flash('error', 'Password must be at least 10 characters.');
            return $res->withHeader('Location', "/reset-password/{$token}")->withStatus(302);
        }

        if ($password !== $confirm) {
            $this->session->flash('error', 'Passwords do not match.');
            return $res->withHeader('Location', "/reset-password/{$token}")->withStatus(302);
        }

        if ($this->auth->resetPassword($token, $password)) {
            $this->session->flash('success', 'Password reset successfully. Please log in.');
            return $res->withHeader('Location', '/login')->withStatus(302);
        }

        $this->session->flash('error', 'This reset link is invalid or has expired.');
        return $res->withHeader('Location', '/forgot-password')->withStatus(302);
    }

    // ── Email verification ────────────────────────────────────────────────────

    public function verifyEmail(Request $req, Response $res, array $args): Response
    {
        $success = $this->auth->verifyEmail($args['token']);

        if ($success) {
            $this->session->flash('success', 'Email verified successfully!');
        } else {
            $this->session->flash('error', 'Verification link is invalid or has expired.');
        }

        return $res->withHeader('Location', '/')->withStatus(302);
    }

    // ── 2FA Setup (authenticated) ─────────────────────────────────────────────

    public function twoFactorSetupForm(Request $req, Response $res): Response
    {
        $userId = (int) $req->getAttribute('user_id');
        $setup  = $this->auth->setup2FA($userId);

        $html = $this->twig->render('auth/2fa-setup.twig', [
            'csrf_token' => $this->session->getCsrfToken(),
            'nav_permissions' => $req->getAttribute('nav_permissions', []),
            'qr_uri'     => $setup['qr_uri'],
            'secret'     => $setup['secret'],
            'flash'      => $this->session->pullFlash(),
        ]);
        $res->getBody()->write($html);
        return $res;
    }

    public function twoFactorEnable(Request $req, Response $res): Response
    {
        $body   = (array) $req->getParsedBody();
        $code   = trim((string) ($body['code'] ?? ''));
        $userId = (int) $req->getAttribute('user_id');

        try {
            $this->auth->enable2FA($userId, $code);
            $this->session->flash('success', '2FA enabled successfully. Keep your recovery codes safe.');
            return $res->withHeader('Location', '/settings')->withStatus(302);
        } catch (AuthException $e) {
            $this->session->flash('error', $e->getMessage());
            return $res->withHeader('Location', '/settings/2fa/setup')->withStatus(302);
        }
    }

    public function twoFactorDisable(Request $req, Response $res): Response
    {
        $body   = (array) $req->getParsedBody();
        $userId = (int) $req->getAttribute('user_id');

        try {
            $this->auth->disable2FA($userId, (string) ($body['password'] ?? ''));
            $this->session->flash('success', '2FA has been disabled.');
        } catch (AuthException $e) {
            $this->session->flash('error', $e->getMessage());
        }

        return $res->withHeader('Location', '/settings')->withStatus(302);
    }

    // ── Logout ────────────────────────────────────────────────────────────────

    public function logout(Request $req, Response $res): Response
    {
        $this->auth->logout();
        return $res->withHeader('Location', '/login')->withStatus(302);
    }

    // ── Private validation ────────────────────────────────────────────────────

    private function validateRegistration(array $data): array
    {
        $errors = [];

        if (empty(trim($data['org_name'] ?? ''))) {
            $errors[] = 'Organization name is required.';
        }
        if (empty(trim($data['name'] ?? ''))) {
            $errors[] = 'Your name is required.';
        }
        if (! filter_var($data['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'A valid email address is required.';
        }
        if (strlen($data['password'] ?? '') < 10) {
            $errors[] = 'Password must be at least 10 characters.';
        }
        if (($data['password'] ?? '') !== ($data['password_confirm'] ?? '')) {
            $errors[] = 'Passwords do not match.';
        }

        return $errors;
    }
}
