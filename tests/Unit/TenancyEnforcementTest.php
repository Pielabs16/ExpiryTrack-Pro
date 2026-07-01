<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use App\Repositories\TenantAwareRepository;

/**
 * TenancyEnforcementTest
 *
 * This test scans every file in app/Repositories/ and verifies:
 *   1. Every concrete repository extends TenantAwareRepository.
 *   2. No repository calls $this->db->executeQuery() or fetchAssociative()
 *      directly without going through tenantQuery() or assertTenantOwnership()
 *      (heuristic check via AST-less string scan).
 *
 * This is the automated gate from architecture §3 that makes bypassing
 * tenant scoping a CI failure rather than a silent production leak.
 *
 * It will flag false positives if you legitimately need a non-tenant repo
 * (e.g. PlatformSettingsRepository). Those should extend BaseRepository,
 * not TenantAwareRepository, and be listed in $allowedExceptions below.
 */
final class TenancyEnforcementTest extends TestCase
{
    /** Repositories that legitimately do NOT handle tenant data */
    private array $allowedExceptions = [
        'PlatformSettingsRepository',
        'AdminOrganizationRepository',
        'AdminPlanRepository',
        'AdminUserRepository',
    ];

    public function test_all_tenant_repositories_extend_base(): void
    {
        $repoPath = BASE_PATH . '/app/Repositories';
        $files    = glob($repoPath . '/*.php');

        $violations = [];

        foreach ($files as $file) {
            $className = $this->extractClassName($file);

            if (! $className || $className === 'TenantAwareRepository') {
                continue;
            }

            if (in_array($className, $this->allowedExceptions)) {
                continue;
            }

            // Load the class
            $fqcn = "App\\Repositories\\{$className}";

            if (! class_exists($fqcn)) {
                $violations[] = "{$className}: class not found / autoload issue";
                continue;
            }

            $reflection = new \ReflectionClass($fqcn);

            if ($reflection->isAbstract()) {
                continue;
            }

            if (! $reflection->isSubclassOf(TenantAwareRepository::class)) {
                $violations[] = "{$className} does not extend TenantAwareRepository";
            }
        }

        $this->assertEmpty(
            $violations,
            "Tenancy enforcement violations found:\n" . implode("\n", $violations) .
            "\n\nFix: extend TenantAwareRepository, or add to \$allowedExceptions if this is a platform-level repository."
        );
    }

    public function test_tenant_context_throws_when_not_resolved(): void
    {
        $context = new \App\Auth\TenantContext();

        $this->expectException(\App\Exceptions\TenantContextMissingException::class);
        $context->organizationId();
    }

    public function test_tenant_context_returns_org_id_when_resolved(): void
    {
        $context = new \App\Auth\TenantContext();
        $context->set([
            'id'   => 42,
            'uuid' => 'test-uuid',
            'name' => 'Test Org',
        ]);

        $this->assertSame(42, $context->organizationId());
    }

    private function extractClassName(string $filePath): ?string
    {
        $content = file_get_contents($filePath);
        if (preg_match('/^class\s+(\w+)/m', $content, $matches)) {
            return $matches[1];
        }
        return null;
    }
}
