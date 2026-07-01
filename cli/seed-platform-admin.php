<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Doctrine\DBAL\DriverManager;

// Ensure BASE_PATH is defined for config expectations
if (! defined('BASE_PATH')) {
    define('BASE_PATH', realpath(__DIR__ . '/..'));
}

// Load app config
$config = require BASE_PATH . '/config/app.php';

$dbParams = [
    'dbname' => $config['database']['name'],
    'user'   => $config['database']['user'],
    'password' => $config['database']['password'],
    'host'   => $config['database']['host'],
    'port'   => (int) ($config['database']['port'] ?? 3306),
    'driver' => 'pdo_mysql',
    'charset' => 'utf8mb4',
];

$conn = DriverManager::getConnection($dbParams);

// Get credentials from args or env
$email = $argv[1] ?? getenv('SUPER_ADMIN_EMAIL') ?: 'admin@localhost';
$password = $argv[2] ?? getenv('SUPER_ADMIN_PASSWORD') ?: 'ChangeMe123!';
$name = $argv[3] ?? getenv('SUPER_ADMIN_NAME') ?: 'Platform Admin';

echo "Seeding platform admin: {$email}\n";

$conn->beginTransaction();
try {
    // Ensure platform organization
    $org = $conn->fetchAssociative("SELECT id FROM organizations WHERE slug = 'platform' LIMIT 1");
    if (! $org) {
        $conn->executeStatement("INSERT INTO organizations (uuid, name, slug, timezone, currency, status, created_at, updated_at) VALUES (UUID(), 'Platform', 'platform', 'Africa/Kampala', 'UGX', 'active', NOW(), NOW())");
        $org = $conn->fetchAssociative("SELECT id FROM organizations WHERE slug = 'platform' LIMIT 1");
    }
    $orgId = (int) $org['id'];

    // Ensure platform_admin role
    $role = $conn->fetchAssociative("SELECT id FROM roles WHERE slug = 'platform_admin' LIMIT 1");
    if (! $role) {
        $conn->executeStatement("INSERT INTO roles (organization_id, name, slug, is_system, created_at) VALUES (NULL, 'Platform Admin', 'platform_admin', 1, NOW())");
        $role = $conn->fetchAssociative("SELECT id FROM roles WHERE slug = 'platform_admin' LIMIT 1");
    }
    $roleId = (int) $role['id'];

    // Skip if user exists
    $existing = $conn->fetchAssociative('SELECT id FROM users WHERE email = ? LIMIT 1', [$email]);
    if ($existing) {
        echo "User already exists with email {$email} (id={$existing['id']}).\n";
        $conn->commit();
        exit(0);
    }

    $hash = password_hash($password, PASSWORD_ARGON2ID, [
        'memory_cost' => 65536,
        'time_cost'   => 4,
        'threads'     => 1,
    ]);

    $conn->executeStatement('INSERT INTO users (organization_id, uuid, name, email, password, status, created_at, updated_at) VALUES (?, UUID(), ?, ?, ?, "active", NOW(), NOW())', [$orgId, $name, $email, $hash]);

    $user = $conn->fetchAssociative('SELECT id FROM users WHERE email = ? LIMIT 1', [$email]);
    if ($user) {
        $conn->executeStatement('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)', [(int) $user['id'], $roleId]);
        echo "Created platform admin user: {$email} (id={$user['id']})\n";
        echo "Password: {$password}\n";
    }

    $conn->commit();
    echo "Seeding complete.\n";
} catch (Throwable $e) {
    $conn->rollBack();
    echo "Error: " . $e->getMessage() . "\n";
    exit(1);
}
