<?php

declare(strict_types=1);

namespace App\Auth;

use App\Support\{Cache, Config, Session, Encrypter};
use App\Exceptions\{AuthException, AccountLockedException};
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use RobThree\Auth\TwoFactorAuth;

/**
 * AuthManager
 *
 * Owns every authentication operation:
 *   - Registration + email verification
 *   - Login (with lockout protection)
 *   - 2FA (TOTP setup, enable, verify, disable)
 *   - Password reset
 *   - Logout
 *   - Current user resolution
 *
 * Does NOT handle authorisation (permissions/roles) — that is RbacService.
 * Does NOT handle tenant resolution — that is TenantMiddleware.
 */
final class AuthManager
{
    private const LOCKOUT_ATTEMPTS  = 5;
    private const LOCKOUT_MINUTES   = 15;
    private const RESET_TOKEN_TTL   = 3600;  // 1 hour
    private const VERIFY_TOKEN_TTL  = 86400; // 24 hours

    private ?array $currentUser = null;

    public function __construct(
        private readonly Connection      $db,
        private readonly Session         $session,
        private readonly Cache           $cache,
        private readonly Config          $config,
        private readonly LoggerInterface $logger,
        private readonly Encrypter       $encrypter,
    ) {}

    // ── Registration ──────────────────────────────────────────────────────────

