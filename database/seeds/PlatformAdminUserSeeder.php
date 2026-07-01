<?php

declare(strict_types=1);

use Phinx\Seed\AbstractSeed;

final class PlatformAdminUserSeeder extends AbstractSeed
{
    public function run(): void
    {
        $this->disableForeignKeyChecks();

        try {
            $email = getenv('SUPER_ADMIN_EMAIL') ?: 'admin@localhost';
            $password = getenv('SUPER_ADMIN_PASSWORD') ?: 'ChangeMe123!';
            $name = getenv('SUPER_ADMIN_NAME') ?: 'Platform Admin';

            // Ensure platform org exists
            $org = $this->fetchRow("SELECT id FROM organizations WHERE slug = 'platform' LIMIT 1");
            if (! $org) {
                $this->execute("INSERT INTO organizations (uuid, name, slug, timezone, currency, status, created_at, updated_at) VALUES (UUID(), 'Platform', 'platform', 'Africa/Kampala', 'UGX', 'active', NOW(), NOW())");
                $org = $this->fetchRow("SELECT id FROM organizations WHERE slug = 'platform' LIMIT 1");
            }
            $orgId = (int) $org['id'];

            // Ensure platform_admin role exists
            $role = $this->fetchRow("SELECT id FROM roles WHERE slug = 'platform_admin' LIMIT 1");
            if (! $role) {
                $this->execute("INSERT INTO roles (organization_id, name, slug, is_system, created_at) VALUES (NULL, 'Platform Admin', 'platform_admin', 1, NOW())");
                $role = $this->fetchRow("SELECT id FROM roles WHERE slug = 'platform_admin' LIMIT 1");
            }
            $roleId = (int) $role['id'];

            // If user already exists, skip (Phinx fetchRow accepts only SQL string)
            $existing = $this->fetchRow("SELECT id FROM users WHERE email = '" . addslashes($email) . "' LIMIT 1");
            if ($existing) {
                echo "Platform admin user already exists: {$email}\n";
                return;
            }

            $hash = password_hash($password, PASSWORD_ARGON2ID, [
                'memory_cost' => 65536,
                'time_cost'   => 4,
                'threads'     => 1,
            ]);

            $this->execute("INSERT INTO users (organization_id, uuid, name, email, password, status, created_at, updated_at) VALUES (?, UUID(), ?, ?, ?, 'active', NOW(), NOW())", [$orgId, $name, $email, $hash]);

            $user = $this->fetchRow("SELECT id FROM users WHERE email = '" . addslashes($email) . "' LIMIT 1");
            if ($user) {
                $this->execute("INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)", [(int)$user['id'], $roleId]);
                echo "Created platform admin user: {$email}\n";
                echo "Password: {$password}\n";
            }
        } finally {
            $this->enableForeignKeyChecks();
        }
    }

    private function disableForeignKeyChecks(): void
    {
        $this->getAdapter()->execute('SET FOREIGN_KEY_CHECKS = 0;');
    }

    private function enableForeignKeyChecks(): void
    {
        $this->getAdapter()->execute('SET FOREIGN_KEY_CHECKS = 1;');
    }
}
