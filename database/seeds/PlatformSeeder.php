<?php

declare(strict_types=1);

use Phinx\Seed\AbstractSeed;

/**
 * Seeds the platform with:
 * - Subscription plans (Starter, Professional, Business, Enterprise)
 * - System roles (owner, branch_manager, inventory_manager, staff, auditor)
 * - Permissions (all slugs used throughout the app)
 * - Default role-permission mappings
 *
 * Run once after initial migration: vendor/bin/phinx seed:run
 */
final class PlatformSeeder extends AbstractSeed
{
    public function run(): void
    {
        $this->disableForeignKeyChecks();

        try {
            $this->seedPlans();
            $this->seedPermissions();
            $this->seedRoles();
            $this->seedRolePermissions();
            $this->seedSuperAdmin();
        } finally {
            $this->enableForeignKeyChecks();
        }

        echo "Platform seeded: plans, roles, permissions\n";
    }

    private function seedSuperAdmin(): void
    {
        // Insert a platform super-admin into `admin_users`.
        // Use environment variables when available to avoid hardcoding credentials.
        $email = getenv('SUPER_ADMIN_EMAIL') ?: 'admin@localhost';
        $password = getenv('SUPER_ADMIN_PASSWORD') ?: 'ChangeMe123!';

        $this->table('admin_users')->truncate();

        $uuid = (string) Ramsey\Uuid\Uuid::uuid4();
        $hash = password_hash($password, PASSWORD_ARGON2ID, [
            'memory_cost' => 65536,
            'time_cost'   => 4,
            'threads'     => 1,
        ]);

        $this->table('admin_users')->insert([
            [
                'uuid' => $uuid,
                'name' => 'Super Admin',
                'email' => $email,
                'password' => $hash,
                'is_active' => 1,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ],
        ])->save();

        echo "Seeded super admin: {$email}\n";
        echo "Password: {$password}\n";
    }

    private function disableForeignKeyChecks(): void
    {
        $this->getAdapter()->execute('SET FOREIGN_KEY_CHECKS = 0;');
    }

    private function enableForeignKeyChecks(): void
    {
        $this->getAdapter()->execute('SET FOREIGN_KEY_CHECKS = 1;');
    }

    private function seedPlans(): void
    {
        $this->table('plans')->truncate();

        $this->table('plans')->insert([
            [
                'name'          => 'Starter',
                'slug'          => 'starter',
                'description'   => 'For small businesses getting started',
                'price_monthly' => 49000,
                'price_annual'  => 470000,
                'currency'      => 'UGX',
                'max_users'     => 3,
                'max_products'  => 100,
                'max_batches'   => 500,
                'max_branches'  => 1,
                'notification_limit_per_month' => 200,
                'features'      => json_encode(['email_notifications', 'basic_reports', 'csv_export']),
                'is_active'     => 1,
                'sort_order'    => 1,
            ],
            [
                'name'          => 'Professional',
                'slug'          => 'professional',
                'description'   => 'For growing businesses',
                'price_monthly' => 99000,
                'price_annual'  => 950000,
                'currency'      => 'UGX',
                'max_users'     => 10,
                'max_products'  => 1000,
                'max_batches'   => 5000,
                'max_branches'  => 3,
                'notification_limit_per_month' => 1000,
                'features'      => json_encode(['email_notifications', 'whatsapp_notifications', 'advanced_reports', 'excel_export', 'api_access']),
                'is_active'     => 1,
                'sort_order'    => 2,
            ],
            [
                'name'          => 'Business',
                'slug'          => 'business',
                'description'   => 'For multi-branch operations',
                'price_monthly' => 199000,
                'price_annual'  => 1900000,
                'currency'      => 'UGX',
                'max_users'     => 30,
                'max_products'  => null,    // unlimited
                'max_batches'   => null,
                'max_branches'  => 10,
                'notification_limit_per_month' => 5000,
                'features'      => json_encode(['all_professional', 'custom_notification_rules', 'audit_logs', 'priority_support']),
                'is_active'     => 1,
                'sort_order'    => 3,
            ],
            [
                'name'          => 'Enterprise',
                'slug'          => 'enterprise',
                'description'   => 'Unlimited everything',
                'price_monthly' => 499000,
                'price_annual'  => 4790000,
                'currency'      => 'UGX',
                'max_users'     => null,
                'max_products'  => null,
                'max_batches'   => null,
                'max_branches'  => null,
                'notification_limit_per_month' => null,
                'features'      => json_encode(['all_business', 'dedicated_support', 'custom_integrations', 'sla']),
                'is_active'     => 1,
                'sort_order'    => 4,
            ],
        ])->save();
    }

