<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\TenantContext;
use Doctrine\DBAL\Connection;

/**
 * AuditService — append-only audit trail.
 *
 * All writes go to audit_logs. The DB user should NOT have
 * UPDATE or DELETE privileges on that table.
 */
final class AuditService
{
    public function __construct(
        private readonly Connection    $db,
        private readonly TenantContext $tenant,
    ) {}

    public function log(
        string  $action,
        ?string $auditableType = null,
        ?int    $auditableId   = null,
        ?array  $oldValues     = null,
        ?array  $newValues     = null,
        ?int    $userId        = null,
    ): void {
        // Strip password hashes from audit records
        $sanitize = fn(?array $v) => $v
            ? array_diff_key($v, array_flip(['password', 'two_factor_secret', 'recovery_codes']))
            : null;

        $orgId = null;
        try {
            $orgId = $this->tenant->isResolved() ? $this->tenant->organizationId() : null;
        } catch (\Throwable) {}

        $this->db->insert('audit_logs', [
            'organization_id' => $orgId,
            'user_id'         => $userId,
            'action'          => $action,
            'auditable_type'  => $auditableType,
            'auditable_id'    => $auditableId,
            'old_values'      => $sanitize($oldValues) !== null ? json_encode($sanitize($oldValues)) : null,
            'new_values'      => $sanitize($newValues) !== null ? json_encode($sanitize($newValues)) : null,
            'ip_address'      => substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45),
            'user_agent'      => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 300),
            'created_at'      => date('Y-m-d H:i:s'),
        ]);
    }
}
