<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use App\Auth\AuthManager;
use App\Exceptions\{AuthException, AccountLockedException};

/**
 * Auth integration tests.
 *
 * These tests require a real database connection (test DB).
 * Set DB_NAME=expirytrack_test in your test environment.
 *
 * Run: vendor/bin/phpunit tests/Feature/AuthTest.php
 */
final class AuthTest extends TestCase
{
    private static \DI\Container $container;

    public static function setUpBeforeClass(): void
    {
        define('BASE_PATH', dirname(__DIR__, 2));
        require BASE_PATH . '/vendor/autoload.php';

        $dotenv = \Dotenv\Dotenv::createImmutable(BASE_PATH, '.env.test');
        $dotenv->safeLoad();

        $_ENV['APP_ENV'] = $_ENV['APP_ENV'] ?? 'testing';
        $_ENV['DB_NAME'] = $_ENV['DB_NAME'] ?? 'expirytrack_test';
        $_ENV['DB_USER'] = $_ENV['DB_USER'] ?? 'root';
        $_ENV['DB_PASS'] = $_ENV['DB_PASS'] ?? '';
        $_ENV['DB_HOST'] = $_ENV['DB_HOST'] ?? '127.0.0.1';
        $_ENV['DB_PORT'] = $_ENV['DB_PORT'] ?? '3306';
        $_ENV['ENCRYPTION_KEY'] = $_ENV['ENCRYPTION_KEY'] ?? str_repeat('0', 64);

        $builder = new \DI\ContainerBuilder();
        (require BASE_PATH . '/app/bootstrap.php')($builder);
        self::$container = $builder->build();
    }

    public function test_registration_creates_org_and_user(): void
    {
        $auth = self::$container->get(AuthManager::class);

        $user = $auth->register([
            'org_name' => 'Test Pharmacy ' . uniqid(),
            'name'     => 'Test User',
            'email'    => 'test_' . uniqid() . '@example.com',
            'password' => 'SecurePassword123!',
            'timezone' => 'Africa/Kampala',
        ]);

        $this->assertNotEmpty($user['id']);
        $this->assertNotEmpty($user['organization_id']);
        $this->assertEquals('active', $user['status']);
    }

    public function test_login_fails_with_wrong_password(): void
    {
        $auth = self::$container->get(AuthManager::class);

        $this->expectException(AuthException::class);
        $auth->attempt('nonexistent@example.com', 'wrongpass', '127.0.0.1');
    }

    public function test_account_locks_after_five_failed_attempts(): void
    {
        $auth  = self::$container->get(AuthManager::class);
        $email = 'locktest_' . uniqid() . '@example.com';

        // Register first
        $auth->register([
            'org_name' => 'Lock Test Org',
            'name'     => 'Lock User',
            'email'    => $email,
            'password' => 'SecurePassword123!',
        ]);

        // Five failed attempts
        for ($i = 0; $i < 5; $i++) {
            try {
                $auth->attempt($email, 'wrongpassword', '127.0.0.2');
            } catch (AuthException) {
                // Expected
            }
        }

        // Sixth attempt should throw AccountLockedException
        $this->expectException(AccountLockedException::class);
        $auth->attempt($email, 'wrongpassword', '127.0.0.2');
    }

    public function test_tenant_context_missing_throws(): void
    {
        $context = new \App\Auth\TenantContext();

        $this->expectException(\App\Exceptions\TenantContextMissingException::class);
        $context->organizationId();
    }

    public function test_tenant_context_resolves_after_set(): void
    {
        $context = new \App\Auth\TenantContext();
        $context->set(['id' => 1, 'uuid' => 'abc', 'name' => 'Test']);

        $this->assertEquals(1, $context->organizationId());
    }

    public function test_encrypter_round_trip(): void
    {
        $key       = str_repeat("\x00", 32); // Test key
        $encrypter = new \App\Support\Encrypter($key);

        $plaintext  = 'SECRET_2FA_SEED_VALUE';
        $ciphertext = $encrypter->encrypt($plaintext);

        $this->assertNotEquals($plaintext, $ciphertext);
        $this->assertEquals($plaintext, $encrypter->decrypt($ciphertext));
    }

    public function test_encrypter_different_ciphertext_each_time(): void
    {
        $key       = str_repeat("\x01", 32);
        $encrypter = new \App\Support\Encrypter($key);

        $c1 = $encrypter->encrypt('same text');
        $c2 = $encrypter->encrypt('same text');

        // IV is random each call — ciphertexts should differ
        $this->assertNotEquals($c1, $c2);
        // But both decrypt to the same value
        $this->assertEquals($encrypter->decrypt($c1), $encrypter->decrypt($c2));
    }
}