    private function seedPermissions(): void
    {
        $this->table('permissions')->truncate();

        $permissions = [
            // Products
            ['name' => 'View Products',   'slug' => 'products.view',   'group' => 'inventory'],
            ['name' => 'Create Products', 'slug' => 'products.create', 'group' => 'inventory'],
            ['name' => 'Edit Products',   'slug' => 'products.edit',   'group' => 'inventory'],
            ['name' => 'Delete Products', 'slug' => 'products.delete', 'group' => 'inventory'],
            // Batches
            ['name' => 'View Batches',    'slug' => 'batches.view',    'group' => 'inventory'],
            ['name' => 'Create Batches',  'slug' => 'batches.create',  'group' => 'inventory'],
            ['name' => 'Edit Batches',    'slug' => 'batches.edit',    'group' => 'inventory'],
            ['name' => 'Delete Batches',  'slug' => 'batches.delete',  'group' => 'inventory'],
            // Users
            ['name' => 'View Users',      'slug' => 'users.view',      'group' => 'users'],
            ['name' => 'Manage Users',    'slug' => 'users.manage',    'group' => 'users'],
            // Reports
            ['name' => 'View Reports',    'slug' => 'reports.view',    'group' => 'reports'],
            // Billing
            ['name' => 'View Billing',    'slug' => 'billing.view',    'group' => 'billing'],
            ['name' => 'Manage Billing',  'slug' => 'billing.manage',  'group' => 'billing'],
            // Notifications
            ['name' => 'Manage Notifications', 'slug' => 'notifications.manage', 'group' => 'notifications'],
            // Settings
            ['name' => 'Manage Settings', 'slug' => 'settings.manage', 'group' => 'settings'],
            // Audit
            ['name' => 'View Audit Logs', 'slug' => 'audit.view',      'group' => 'audit'],
        ];

        $this->table('permissions')->insert($permissions)->save();
    }

    private function seedRoles(): void
    {
        $this->table('roles')->truncate();

        $this->table('roles')->insert([
            ['organization_id' => null, 'name' => 'Owner',             'slug' => 'owner',             'is_system' => 1],
            ['organization_id' => null, 'name' => 'Branch Manager',    'slug' => 'branch_manager',    'is_system' => 1],
            ['organization_id' => null, 'name' => 'Inventory Manager', 'slug' => 'inventory_manager', 'is_system' => 1],
            ['organization_id' => null, 'name' => 'Staff',             'slug' => 'staff',             'is_system' => 1],
            ['organization_id' => null, 'name' => 'Auditor',           'slug' => 'auditor',           'is_system' => 1],
        ])->save();
    }

    private function seedRolePermissions(): void
    {
        $this->table('role_permissions')->truncate();

        $perm = fn(string $slug): int => (int) $this->fetchRow(
            "SELECT id FROM permissions WHERE slug = '{$slug}'"
        )['id'];

        $role = fn(string $slug): int => (int) $this->fetchRow(
            "SELECT id FROM roles WHERE slug = '{$slug}' AND is_system = 1"
        )['id'];

        // All permissions
        $all = [
            'products.view', 'products.create', 'products.edit', 'products.delete',
            'batches.view', 'batches.create', 'batches.edit', 'batches.delete',
            'users.view', 'users.manage',
            'reports.view', 'billing.view', 'billing.manage',
            'notifications.manage', 'settings.manage', 'audit.view',
        ];

        $rolePermissions = [
            'owner'             => $all,
            'branch_manager'    => ['products.view', 'products.create', 'products.edit', 'batches.view', 'batches.create', 'batches.edit', 'batches.delete', 'reports.view', 'users.view', 'notifications.manage'],
            'inventory_manager' => ['products.view', 'products.create', 'products.edit', 'batches.view', 'batches.create', 'batches.edit', 'reports.view', 'notifications.manage'],
            'staff'             => ['products.view', 'batches.view', 'batches.create', 'batches.edit'],
            'auditor'           => ['products.view', 'batches.view', 'reports.view', 'audit.view'],
        ];

        $rows = [];
        foreach ($rolePermissions as $roleSlug => $perms) {
            $roleId = $role($roleSlug);
            foreach ($perms as $permSlug) {
                $rows[] = ['role_id' => $roleId, 'permission_id' => $perm($permSlug)];
            }
        }

        $this->table('role_permissions')->insert($rows)->save();
    }
}
