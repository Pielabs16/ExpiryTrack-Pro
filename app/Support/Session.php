<?php

declare(strict_types=1);

namespace App\Support;

use Doctrine\DBAL\Connection;

/**
 * Database-backed session manager.
 *
 * Stores sessions in the `sessions` table — safe for shared hosting
 * where Redis/memcache are unavailable.
 *
 * Session data is serialized. The session ID is a 64-char random hex string
 * stored in a secure, HttpOnly, SameSite cookie.
 *
 * Flash data lives under a special '_flash' key and is deleted on the
 * next read — standard flash-message pattern.
 */
final class Session
{
    private string  $sessionId;
    private array   $data   = [];
    private bool    $loaded = false;
    private bool    $started = false;

    private string $cookieName;
    private int    $lifetime;
    private bool   $secure;
    private string $sameSite;

    public function __construct(
        private readonly Connection $db,
        private readonly Config     $config,
    ) {
        $this->cookieName = $config->get('session.cookie_name', 'etp_session');
        $this->lifetime   = $config->get('session.lifetime', 480) * 60; // to seconds
        $this->secure     = (bool) $config->get('session.secure_cookie', true);
        $this->sameSite   = $config->get('session.same_site', 'Lax');
    }

    public function start(): void
    {
        if ($this->started) {
            return;
        }

        $this->sessionId = $this->resolveSessionId();
        $this->load();
        $this->sendCookie();
        $this->started = true;
    }

    // ── Read ─────────────────────────────────────────────────────────────────

    public function get(string $key, mixed $default = null): mixed
    {
        $this->ensureStarted();
        return $this->data[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        $this->ensureStarted();
        return isset($this->data[$key]);
    }

    public function all(): array
    {
        $this->ensureStarted();
        return $this->data;
    }

    // ── Write ─────────────────────────────────────────────────────────────────

    public function set(string $key, mixed $value): void
    {
        $this->ensureStarted();
        $this->data[$key] = $value;
        $this->save();
    }

    public function forget(string $key): void
    {
        $this->ensureStarted();
        unset($this->data[$key]);
        $this->save();
    }

    public function flush(): void
    {
        $this->ensureStarted();
        $this->data = [];
        $this->save();
    }

    // ── Flash messages ────────────────────────────────────────────────────────

    public function flash(string $key, mixed $value): void
    {
        $this->ensureStarted();
        $flash        = $this->data['_flash'] ?? [];
        $flash[$key]  = $value;
        $this->data['_flash'] = $flash;
        $this->save();
    }

    /**
     * Read and immediately clear flash data.
     * Call once per request in middleware, store in request attributes.
     */
    public function pullFlash(): array
    {
        $this->ensureStarted();
        $flash = $this->data['_flash'] ?? [];
        unset($this->data['_flash']);
        if (! empty($flash)) {
            $this->save();
        }
        return $flash;
    }

    // ── Auth helpers ──────────────────────────────────────────────────────────

    public function setUser(int $userId, int $organizationId): void
    {
        $this->ensureStarted();
        $this->data['_user_id']          = $userId;
        $this->data['_organization_id']  = $organizationId;
        $this->data['_logged_in_at']     = time();
        $this->save();
    }

    public function getUserId(): ?int
    {
        $this->ensureStarted();
        return isset($this->data['_user_id']) ? (int) $this->data['_user_id'] : null;
    }

    public function getOrganizationId(): ?int
    {
        $this->ensureStarted();
        return isset($this->data['_organization_id']) ? (int) $this->data['_organization_id'] : null;
    }

    public function isLoggedIn(): bool
    {
        return $this->getUserId() !== null;
    }

    // 2FA: pending state between login step 1 and step 2
    public function setPending2FA(int $userId, int $organizationId): void
    {
        $this->ensureStarted();
        $this->data['_2fa_pending_user_id'] = $userId;
        $this->data['_2fa_pending_org_id']  = $organizationId;
        $this->save();
    }

    public function getPending2FA(): ?array
    {
        $this->ensureStarted();
        if (isset($this->data['_2fa_pending_user_id'])) {
            return [
                'user_id'         => (int) $this->data['_2fa_pending_user_id'],
                'organization_id' => (int) $this->data['_2fa_pending_org_id'],
            ];
        }
        return null;
    }

    public function clearPending2FA(): void
    {
        $this->ensureStarted();
        unset($this->data['_2fa_pending_user_id'], $this->data['_2fa_pending_org_id']);
        $this->save();
    }

    // ── CSRF ──────────────────────────────────────────────────────────────────

    public function getCsrfToken(): string
    {
        $this->ensureStarted();
        if (! isset($this->data['_csrf_token'])) {
            $this->data['_csrf_token'] = bin2hex(random_bytes(32));
            $this->save();
        }
        return $this->data['_csrf_token'];
    }

    public function regenerateCsrf(): string
    {
        $this->ensureStarted();
        $this->data['_csrf_token'] = bin2hex(random_bytes(32));
        $this->save();
        return $this->data['_csrf_token'];
    }

    // ── Regenerate session ID (after login to prevent fixation) ──────────────

    public function regenerate(): void
    {
        $this->ensureStarted();
        // Delete old session row
        $this->db->executeStatement(
            'DELETE FROM sessions WHERE session_id = ?',
            [$this->sessionId]
        );
        // New ID
        $this->sessionId = bin2hex(random_bytes(32));
        $this->sendCookie();
        $this->save();
    }

    // ── Destroy (logout) ─────────────────────────────────────────────────────

    public function destroy(): void
    {
        $this->ensureStarted();
        $this->db->executeStatement(
            'DELETE FROM sessions WHERE session_id = ?',
            [$this->sessionId]
        );
        $this->data = [];
        // Expire the cookie
        setcookie($this->cookieName, '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'secure'   => $this->secure,
            'httponly' => true,
            'samesite' => $this->sameSite,
        ]);
    }

