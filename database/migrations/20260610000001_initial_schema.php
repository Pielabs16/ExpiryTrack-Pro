<?php

use Phinx\Migration\AbstractMigration;

/**
 * Initial schema migration for ExpiryTrack Pro.
 *
 * Creates all core tables in dependency order.
 * All tables use utf8mb4 + InnoDB.
 * Indexes are designed with tenant-scoped queries as the primary access pattern.
 */
final class InitialSchema extends AbstractMigration
{
    public function change(): void
    {
        $this->createPlatformTables();
        $this->createTenancyTables();
        $this->createInventoryTables();
        $this->createNotificationTables();
        $this->createBillingTables();
        $this->createQueueAndSupportTables();
        $this->createAuditTables();
    }

    // ─────────────────────────────────────────────────────────────────────────
    private function createPlatformTables(): void
    {
        // Plans (platform-level, managed by Super Admin)
        $this->table('plans', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('name',            'string', ['limit' => 80])
            ->addColumn('slug',            'string', ['limit' => 40])
            ->addColumn('description',     'text',   ['null' => true])
            ->addColumn('price_monthly',   'decimal',['precision' => 10, 'scale' => 2])
            ->addColumn('price_annual',    'decimal',['precision' => 10, 'scale' => 2])
            ->addColumn('currency',        'char',   ['limit' => 3, 'default' => 'UGX'])
            ->addColumn('max_users',       'integer',['null' => true, 'comment' => 'null = unlimited'])
            ->addColumn('max_products',    'integer',['null' => true])
            ->addColumn('max_batches',     'integer',['null' => true])
            ->addColumn('max_branches',    'integer',['null' => true])
            ->addColumn('notification_limit_per_month', 'integer', ['null' => true])
            ->addColumn('features',        'json',   ['null' => true])
            ->addColumn('is_active',       'boolean',['default' => true])
            ->addColumn('sort_order',      'integer',['default' => 0])
            ->addColumn('created_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['slug'], ['unique' => true])
            ->create();

        // Platform admin users (separate from tenant users)
        $this->table('admin_users', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('uuid',            'char',    ['limit' => 36])
            ->addColumn('name',            'string',  ['limit' => 120])
            ->addColumn('email',           'string',  ['limit' => 190])
            ->addColumn('password',        'string',  ['limit' => 255])
            ->addColumn('is_active',       'boolean', ['default' => true])
            ->addColumn('last_login_at',   'timestamp', ['null' => true])
            ->addColumn('created_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['uuid'],  ['unique' => true])
            ->addIndex(['email'], ['unique' => true])
            ->create();
    }

    // ─────────────────────────────────────────────────────────────────────────
    private function createTenancyTables(): void
    {
        $this->table('organizations', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('uuid',            'char',   ['limit' => 36])
            ->addColumn('name',            'string', ['limit' => 160])
            ->addColumn('slug',            'string', ['limit' => 80])
            ->addColumn('email',           'string', ['limit' => 190, 'null' => true])
            ->addColumn('phone',           'string', ['limit' => 20,  'null' => true])
            ->addColumn('address',         'text',   ['null' => true])
            ->addColumn('logo_path',       'string', ['limit' => 255, 'null' => true])
            ->addColumn('timezone',        'string', ['limit' => 64, 'default' => 'Africa/Kampala'])
            ->addColumn('currency',        'char',   ['limit' => 3,  'default' => 'UGX'])
            ->addColumn('status',          'enum',   ['values' => ['active', 'suspended', 'cancelled'], 'default' => 'active'])
            ->addColumn('trial_ends_at',   'timestamp', ['null' => true])
            ->addColumn('settings',        'json',   ['null' => true, 'comment' => 'org-level config overrides'])
            ->addColumn('created_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addColumn('deleted_at',      'timestamp', ['null' => true])
            ->addIndex(['uuid'],  ['unique' => true])
            ->addIndex(['slug'],  ['unique' => true])
            ->addIndex(['status'])
            ->create();

        $this->table('branches', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('organization_id', 'integer', ['signed' => false])
            ->addColumn('uuid',            'char',    ['limit' => 36])
            ->addColumn('name',            'string',  ['limit' => 120])
            ->addColumn('address',         'text',    ['null' => true])
            ->addColumn('is_active',       'boolean', ['default' => true])
            ->addColumn('created_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['uuid'], ['unique' => true])
            ->addIndex(['organization_id'])
            ->addForeignKey('organization_id', 'organizations', 'id', ['delete' => 'CASCADE'])
            ->create();

        $this->table('roles', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('organization_id', 'integer', ['signed' => false, 'null' => true, 'comment' => 'null = system role'])
            ->addColumn('name',            'string',  ['limit' => 60])
            ->addColumn('slug',            'string',  ['limit' => 60])
            ->addColumn('description',     'string',  ['limit' => 255, 'null' => true])
            ->addColumn('is_system',       'boolean', ['default' => false])
            ->addColumn('created_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['organization_id', 'slug'], ['unique' => true])
            ->create();

        $this->table('permissions', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('name',   'string', ['limit' => 80])
            ->addColumn('slug',   'string', ['limit' => 80])
            ->addColumn('group',  'string', ['limit' => 40])
            ->addIndex(['slug'], ['unique' => true])
            ->create();

        $this->table('role_permissions', ['id' => false, 'engine' => 'InnoDB'])
            ->addColumn('role_id',       'integer', ['signed' => false])
            ->addColumn('permission_id', 'integer', ['signed' => false])
            ->changePrimaryKey(['role_id', 'permission_id'])
            ->addForeignKey('role_id',       'roles',       'id', ['delete' => 'CASCADE'])
            ->addForeignKey('permission_id', 'permissions', 'id', ['delete' => 'CASCADE'])
            ->create();

        $this->table('users', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('organization_id',   'integer', ['signed' => false])
            ->addColumn('uuid',              'char',    ['limit' => 36])
            ->addColumn('name',              'string',  ['limit' => 120])
            ->addColumn('email',             'string',  ['limit' => 190])
            ->addColumn('phone',             'string',  ['limit' => 20, 'null' => true])
            ->addColumn('password',          'string',  ['limit' => 255])
            ->addColumn('two_factor_secret', 'text',    ['null' => true, 'comment' => 'encrypted'])
            ->addColumn('two_factor_enabled','boolean', ['default' => false])
            ->addColumn('recovery_codes',    'text',    ['null' => true, 'comment' => 'JSON array, hashed'])
            ->addColumn('email_verified_at', 'timestamp', ['null' => true])
            ->addColumn('status',            'enum',    ['values' => ['active', 'invited', 'suspended'], 'default' => 'invited'])
            ->addColumn('failed_logins',     'tinyinteger', ['default' => 0, 'signed' => false])
            ->addColumn('locked_until',      'timestamp', ['null' => true])
            ->addColumn('last_login_at',     'timestamp', ['null' => true])
            ->addColumn('last_login_ip',     'string',    ['limit' => 45, 'null' => true])
            ->addColumn('created_at',        'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at',        'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addColumn('deleted_at',        'timestamp', ['null' => true])
            ->addIndex(['uuid'],                          ['unique' => true])
            ->addIndex(['organization_id', 'email'],      ['unique' => true])
            ->addIndex(['organization_id'])
            ->addForeignKey('organization_id', 'organizations', 'id', ['delete' => 'RESTRICT'])
            ->create();

        $this->table('user_roles', ['id' => false, 'engine' => 'InnoDB'])
            ->addColumn('user_id', 'integer', ['signed' => false])
            ->addColumn('role_id', 'integer', ['signed' => false])
            ->changePrimaryKey(['user_id', 'role_id'])
            ->addForeignKey('user_id', 'users', 'id', ['delete' => 'CASCADE'])
            ->addForeignKey('role_id', 'roles', 'id', ['delete' => 'CASCADE'])
            ->create();

        $this->table('user_branch_access', ['id' => false, 'engine' => 'InnoDB'])
            ->addColumn('user_id',   'integer', ['signed' => false])
            ->addColumn('branch_id', 'integer', ['signed' => false])
            ->changePrimaryKey(['user_id', 'branch_id'])
            ->addForeignKey('user_id',   'users',    'id', ['delete' => 'CASCADE'])
            ->addForeignKey('branch_id', 'branches', 'id', ['delete' => 'CASCADE'])
            ->create();

        $this->table('invitations', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('organization_id', 'integer', ['signed' => false])
            ->addColumn('token',           'char',    ['limit' => 64])
            ->addColumn('email',           'string',  ['limit' => 190])
            ->addColumn('role_id',         'integer', ['signed' => false, 'null' => true])
            ->addColumn('invited_by',      'integer', ['signed' => false])
            ->addColumn('accepted_at',     'timestamp', ['null' => true])
            ->addColumn('expires_at',      'timestamp')
            ->addColumn('created_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['token'], ['unique' => true])
            ->addIndex(['organization_id', 'email'])
            ->create();
    }

    // ─────────────────────────────────────────────────────────────────────────
    private function createInventoryTables(): void
    {
        $this->table('categories', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('organization_id', 'integer', ['signed' => false])
            ->addColumn('name',            'string',  ['limit' => 100])
            ->addColumn('parent_id',       'integer', ['signed' => false, 'null' => true])
            ->addIndex(['organization_id', 'name'], ['unique' => true])
            ->create();

        $this->table('brands', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('organization_id', 'integer', ['signed' => false])
            ->addColumn('name',            'string',  ['limit' => 100])
            ->addIndex(['organization_id', 'name'], ['unique' => true])
            ->create();

        $this->table('suppliers', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('organization_id', 'integer', ['signed' => false])
            ->addColumn('uuid',            'char',    ['limit' => 36])
            ->addColumn('name',            'string',  ['limit' => 150])
            ->addColumn('contact_name',    'string',  ['limit' => 100, 'null' => true])
            ->addColumn('phone',           'string',  ['limit' => 30,  'null' => true])
            ->addColumn('email',           'string',  ['limit' => 190, 'null' => true])
            ->addColumn('address',         'text',    ['null' => true])
            ->addColumn('created_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['uuid'], ['unique' => true])
            ->addIndex(['organization_id'])
            ->create();

        $this->table('products', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('organization_id', 'integer', ['signed' => false])
            ->addColumn('uuid',            'char',    ['limit' => 36])
            ->addColumn('category_id',     'integer', ['signed' => false, 'null' => true])
            ->addColumn('brand_id',        'integer', ['signed' => false, 'null' => true])
            ->addColumn('name',            'string',  ['limit' => 190])
            ->addColumn('sku',             'string',  ['limit' => 64, 'null' => true])
            ->addColumn('internal_code',   'string',  ['limit' => 64, 'null' => true])
            ->addColumn('barcode',         'string',  ['limit' => 64, 'null' => true])
            ->addColumn('unit_of_measure', 'string',  ['limit' => 32, 'default' => 'unit'])
            ->addColumn('description',     'text',    ['null' => true])
            ->addColumn('image_path',      'string',  ['limit' => 255, 'null' => true])
            ->addColumn('status',          'enum',    ['values' => ['active', 'archived'], 'default' => 'active'])
            ->addColumn('created_by',      'integer', ['signed' => false])
            ->addColumn('created_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addColumn('deleted_at',      'timestamp', ['null' => true])
            ->addIndex(['uuid'],                       ['unique' => true])
            ->addIndex(['organization_id', 'sku'],     ['unique' => true])
            ->addIndex(['organization_id', 'barcode'])
            ->addIndex(['organization_id', 'status'])
            ->create();

        $this->table('batches', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('organization_id',     'integer', ['signed' => false])
            ->addColumn('branch_id',           'integer', ['signed' => false, 'null' => true])
            ->addColumn('uuid',                'char',    ['limit' => 36])
            ->addColumn('product_id',          'integer', ['signed' => false])
            ->addColumn('supplier_id',         'integer', ['signed' => false, 'null' => true])
            ->addColumn('batch_number',        'string',  ['limit' => 64])
            ->addColumn('quantity',            'decimal', ['precision' => 12, 'scale' => 2])
            ->addColumn('quantity_remaining',  'decimal', ['precision' => 12, 'scale' => 2])
            ->addColumn('manufacture_date',    'date',    ['null' => true])
            ->addColumn('expiry_date',         'date')
            ->addColumn('warehouse_location',  'string',  ['limit' => 120, 'null' => true])
            ->addColumn('notes',               'text',    ['null' => true])
            ->addColumn('expiry_status_cache', 'enum',    ['values' => ['safe', 'near', 'critical', 'expired'], 'default' => 'safe'])
            ->addColumn('status',              'enum',    ['values' => ['active', 'depleted', 'disposed', 'archived'], 'default' => 'active'])
            ->addColumn('created_by',          'integer', ['signed' => false])
            ->addColumn('created_at',          'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at',          'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addColumn('deleted_at',          'timestamp', ['null' => true])
            ->addIndex(['uuid'], ['unique' => true])
            ->addIndex(['organization_id', 'product_id', 'batch_number'], ['unique' => true])
            ->addIndex(['organization_id', 'expiry_date'])
            ->addIndex(['organization_id', 'status', 'expiry_date'])
            ->addIndex(['organization_id', 'expiry_status_cache'])
            ->addForeignKey('product_id', 'products', 'id', ['delete' => 'RESTRICT'])
            ->create();

        $this->table('batch_movements', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('organization_id', 'integer', ['signed' => false])
            ->addColumn('batch_id',        'integer', ['signed' => false])
            ->addColumn('type',            'enum',    ['values' => ['intake', 'sale', 'adjustment', 'disposal', 'transfer']])
            ->addColumn('quantity',        'decimal', ['precision' => 12, 'scale' => 2, 'comment' => 'positive=in, negative=out'])
            ->addColumn('note',            'string',  ['limit' => 255, 'null' => true])
            ->addColumn('created_by',      'integer', ['signed' => false])
            ->addColumn('created_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['organization_id', 'batch_id'])
            ->addForeignKey('batch_id', 'batches', 'id', ['delete' => 'CASCADE'])
            ->create();
    }

    // ─────────────────────────────────────────────────────────────────────────
    private function createNotificationTables(): void
    {
        $this->table('notification_rules', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('organization_id', 'integer', ['signed' => false])
            ->addColumn('name',            'string',  ['limit' => 120])
            ->addColumn('days_before',     'smallinteger', ['signed' => false])
            ->addColumn('channels',        'json',    ['comment' => '["email","in_app"]'])
            ->addColumn('recipients',      'json',    ['comment' => 'user ids or role slugs'])
            ->addColumn('scope',           'json',    ['null' => true, 'comment' => 'optional category/branch filter'])
            ->addColumn('is_active',       'boolean', ['default' => true])
            ->addColumn('created_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['organization_id', 'is_active'])
            ->addForeignKey('organization_id', 'organizations', 'id', ['delete' => 'CASCADE'])
            ->create();

        $this->table('notification_logs', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('organization_id', 'integer', ['signed' => false])
            ->addColumn('rule_id',         'integer', ['signed' => false, 'null' => true])
            ->addColumn('batch_id',        'integer', ['signed' => false, 'null' => true])
            ->addColumn('channel',         'string',  ['limit' => 20])
            ->addColumn('recipient',       'string',  ['limit' => 190])
            ->addColumn('subject',         'string',  ['limit' => 190, 'null' => true])
            ->addColumn('body_digest',     'char',    ['limit' => 64,  'null' => true])
            ->addColumn('status',          'enum',    ['values' => ['queued', 'sent', 'delivered', 'failed']])
            ->addColumn('error',           'text',    ['null' => true])
            ->addColumn('dedupe_key',      'char',    ['limit' => 64])
            ->addColumn('sent_at',         'timestamp', ['null' => true])
            ->addColumn('created_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['dedupe_key'], ['unique' => true])
            ->addIndex(['organization_id', 'created_at'])
            ->addIndex(['status'])
            ->create();

        $this->table('in_app_notifications', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('organization_id', 'integer', ['signed' => false])
            ->addColumn('user_id',         'integer', ['signed' => false])
            ->addColumn('type',            'string',  ['limit' => 60])
            ->addColumn('title',           'string',  ['limit' => 190])
            ->addColumn('message',         'text')
            ->addColumn('data',            'json',    ['null' => true])
            ->addColumn('read_at',         'timestamp', ['null' => true])
            ->addColumn('created_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['user_id', 'read_at'])
            ->addIndex(['organization_id', 'created_at'])
            ->create();
    }

    // ─────────────────────────────────────────────────────────────────────────
    private function createBillingTables(): void
    {
        $this->table('subscriptions', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('organization_id',       'integer', ['signed' => false])
            ->addColumn('plan_id',               'integer', ['signed' => false])
            ->addColumn('billing_cycle',         'enum',    ['values' => ['monthly', 'annual']])
            ->addColumn('status',                'enum',    ['values' => ['trialing', 'active', 'past_due', 'grace', 'suspended', 'cancelled'], 'default' => 'trialing'])
            ->addColumn('current_period_start',  'date')
            ->addColumn('current_period_end',    'date')
            ->addColumn('cancel_at_period_end',  'boolean', ['default' => false])
            ->addColumn('trial_ends_at',         'timestamp', ['null' => true])
            ->addColumn('created_at',            'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at',            'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['organization_id'])
            ->addIndex(['status', 'current_period_end'])
            ->addForeignKey('organization_id', 'organizations', 'id', ['delete' => 'RESTRICT'])
            ->addForeignKey('plan_id',         'plans',         'id', ['delete' => 'RESTRICT'])
            ->create();

        $this->table('invoices', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('organization_id',  'integer', ['signed' => false])
            ->addColumn('subscription_id',  'integer', ['signed' => false])
            ->addColumn('uuid',             'char',    ['limit' => 36])
            ->addColumn('invoice_number',   'string',  ['limit' => 30])
            ->addColumn('amount',           'decimal', ['precision' => 12, 'scale' => 2])
            ->addColumn('currency',         'char',    ['limit' => 3, 'default' => 'UGX'])
            ->addColumn('status',           'enum',    ['values' => ['draft', 'open', 'paid', 'void'], 'default' => 'open'])
            ->addColumn('due_date',         'date')
            ->addColumn('paid_at',          'timestamp', ['null' => true])
            ->addColumn('period_start',     'date')
            ->addColumn('period_end',       'date')
            ->addColumn('notes',            'text',    ['null' => true])
            ->addColumn('created_at',       'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at',       'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['uuid'],            ['unique' => true])
            ->addIndex(['invoice_number'],  ['unique' => true])
            ->addIndex(['organization_id', 'status'])
            ->addForeignKey('organization_id', 'organizations', 'id', ['delete' => 'RESTRICT'])
            ->addForeignKey('subscription_id', 'subscriptions', 'id', ['delete' => 'RESTRICT'])
            ->create();

        $this->table('payments', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('organization_id',         'integer', ['signed' => false])
            ->addColumn('invoice_id',              'integer', ['signed' => false])
            ->addColumn('gateway',                 'string',  ['limit' => 30, 'default' => 'marzpay'])
            ->addColumn('gateway_reference',       'char',    ['limit' => 36, 'comment' => 'UUID we generate'])
            ->addColumn('gateway_txn_uuid',        'string',  ['limit' => 36, 'null' => true, 'comment' => 'MarzPay transaction uuid'])
            ->addColumn('provider',                'string',  ['limit' => 30, 'null' => true])
            ->addColumn('provider_transaction_id', 'string',  ['limit' => 120, 'null' => true])
            ->addColumn('amount',                  'decimal', ['precision' => 12, 'scale' => 2])
            ->addColumn('currency',                'char',    ['limit' => 3, 'default' => 'UGX'])
            ->addColumn('payment_method',          'enum',    ['values' => ['mobile_money', 'card'], 'default' => 'mobile_money'])
            ->addColumn('phone_number',            'string',  ['limit' => 20, 'null' => true])
            ->addColumn('status',                  'enum',    ['values' => ['pending', 'processing', 'completed', 'failed', 'cancelled'], 'default' => 'pending'])
            ->addColumn('verified_at',             'timestamp', ['null' => true])
            ->addColumn('raw_callback',            'json',    ['null' => true])
            ->addColumn('created_at',              'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at',              'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['gateway', 'gateway_reference'], ['unique' => true])
            ->addIndex(['organization_id', 'status'])
            ->addIndex(['status', 'created_at'])
            ->addForeignKey('organization_id', 'organizations', 'id', ['delete' => 'RESTRICT'])
            ->addForeignKey('invoice_id',      'invoices',      'id', ['delete' => 'RESTRICT'])
            ->create();
    }

    // ─────────────────────────────────────────────────────────────────────────
    private function createQueueAndSupportTables(): void
    {
        $this->table('jobs', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('queue',        'string',    ['limit' => 60, 'default' => 'default'])
            ->addColumn('payload',      'text',      ['limit' => \Phinx\Db\Adapter\MysqlAdapter::TEXT_MEDIUM])
            ->addColumn('status',       'enum',      ['values' => ['pending', 'reserved', 'completed', 'failed'], 'default' => 'pending'])
            ->addColumn('attempts',     'tinyinteger', ['default' => 0, 'signed' => false])
            ->addColumn('max_attempts', 'tinyinteger', ['default' => 3, 'signed' => false])
            ->addColumn('dedupe_key',   'string',    ['limit' => 120, 'null' => true])
            ->addColumn('last_error',   'text',      ['null' => true])
            ->addColumn('available_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('reserved_at',  'timestamp', ['null' => true])
            ->addColumn('completed_at', 'timestamp', ['null' => true])
            ->addColumn('created_at',   'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['status', 'queue', 'available_at'])
            ->addIndex(['dedupe_key'])
            ->create();

        $this->table('failed_jobs', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('queue',      'string',  ['limit' => 60])
            ->addColumn('payload',    'text',    ['limit' => \Phinx\Db\Adapter\MysqlAdapter::TEXT_MEDIUM])
            ->addColumn('error',      'text',    ['null' => true])
            ->addColumn('attempts',   'tinyinteger', ['signed' => false])
            ->addColumn('failed_at',  'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->create();

        $this->table('cache', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('key',        'string',    ['limit' => 255])
            ->addColumn('value',      'text',      ['limit' => \Phinx\Db\Adapter\MysqlAdapter::TEXT_MEDIUM])
            ->addColumn('expires_at', 'timestamp', ['null' => true])
            ->addIndex(['key'], ['unique' => true])
            ->addIndex(['expires_at'])
            ->create();

        $this->table('sessions', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('session_id', 'char',    ['limit' => 64])
            ->addColumn('user_id',    'integer', ['signed' => false, 'null' => true])
            ->addColumn('ip_address', 'string',  ['limit' => 45, 'null' => true])
            ->addColumn('user_agent', 'string',  ['limit' => 300, 'null' => true])
            ->addColumn('payload',    'text')
            ->addColumn('last_activity', 'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['session_id'],   ['unique' => true])
            ->addIndex(['last_activity'])
            ->create();

        $this->table('password_resets', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('email',      'string',    ['limit' => 190])
            ->addColumn('token',      'char',      ['limit' => 64])
            ->addColumn('expires_at', 'timestamp')
            ->addColumn('used_at',    'timestamp', ['null' => true])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['token'], ['unique' => true])
            ->addIndex(['email'])
            ->create();

        $this->table('scheduled_tasks', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('name',          'string',    ['limit' => 80])
            ->addColumn('handler',       'string',    ['limit' => 255])
            ->addColumn('data',          'json',      ['null' => true])
            ->addColumn('frequency',     'string',    ['limit' => 20, 'comment' => 'daily|hourly|every_15min'])
            ->addColumn('run_at',        'timestamp', ['comment' => 'next scheduled run'])
            ->addColumn('last_run_at',   'timestamp', ['null' => true])
            ->addColumn('last_run_status','enum',     ['values' => ['success', 'failed'], 'null' => true])
            ->addColumn('is_active',     'boolean',   ['default' => true])
            ->addIndex(['name'], ['unique' => true])
            ->addIndex(['run_at', 'is_active'])
            ->create();
    }

    // ─────────────────────────────────────────────────────────────────────────
    private function createAuditTables(): void
    {
        // append-only; DO NOT add UPDATE/DELETE grants for app DB user
        $this->table('audit_logs', ['engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci'])
            ->addColumn('organization_id', 'integer', ['signed' => false, 'null' => true])
            ->addColumn('user_id',         'integer', ['signed' => false, 'null' => true])
            ->addColumn('admin_user_id',   'integer', ['signed' => false, 'null' => true])
            ->addColumn('action',          'string',  ['limit' => 80])
            ->addColumn('auditable_type',  'string',  ['limit' => 120, 'null' => true])
            ->addColumn('auditable_id',    'integer', ['signed' => false, 'null' => true])
            ->addColumn('old_values',      'json',    ['null' => true])
            ->addColumn('new_values',      'json',    ['null' => true])
            ->addColumn('ip_address',      'string',  ['limit' => 45, 'null' => true])
            ->addColumn('user_agent',      'string',  ['limit' => 300, 'null' => true])
            ->addColumn('created_at',      'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['organization_id', 'created_at'])
            ->addIndex(['auditable_type', 'auditable_id'])
            ->addIndex(['action'])
            ->create();
    }
}
