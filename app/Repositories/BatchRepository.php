<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Auth\TenantContext;
use Doctrine\DBAL\Connection;

final class BatchRepository extends TenantAwareRepository
{
    public function __construct(Connection $db, TenantContext $tenant)
    {
        parent::__construct($db, $tenant);
    }

    // ── Reads ─────────────────────────────────────────────────────────────────

    public function findByUuid(string $uuid): array
    {
        return $this->assertTenantOwnership('batches', $uuid);
    }

    public function getMovements(int $batchId): array
    {
        return $this->db->fetchAllAssociative(
            "SELECT bm.*, COALESCE(u.name, 'System') AS user_name
             FROM batch_movements bm
             LEFT JOIN users u ON u.id = bm.created_by
             WHERE bm.batch_id = ? AND bm.organization_id = ?
             ORDER BY bm.created_at DESC",
            [$batchId, $this->orgId()]
        );
    }

    public function list(array $filters = [], int $page = 1, int $perPage = 25): array
    {
        $qb = $this->tenantQuery('batches', 'b')
            ->select(
                'b.*',
                'p.name AS product_name',
                'p.sku  AS product_sku',
                's.name AS supplier_name',
                'br.name AS branch_name'
            )
            ->leftJoin('b', 'products',  'p',  'p.id = b.product_id')
            ->leftJoin('b', 'suppliers', 's',  's.id = b.supplier_id')
            ->leftJoin('b', 'branches',  'br', 'br.id = b.branch_id')
            ->andWhere('b.deleted_at IS NULL')
            ->orderBy('b.expiry_date', 'ASC');

        if (! empty($filters['status'])) {
            $qb->andWhere('b.status = :status')
               ->setParameter('status', $filters['status']);
        }

        if (! empty($filters['expiry_status'])) {
            $qb->andWhere('b.expiry_status_cache = :expiry_status')
               ->setParameter('expiry_status', $filters['expiry_status']);
        }

        if (! empty($filters['product_id'])) {
            $qb->andWhere('b.product_id = :product_id')
               ->setParameter('product_id', (int) $filters['product_id']);
        }

        if (! empty($filters['branch_id'])) {
            $qb->andWhere('b.branch_id = :branch_id')
               ->setParameter('branch_id', (int) $filters['branch_id']);
        }

        if (! empty($filters['search'])) {
            $qb->andWhere('(b.batch_number LIKE :search OR p.name LIKE :search OR p.sku LIKE :search)')
               ->setParameter('search', '%' . $filters['search'] . '%');
        }

        if (! empty($filters['expiry_from'])) {
            $qb->andWhere('b.expiry_date >= :expiry_from')
               ->setParameter('expiry_from', $filters['expiry_from']);
        }

        if (! empty($filters['expiry_to'])) {
            $qb->andWhere('b.expiry_date <= :expiry_to')
               ->setParameter('expiry_to', $filters['expiry_to']);
        }

        return $this->paginate($qb, $page, $perPage);
    }

    /**
     * Returns batches expiring within $days days (for the expiry engine).
     * This is an exact-day match: expiry_date = today + $days.
     */
    public function expiringOnDay(int $daysFromNow, string $timezone): array
    {
        // We compute "today" in the tenant's timezone, not UTC.
        $targetDate = (new \DateTimeImmutable('now', new \DateTimeZone($timezone)))
            ->modify("+{$daysFromNow} days")
            ->format('Y-m-d');

        return $this->db->fetchAllAssociative(
            "SELECT b.*, p.name AS product_name, p.sku AS product_sku
             FROM batches b
             JOIN products p ON p.id = b.product_id
             WHERE b.organization_id = ?
               AND b.expiry_date = ?
               AND b.status = 'active'
               AND b.deleted_at IS NULL",
            [$this->orgId(), $targetDate]
        );
    }