    // ── Persistence ───────────────────────────────────────────────────────────

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }

        $row = $this->db->fetchAssociative(
            'SELECT payload FROM sessions WHERE session_id = ? AND last_activity > ?',
            [$this->sessionId, date('Y-m-d H:i:s', time() - $this->lifetime)]
        );

        if ($row) {
            $decoded     = json_decode($row['payload'], true);
            $this->data  = is_array($decoded) ? $decoded : [];
        }

        $this->loaded = true;
    }

    private function save(): void
    {
        $userId = $this->data['_user_id'] ?? null;

        $this->db->executeStatement(
            'INSERT INTO sessions (session_id, user_id, ip_address, user_agent, payload, last_activity, created_at)
             VALUES (?, ?, ?, ?, ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
               payload = VALUES(payload),
               user_id = VALUES(user_id),
               last_activity = NOW()',
            [
                $this->sessionId,
                $userId,
                $_SERVER['REMOTE_ADDR']     ?? null,
                substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 300),
                json_encode($this->data, JSON_THROW_ON_ERROR),
            ]
        );
    }

    private function resolveSessionId(): string
    {
        if (! empty($_COOKIE[$this->cookieName])) {
            $id = $_COOKIE[$this->cookieName];
            // Validate format (64 hex chars)
            if (ctype_xdigit($id) && strlen($id) === 64) {
                return $id;
            }
        }
        return bin2hex(random_bytes(32));
    }

    private function sendCookie(): void
    {
        setcookie($this->cookieName, $this->sessionId, [
            'expires'  => time() + $this->lifetime,
            'path'     => '/',
            'secure'   => $this->secure,
            'httponly' => true,
            'samesite' => $this->sameSite,
        ]);
    }

    private function ensureStarted(): void
    {
        if (! $this->started) {
            $this->start();
        }
    }

    public function getId(): string
    {
        $this->ensureStarted();
        return $this->sessionId;
    }
}
