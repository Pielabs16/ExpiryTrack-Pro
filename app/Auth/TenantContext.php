<?php

declare(strict_types=1);

namespace App\Auth;

use App\Exceptions\TenantContextMissingException;

/**
 * TenantContext holds the active organization for the current request.
 *
 * This is the structural replacement for Eloquent global scopes.
 * Every tenant-aware repository receives this via constructor injection.
 * If a repository is called before the tenant is resolved (i.e. before
 * TenantMiddleware runs), it throws TenantContextMissingException rather
 * than silently returning cross-tenant data.
 *
 * This class is registered as a single instance per request in the DI
 * container. TenantMiddleware calls set() once; all repositories call
 * organizationId() which enforces it is set.
 */
final class TenantContext
{
    private ?int    $organizationId   = null;
    private ?string $organizationUuid = null;
    private ?array  $organization     = null;
    private bool    $resolved         = false;

    public function set(array $organization): void
    {
        $this->organization     = $organization;
        $this->organizationId   = (int) $organization['id'];
        $this->organizationUuid = $organization['uuid'];
        $this->resolved         = true;
    }

    /**
     * Returns the integer PK used in all WHERE clauses.
     * Throws if tenant has not been resolved — this is intentional.
     * A crash here means a developer forgot TenantMiddleware on a route,
     * which is better than a silent data leak.
     */
    public function organizationId(): int
    {
        if (! $this->resolved) {
            throw new TenantContextMissingException(
                'TenantContext has not been resolved. ' .
                'Ensure TenantMiddleware is applied to this route.'
            );
        }

        return $this->organizationId;
    }

    public function organizationUuid(): string
    {
        $this->organizationId(); // triggers not-resolved check
        return $this->organizationUuid;
    }

    public function organization(): array
    {
        $this->organizationId(); // triggers not-resolved check
        return $this->organization;
    }

    public function isResolved(): bool
    {
        return $this->resolved;
    }

    /**
     * Used only by Super Admin controllers that explicitly opt into
     * cross-tenant access. The call-site must be audit-logged.
     */
    public function setForAdminAccess(array $organization): void
    {
        $this->set($organization);
    }
}
