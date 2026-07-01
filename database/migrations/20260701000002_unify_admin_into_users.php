<?php

use Phinx\Migration\AbstractMigration;

final class UnifyAdminIntoUsers extends AbstractMigration
{
    public function change(): void
    {
        // Create a platform organization if not exists
        $this->execute(<<<'SQL'
INSERT INTO organizations (uuid, name, slug, email, timezone, currency, status, created_at, updated_at)
SELECT UUID(), 'Platform', 'platform', NULL, 'Africa/Kampala', 'UGX', 'active', NOW(), NOW()
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM organizations WHERE slug = 'platform');
SQL
        );

        // Create a system role `platform_admin` if not exists
        $this->execute(<<<'SQL'
INSERT INTO roles (organization_id, name, slug, is_system, created_at)
SELECT NULL, 'Platform Admin', 'platform_admin', 1, NOW()
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM roles WHERE slug = 'platform_admin');
SQL
        );

        // Create a few admin permissions and map them to the role
        $this->execute(<<<'SQL'
INSERT IGNORE INTO permissions (name, slug, `group`)
VALUES
  ('Platform Access', 'admin.access', 'platform'),
  ('Manage Plans', 'admin.manage_plans', 'platform'),
  ('View Audit', 'admin.view_audit', 'platform');
SQL
        );

        // Link permissions to platform_admin role (insert missing mappings)
        $this->execute(<<<'SQL'
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.slug IN ('admin.access','admin.manage_plans','admin.view_audit')
LEFT JOIN role_permissions rp ON rp.role_id = r.id AND rp.permission_id = p.id
WHERE r.slug = 'platform_admin' AND rp.role_id IS NULL;
SQL
        );

        // Data-migrate admin_users into users (platform organization)
        // Insert users for admin_users entries where email not already taken
        $this->execute(<<<'SQL'
INSERT INTO users (organization_id, uuid, name, email, password, status, created_at, updated_at, last_login_at)
SELECT o.id, a.uuid, a.name, a.email, a.password, 'active', NOW(), NOW(), a.last_login_at
FROM admin_users a
CROSS JOIN (SELECT id FROM organizations WHERE slug = 'platform' LIMIT 1) o
LEFT JOIN users u ON u.email = a.email
WHERE u.id IS NULL;
SQL
        );

        // Assign platform_admin role to migrated users
        $this->execute(<<<'SQL'
INSERT INTO user_roles (user_id, role_id)
SELECT u.id, r.id
FROM users u
JOIN roles r ON r.slug = 'platform_admin'
JOIN organizations o ON o.slug = 'platform' AND u.organization_id = o.id
LEFT JOIN user_roles ur ON ur.user_id = u.id AND ur.role_id = r.id
WHERE ur.user_id IS NULL;
SQL
        );
    }
}