    public function expiryStatusCounts(): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT expiry_status_cache AS status, COUNT(*) AS count
             FROM batches
             WHERE organization_id = ? AND status = 'active' AND deleted_at IS NULL
             GROUP BY expiry_status_cache",
            [$this->orgId()]
        );

        $counts = ['safe' => 0, 'near' => 0, 'critical' => 0, 'expired' => 0];
        foreach ($rows as $row) {
            $counts[$row['status']] = (int) $row['count'];
        }

        return $counts;
    }

    // ── Writes ────────────────────────────────────────────────────────────────

    public function create(array $data): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->insert('batches', [
            'organization_id'    => $this->orgId(),
            'uuid'               => \Ramsey\Uuid\Uuid::uuid4()->toString(),
            'product_id'         => $data['product_id'],
            'branch_id'          => $data['branch_id'] ?? null,
            'supplier_id'        => $data['supplier_id'] ?? null,
            'batch_number'       => $data['batch_number'],
            'quantity'           => $data['quantity'],
            'quantity_remaining' => $data['quantity'],
            'manufacture_date'   => $data['manufacture_date'] ?? null,
            'expiry_date'        => $data['expiry_date'],
            'warehouse_location' => $data['warehouse_location'] ?? null,
            'notes'              => $data['notes'] ?? null,
            'expiry_status_cache'=> $this->computeExpiryStatus($data['expiry_date']),
            'status'             => 'active',
            'created_by'         => $data['created_by'],
            'created_at'         => $now,
            'updated_at'         => $now,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function update(string $uuid, array $data): void
    {
        $batch = $this->assertTenantOwnership('batches', $uuid);

        $updateData = array_filter([
            'batch_number'       => $data['batch_number'] ?? null,
            'quantity'           => $data['quantity'] ?? null,
            'quantity_remaining' => $data['quantity_remaining'] ?? null,
            'manufacture_date'   => $data['manufacture_date'] ?? null,
            'expiry_date'        => $data['expiry_date'] ?? null,
            'warehouse_location' => $data['warehouse_location'] ?? null,
            'supplier_id'        => $data['supplier_id'] ?? null,
            'branch_id'          => $data['branch_id'] ?? null,
            'notes'              => $data['notes'] ?? null,
            'status'             => $data['status'] ?? null,
            'updated_at'         => date('Y-m-d H:i:s'),
        ], fn($v) => $v !== null);

        if (isset($updateData['expiry_date'])) {
            $updateData['expiry_status_cache'] = $this->computeExpiryStatus($updateData['expiry_date']);
        }

        $this->db->update('batches', $updateData, [
            'id'              => $batch['id'],
            'organization_id' => $this->orgId(),
        ]);
    }

    /**
     * Refreshes expiry_status_cache for ALL active batches of this tenant.
     * Called by the daily scan job. One UPDATE per tenant, not per batch.
     */
    public function refreshExpiryStatusCache(array $thresholds, string $timezone): int
    {
        $tz   = new \DateTimeZone($timezone);
        $today = (new \DateTimeImmutable('now', $tz))->format('Y-m-d');

        // Using CASE expression for a single-pass bulk update
        $sql = "UPDATE batches
                SET expiry_status_cache = CASE
                    WHEN expiry_date < :today              THEN 'expired'
                    WHEN expiry_date <= :critical_date     THEN 'critical'
                    WHEN expiry_date <= :near_date         THEN 'near'
                    ELSE 'safe'
                END,
                updated_at = NOW()
                WHERE organization_id = :org_id
                  AND status = 'active'
                  AND deleted_at IS NULL";

        $criticalDate = (new \DateTimeImmutable('now', $tz))
            ->modify("+{$thresholds['critical']} days")->format('Y-m-d');
        $nearDate = (new \DateTimeImmutable('now', $tz))
            ->modify("+{$thresholds['near']} days")->format('Y-m-d');

        return (int) $this->db->executeStatement($sql, [
            'today'         => $today,
            'critical_date' => $criticalDate,
            'near_date'     => $nearDate,
            'org_id'        => $this->orgId(),
        ]);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function computeExpiryStatus(string $expiryDate): string
    {
        // Uses organization defaults; caller can pass resolved thresholds if needed.
        // This is a fast path for single-record operations.
        $today    = new \DateTimeImmutable('today');
        $expiry   = new \DateTimeImmutable($expiryDate);
        $daysLeft = (int) $today->diff($expiry)->days * ($expiry >= $today ? 1 : -1);

        if ($daysLeft < 0)   return 'expired';
        if ($daysLeft <= 7)  return 'critical';
        if ($daysLeft <= 30) return 'near';

        return 'safe';
    }
}