    /**
     * Registers a new organization and its owner user.
     * Returns the created user row.
     */
    public function register(array $data): array
    {
        $this->db->beginTransaction();

        try {
            $orgUuid = Uuid::uuid4()->toString();
            $slug    = $this->uniqueOrgSlug($data['org_name']);

            // Create organization
            $this->db->insert('organizations', [
                'uuid'      => $orgUuid,
                'name'      => $data['org_name'],
                'slug'      => $slug,
                'email'     => $data['email'],
                'timezone'  => $data['timezone'] ?? 'Africa/Kampala',
                'currency'  => 'UGX',
                'status'    => 'active',
                // 14-day trial
                'trial_ends_at' => date('Y-m-d H:i:s', strtotime('+14 days')),
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            $orgId = (int) $this->db->lastInsertId();

            // Seed default notification rules for new org
            $this->seedDefaultNotificationRules($orgId);

            // Create owner user
            $userUuid = Uuid::uuid4()->Tostring();
            $this->db->insert('users', [
                'organization_id' => $orgId,
                'uuid'            => $userUuid,
                'name'            => $data['name'],
                'email'           => $data['email'],
                'password'        => password_hash($data['password'], PASSWORD_ARGON2ID, [
                    'memory_cost' => 65536,
                    'time_cost'   => 4,
                    'threads'     => 1,
                ]),
                'status'          => 'active',
                'created_at'      => date('Y-m-d H:i:s'),
                'updated_at'      => date('Y-m-d H:i:s'),
            ]);
            $userId = (int) $this->db->lastInsertId();

            // Assign Owner role
            $ownerRole = $this->db->fetchAssociative(
                "SELECT id FROM roles WHERE slug = 'owner' AND is_system = 1"
            );
            if ($ownerRole) {
                $this->db->insert('user_roles', [
                    'user_id' => $userId,
                    'role_id' => $ownerRole['id'],
                ]);
            }

            // Queue email verification
            $token = bin2hex(random_bytes(32));
            $this->db->insert('password_resets', [
                'email'      => $data['email'],
                'token'      => $token,
                'expires_at' => date('Y-m-d H:i:s', time() + self::VERIFY_TOKEN_TTL),
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            $this->db->commit();

            $this->logger->info('New organization registered', [
                'org_id'  => $orgId,
                'user_id' => $userId,
            ]);

            return $this->findUserById($userId);

        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    // ── Login ─────────────────────────────────────────────────────────────────

    /**
     * Attempts login. Returns one of three outcomes:
     *   - ['status' => 'ok', 'user' => [...]]           — logged in
     *   - ['status' => '2fa_required', 'user' => [...]] — 2FA challenge needed
     *   - throws AuthException / AccountLockedException on failure
     */
    public function attempt(string $email, string $password, string $ip): array
    {
        // Rate-limit by IP first (cheap check before DB hit)
        $this->checkIpRateLimit($ip);

        // Find user by email across all organizations
        // Note: email is globally unique in this implementation — one email per platform.
        // If multi-org per email is needed later, add org context to login form.
        $user = $this->db->fetchAssociative(
            "SELECT u.*, o.status AS org_status, o.uuid AS org_uuid, o.name AS org_name,
                    o.timezone, o.currency, o.settings AS org_settings
             FROM users u
             JOIN organizations o ON o.id = u.organization_id
             WHERE u.email = ? AND u.deleted_at IS NULL",
            [$email]
        );

        if (! $user) {
            $this->recordFailedAttempt($ip);
            throw new AuthException('Invalid email or password.');
        }

        // Check account lockout
        if ($user['locked_until'] && strtotime($user['locked_until']) > time()) {
            $minutesLeft = (int) ceil((strtotime($user['locked_until']) - time()) / 60);
            throw new AccountLockedException(
                "Account locked. Try again in {$minutesLeft} minute(s)."
            );
        }

        // Verify password
        if (! password_verify($password, $user['password'])) {
            $this->incrementFailedLogins($user);
            $this->recordFailedAttempt($ip);
            throw new AuthException('Invalid email or password.');
        }

        // Check user & org status
        if ($user['status'] === 'suspended') {
            throw new AuthException('Your account has been suspended. Contact your administrator.');
        }
        if ($user['status'] === 'invited') {
            throw new AuthException('Please accept your invitation before logging in.');
        }
        if ($user['org_status'] === 'suspended') {
            throw new AuthException('Your organization account has been suspended.');
        }

        // Reset failed login counter on success
        $this->db->executeStatement(
            'UPDATE users SET failed_logins = 0, locked_until = NULL WHERE id = ?',
            [$user['id']]
        );

        // Rehash if needed (future-proof)
        if (password_needs_rehash($user['password'], PASSWORD_ARGON2ID)) {
            $this->db->executeStatement(
                'UPDATE users SET password = ? WHERE id = ?',
                [password_hash($password, PASSWORD_ARGON2ID), $user['id']]
            );
        }

        // 2FA required?
        if ($user['two_factor_enabled']) {
            $this->session->setPending2FA((int) $user['id'], (int) $user['organization_id']);
            return ['status' => '2fa_required', 'user' => $user];
        }

        // Full login
        $this->completeLogin($user, $ip);
        return ['status' => 'ok', 'user' => $user];
    }

    // ── Two-Factor Authentication ─────────────────────────────────────────────

    public function verify2FA(string $code): array
    {
        $pending = $this->session->getPending2FA();
        if (! $pending) {
            throw new AuthException('No 2FA challenge in progress.');
        }

        $user = $this->findUserById($pending['user_id']);
        if (! $user || ! $user['two_factor_enabled']) {
            throw new AuthException('Invalid 2FA state.');
        }

        $tfa    = new TwoFactorAuth('ExpiryTrack Pro');
        $secret = $this->encrypter->decrypt($user['two_factor_secret']);

        if (! $tfa->verifyCode($secret, $code)) {
            throw new AuthException('Invalid 2FA code. Try again.');
        }

        $this->session->clearPending2FA();
        $this->completeLogin($user, $_SERVER['REMOTE_ADDR'] ?? '');

        return $user;
    }

    public function setup2FA(int $userId): array
    {
        $tfa    = new TwoFactorAuth('ExpiryTrack Pro');
        $secret = $tfa->createSecret();

        $user   = $this->findUserById($userId);
        $qrUrl  = $tfa->getQRCodeImageAsDataUri($user['email'], $secret);

        // Store encrypted secret temporarily (not yet enabled)
        $this->cache->set(
            "2fa_setup_{$userId}",
            $this->encrypter->encrypt($secret),
            600 // 10 min to complete setup
        );

        return ['secret' => $secret, 'qr_uri' => $qrUrl];
    }

    public function enable2FA(int $userId, string $code): void
    {
        $encryptedSecret = $this->cache->get("2fa_setup_{$userId}");
        if (! $encryptedSecret) {
            throw new AuthException('2FA setup session expired. Please start again.');
        }

        $secret = $this->encrypter->decrypt($encryptedSecret);
        $tfa    = new TwoFactorAuth('ExpiryTrack Pro');

        if (! $tfa->verifyCode($secret, $code)) {
            throw new AuthException('Invalid code. Check your authenticator app.');
        }

        $recoveryCodes = $this->generateRecoveryCodes();

        $this->db->executeStatement(
            'UPDATE users SET two_factor_secret = ?, two_factor_enabled = 1, recovery_codes = ?, updated_at = NOW() WHERE id = ?',
            [
                $this->encrypter->encrypt($secret),
                json_encode(array_map('password_hash', $recoveryCodes, array_fill(0, 8, PASSWORD_BCRYPT))),
                $userId,
            ]
        );

        $this->cache->delete("2fa_setup_{$userId}");

        $this->logger->info('2FA enabled', ['user_id' => $userId]);

        // Return plain codes so they can be shown once
        // Store them in flash so the view can display them
    }

    public function disable2FA(int $userId, string $password): void
    {
        $user = $this->findUserById($userId);
        if (! password_verify($password, $user['password'])) {
            throw new AuthException('Incorrect password.');
        }

        $this->db->executeStatement(
            'UPDATE users SET two_factor_secret = NULL, two_factor_enabled = 0, recovery_codes = NULL, updated_at = NOW() WHERE id = ?',
            [$userId]
        );
    }

    // ── Email verification ────────────────────────────────────────────────────

    public function verifyEmail(string $token): bool
    {
        $row = $this->db->fetchAssociative(
            "SELECT * FROM password_resets WHERE token = ? AND expires_at > NOW() AND used_at IS NULL",
            [$token]
        );

        if (! $row) {
            return false;
        }

        $this->db->executeStatement(
            "UPDATE users SET email_verified_at = NOW(), updated_at = NOW() WHERE email = ? AND email_verified_at IS NULL",
            [$row['email']]
        );

        $this->db->executeStatement(
            "UPDATE password_resets SET used_at = NOW() WHERE token = ?",
            [$token]
        );

        return true;
    }

    // ── Password reset ────────────────────────────────────────────────────────

    public function sendPasswordReset(string $email): void
    {
        $user = $this->db->fetchAssociative(
            "SELECT id, email, name FROM users WHERE email = ? AND deleted_at IS NULL",
            [$email]
        );

        // Always return without error even if email not found — prevents enumeration
        if (! $user) {
            return;
        }

        // Invalidate any existing tokens
        $this->db->executeStatement(
            "DELETE FROM password_resets WHERE email = ?",
            [$email]
        );

        $token = bin2hex(random_bytes(32));
        $this->db->insert('password_resets', [
            'email'      => $email,
            'token'      => $token,
            'expires_at' => date('Y-m-d H:i:s', time() + self::RESET_TOKEN_TTL),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        // Queue the reset email via the jobs table
        // (Mailer service handles the actual send)
        $this->db->insert('jobs', [
            'queue'        => 'default',
            'payload'      => json_encode([
                'handler' => \App\Jobs\SendPasswordResetEmailJob::class,
                'data'    => ['email' => $email, 'token' => $token, 'name' => $user['name']],
            ]),
            'status'       => 'pending',
            'attempts'     => 0,
            'max_attempts' => 3,
            'available_at' => date('Y-m-d H:i:s'),
            'created_at'   => date('Y-m-d H:i:s'),
        ]);
    }

    public function resetPassword(string $token, string $newPassword): bool
    {
        $row = $this->db->fetchAssociative(
            "SELECT * FROM password_resets WHERE token = ? AND expires_at > NOW() AND used_at IS NULL",
            [$token]
        );

        if (! $row) {
            return false;
        }

        $hash = password_hash($newPassword, PASSWORD_ARGON2ID, [
            'memory_cost' => 65536,
            'time_cost'   => 4,
            'threads'     => 1,
        ]);

        $this->db->executeStatement(
            "UPDATE users SET password = ?, failed_logins = 0, locked_until = NULL, updated_at = NOW() WHERE email = ?",
            [$hash, $row['email']]
        );

        $this->db->executeStatement(
            "UPDATE password_resets SET used_at = NOW() WHERE token = ?",
            [$token]
        );

        return true;
    }

    // ── Logout ────────────────────────────────────────────────────────────────

    public function logout(): void
    {
        $this->currentUser = null;
        $this->session->destroy();
    }

    // ── Current user ─────────────────────────────────────────────────────────

    public function user(): ?array
    {
        if ($this->currentUser !== null) {
            return $this->currentUser;
        }

        $userId = $this->session->getUserId();
        if (! $userId) {
            return null;
        }

        $user = $this->findUserById($userId);
        if ($user && $user['status'] === 'active') {
            $this->currentUser = $user;
        }

        return $this->currentUser;
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function id(): ?int
    {
        return $this->user() ? (int) $this->user()['id'] : null;
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function completeLogin(array $user, string $ip): void
    {
        $this->session->regenerate(); // Prevent session fixation
        $this->session->setUser((int) $user['id'], (int) $user['organization_id']);

        $this->db->executeStatement(
            'UPDATE users SET last_login_at = NOW(), last_login_ip = ?, failed_logins = 0 WHERE id = ?',
            [substr($ip, 0, 45), $user['id']]
        );

        $this->currentUser = $user;

        $this->logger->info('User logged in', [
            'user_id' => $user['id'],
            'email'   => $user['email'],
            'ip'      => $ip,
        ]);
    }

    private function findUserById(int $id): ?array
    {
        $user = $this->db->fetchAssociative(
            "SELECT u.*, o.uuid AS org_uuid, o.name AS org_name,
                    o.timezone, o.currency, o.status AS org_status,
                    o.settings AS org_settings, o.trial_ends_at
             FROM users u
             JOIN organizations o ON o.id = u.organization_id
             WHERE u.id = ? AND u.deleted_at IS NULL",
            [$id]
        );

        return $user ?: null;
    }

    private function incrementFailedLogins(array $user): void
    {
        $attempts = (int) $user['failed_logins'] + 1;

        if ($attempts >= self::LOCKOUT_ATTEMPTS) {
            $lockedUntil = date('Y-m-d H:i:s', time() + (self::LOCKOUT_MINUTES * 60));
            $this->db->executeStatement(
                'UPDATE users SET failed_logins = ?, locked_until = ?, updated_at = NOW() WHERE id = ?',
                [$attempts, $lockedUntil, $user['id']]
            );

            $this->logger->warning('Account locked after failed attempts', [
                'user_id'  => $user['id'],
                'email'    => $user['email'],
                'attempts' => $attempts,
            ]);
        } else {
            $this->db->executeStatement(
                'UPDATE users SET failed_logins = ?, updated_at = NOW() WHERE id = ?',
                [$attempts, $user['id']]
            );
        }
    }

    private function checkIpRateLimit(string $ip): void
    {
        $key     = 'login_rate_' . md5($ip);
        $limit   = $this->config->get('security.rate_limit_login', 5);
        $count   = (int) $this->cache->get($key, 0);

        if ($count >= $limit) {
            throw new AccountLockedException(
                "Too many login attempts from your IP. Try again in a minute."
            );
        }
    }

    private function recordFailedAttempt(string $ip): void
    {
        $key = 'login_rate_' . md5($ip);
        $this->cache->increment($key, 60); // 1 minute window
    }

    private function uniqueOrgSlug(string $name): string
    {
        $base = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name));
        $base = trim($base, '-');
        $slug = $base;
        $i    = 1;

        while ($this->db->fetchOne('SELECT id FROM organizations WHERE slug = ?', [$slug])) {
            $slug = $base . '-' . $i++;
        }

        return $slug;
    }

    private function seedDefaultNotificationRules(int $orgId): void
    {
        $rules = [
            ['90 Days Alert', 90],
            ['30 Days Alert', 30],
            ['7 Days Alert',   7],
            ['Expired Today',  0],
        ];

        foreach ($rules as [$name, $days]) {
            $this->db->insert('notification_rules', [
                'organization_id' => $orgId,
                'name'            => $name,
                'days_before'     => $days,
                'channels'        => json_encode(['email', 'in_app']),
                'recipients'      => json_encode(['role:owner', 'role:inventory_manager']),
                'is_active'       => true,
                'created_at'      => date('Y-m-d H:i:s'),
                'updated_at'      => date('Y-m-d H:i:s'),
            ]);
        }
    }

    private function generateRecoveryCodes(): array
    {
        $codes = [];
        for ($i = 0; $i < 8; $i++) {
            $codes[] = strtoupper(bin2hex(random_bytes(5)));
        }
        return $codes;
    }
}
