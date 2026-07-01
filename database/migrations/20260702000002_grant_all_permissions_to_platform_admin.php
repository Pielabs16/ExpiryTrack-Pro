<?php

use Phinx\Migration\AbstractMigration;

final class GrantAllPermissionsToPlatformAdmin extends AbstractMigration
{
    public function change(): void
    {
        // Assign all existing permissions to the platform_admin role
        $this->execute(<<<'SQL'
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
CROSS JOIN permissions p
LEFT JOIN role_permissions rp ON rp.role_id = r.id AND rp.permission_id = p.id
WHERE r.slug = 'platform_admin' AND rp.role_id IS NULL;
SQL
        );
    }
}
