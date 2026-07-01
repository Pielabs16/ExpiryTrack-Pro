<?php

// phinx.php — Phinx migration configuration
// Called by: vendor/bin/phinx migrate -c database/phinx.php

define('BASE_PATH', dirname(__DIR__));

$dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
$dotenv->safeLoad();

return [
    'paths' => [
        'migrations' => BASE_PATH . '/database/migrations',
        'seeds'      => BASE_PATH . '/database/seeds',
    ],
    'migration_base_class' => 'Phinx\Migration\AbstractMigration',
    'environments' => [
        'default_migration_table' => 'phinx_migrations',
        'default_environment'     => 'production',
        'production' => [
            'adapter'   => 'mysql',
            'host'      => $_ENV['DB_HOST']    ?? 'localhost',
            'port'      => $_ENV['DB_PORT']    ?? 3306,
            'name'      => $_ENV['DB_NAME']    ?? 'expirytrack',
            'user'      => $_ENV['DB_USER']    ?? 'root',
            'pass'      => $_ENV['DB_PASS']    ?? '',
            'charset'   => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
        ],
        'development' => [
            'adapter' => 'mysql',
            'host'    => 'localhost',
            'name'    => 'expirytrack_dev',
            'user'    => 'root',
            'pass'    => '',
            'charset' => 'utf8mb4',
        ],
    ],
    'version_order' => 'creation',
];
