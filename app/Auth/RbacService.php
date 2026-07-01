<?php

declare(strict_types=1);

namespace App\Auth;

use App\Support\Cache;
use Doctrine\DBAL\Connection;

/**
 * RbacService — Role-Based Access Control
 *
 * Resolves permissions for a user within their organization.
 * Permissions are cached per user per request to avoid N+1 queries.
 *
 * Permission slugs used throughout the app:
 *   products.view, products.create, products.edit, products.delete
 *   batches.view, batches.create, batches.edit, batches.delete
 *   users.view, users.manage
 *   reports.view
 *   billing.view, billing.manage
 *   notifications.manage
 *   settings.manage
 *   audit.view
 */
final class RbacService
{
    private array $cache = []; // request-level cache: user_id => permissions[]

    public function __construct(
        private readonly Connection $db,
        private readonly Cache      $appCache,
    ) {}

    /**
     * Check if a user has a specific permission.
     * Used in controllers and Twig templates.
     */
    public function can(int $userId, string $permission): bool
    {
        return in_array($permission, $this->getPermissions($userId), true);
    }

    public function canAny(int $userId, array $permissions): bool
    {
        $userPerms = $this->getPermissions($userId);
        foreach ($permissions as $p) {
            if (in_array($p, $userPerms, true)) return true;
        }
        return false;
    }

    public function hasRole(int $userId, string $roleSlug): bool
    {
        return in_array($roleSlug, $this->getRoles($userId), true);
    }

    /**
     * Returns all permission slugs for a user (via their roles).
     * Cached in: request-level array → app cache (5 min) → DB.
     */
    public function getPermissions(int $userId): array
    {
        if (isset($this->cache[$userId])) {
            return $this->cache[$userId];
        }

        $cacheKey = "user_permissions_{$userId}";
        $cached   = $this->appCache->get($cacheKey);

        if ($cached !== null) {
            $this->cache[$userId] = $cached;
            return $cached;
        }

        $rows = $this->db->fetchAllAssociative(
            "SELECT DISTINCT p.slug
             FROM permissions p
             JOIN role_permissions rp ON rp.permission_id = p.id
             JOIN user_roles ur ON ur.role_id = rp.role_id
             WHERE ur.user_id = ?",
            [$userId]
        );

        $permissions = array_column($rows, 'slug');

        $this->appCache->set($cacheKey, $permissions, 300);
        $this->cache[$userId] = $permissions;

        return $permissions;
    }

    public function getRoles(int $userId): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT r.slug FROM roles r JOIN user_roles ur ON ur.role_id = r.id WHERE ur.user_id = ?",
            [$userId]
        );
        return array_column($rows, 'slug');
    }

    /**
     * Assign a role to a user. Caller must verify they have permission to do this.
     */
    public function assignRole(int $userId, int $roleId, int $organizationId): void
    {
        // Verify role belongs to this organization or is a system role
        $role = $this->db->fetchAssociative(
            "SELECT id FROM roles WHERE id = ? AND (organization_id = ? OR is_system = 1)",
            [$roleId, $organizationId]
        );

        if (! $role) {
            throw new \InvalidArgumentException("Role does not exist in this organization.");
        }

        // Remove existing roles, assign new one (single-role model for v1)
        $this->db->executeStatement('DELETE FROM user_roles WHERE user_id = ?', [$userId]);
        $this->db->insert('user_roles', ['user_id' => $userId, 'role_id' => $roleId]);

        $this->invalidateCache($userId);
    }

    public function invalidateCache(int $userId): void
    {
        unset($this->cache[$userId]);
        $this->appCache->delete("user_permissions_{$userId}");
    }
}
