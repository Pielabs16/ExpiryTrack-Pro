<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Auth\TenantContext;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;

/**
 * TenantAwareRepository
 *
 * All repositories that own tenant data MUST extend this class.
 * It ensures every query is automatically scoped to the active tenant.
 *
 * Structural guarantee: you cannot instantiate a tenant repo without a
 * TenantContext, and TenantContext throws if it hasn't been resolved.
 * This is the explicit, visible replacement for Eloquent global scopes.
 *
 * CI check (tests/Unit/TenancyEnforcementTest.php) verifies that no
 * concrete repository in app/Repositories/ that touches tenant tables
 * bypasses this base class.
 */
abstract class TenantAwareRepository
{
    public function __construct(
        protected readonly Connection     $db,
        protected readonly TenantContext  $tenant,
    ) {}

    /**
     * Returns the organization_id for the current request.
     * Every query must call this and include it in the WHERE clause.
     */
    final protected function orgId(): int
    {
        return $this->tenant->organizationId();
    }

    /**
     * Starts a Doctrine QueryBuilder pre-scoped to the active tenant.
     * Usage: $this->tenantQuery('batches', 'b')
     */
    final protected function tenantQuery(string $table, string $alias = ''): QueryBuilder
    {
        $qb = $this->db->createQueryBuilder();
        $ref = $alias ?: $table;

        $qb->from($table, $alias ?: null)
           ->where("{$ref}.organization_id = :_org_id")
           ->setParameter('_org_id', $this->orgId());

        return $qb;
    }

    /**
     * Checks that a record belongs to the current tenant before returning it.
     * Throws \RuntimeException (404 at controller level) if not found or wrong tenant.
     */
    final protected function assertTenantOwnership(string $table, string $uuid): array
    {
        $row = $this->db->fetchAssociative(
            "SELECT * FROM {$table} WHERE uuid = ? AND organization_id = ? AND deleted_at IS NULL",
            [$uuid, $this->orgId()]
        );

        if ($row === false) {
            throw new \App\Exceptions\NotFoundException(
                "Record not found in {$table} for uuid {$uuid}"
            );
        }

        return $row;
    }

    /**
     * Soft-delete helper — always scoped to tenant.
     */
    final protected function softDelete(string $table, int $id): void
    {
        $this->db->executeStatement(
            "UPDATE {$table} SET deleted_at = NOW() WHERE id = ? AND organization_id = ?",
            [$id, $this->orgId()]
        );
    }

    /**
     * Paginate a QueryBuilder result.
     * Returns ['data' => [...], 'total' => int, 'page' => int, 'per_page' => int, 'pages' => int]
     */
    final protected function paginate(QueryBuilder $qb, int $page = 1, int $perPage = 25): array
    {
        $page    = max(1, $page);
        $perPage = min(100, max(10, $perPage));

        // Count clone — remove ORDER BY and LIMIT for count
        $countQb = clone $qb;
        $countQb->select('COUNT(*) AS cnt')
                ->resetQueryPart('orderBy')
                ->setFirstResult(0)
                ->setMaxResults(null);

        $total = (int) $this->db->fetchOne(
            $countQb->getSQL(),
            $countQb->getParameters(),
            $countQb->getParameterTypes()
        );

        $qb->setFirstResult(($page - 1) * $perPage)
           ->setMaxResults($perPage);

        $data = $this->db->fetchAllAssociative(
            $qb->getSQL(),
            $qb->getParameters(),
            $qb->getParameterTypes()
        );

        return [
            'data'     => $data,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'pages'    => (int) ceil($total / $perPage),
        ];
    }
}
