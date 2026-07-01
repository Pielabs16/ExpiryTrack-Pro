<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\{ProductRepository, BatchRepository};
use App\Support\{Queue, Config};
use App\Auth\TenantContext;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use League\Csv\Reader;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * InventoryService
 *
 * Orchestrates product and batch operations. All mutations go through here
 * so audit logging, limit enforcement, and queue dispatch are consistent.
 */
final class InventoryService
{
    public function __construct(
        private readonly ProductRepository $products,
        private readonly BatchRepository   $batches,
        private readonly AuditService      $audit,
        private readonly Connection        $db,
        private readonly TenantContext     $tenant,
        private readonly Queue             $queue,
        private readonly Config            $config,
        private readonly LoggerInterface   $logger,
    ) {}

    // ── Products ──────────────────────────────────────────────────────────────

    public function createProduct(array $data, int $userId): array
    {
        $this->enforcePlanLimit('products');

        $id      = $this->products->create($data, $userId);
        $product = $this->products->findByUuid(
            $this->db->fetchOne('SELECT uuid FROM products WHERE id = ?', [$id])
        );

        $this->audit->log('product.created', 'products', $id, null, $product, $userId);

        return $product;
    }

    public function updateProduct(string $uuid, array $data, int $userId): array
    {
        $before = $this->products->findByUuid($uuid);
        $this->products->update($uuid, $data);
        $after  = $this->products->findByUuid($uuid);

        $this->audit->log('product.updated', 'products', (int)$after['id'], $before, $after, $userId);

        return $after;
    }

    public function archiveProduct(string $uuid, int $userId): void
    {
        $product = $this->products->findByUuid($uuid);
        $this->products->archive($uuid);
        $this->audit->log('product.archived', 'products', (int)$product['id'], $product, null, $userId);
    }

    // ── Batches ───────────────────────────────────────────────────────────────

    public function createBatch(array $data, int $userId): array
    {
        $this->enforcePlanLimit('batches');

        $id    = $this->batches->create($data + ['created_by' => $userId]);
        $uuid  = $this->db->fetchOne('SELECT uuid FROM batches WHERE id = ?', [$id]);
        $batch = $this->batches->findByUuid($uuid);

        // Record intake movement
        $this->db->insert('batch_movements', [
            'organization_id' => $this->tenant->organizationId(),
            'batch_id'        => $id,
            'type'            => 'intake',
            'quantity'        => $data['quantity'],
            'note'            => 'Initial intake',
            'created_by'      => $userId,
            'created_at'      => date('Y-m-d H:i:s'),
        ]);

        $this->audit->log('batch.created', 'batches', $id, null, $batch, $userId);

        return $batch;
    }

    public function updateBatch(string $uuid, array $data, int $userId): array
    {
        $before = $this->batches->findByUuid($uuid);
        $this->batches->update($uuid, $data);
        $after  = $this->batches->findByUuid($uuid);

        $this->audit->log('batch.updated', 'batches', (int)$after['id'], $before, $after, $userId);

        return $after;
    }

    public function disposeBatch(string $uuid, string $note, int $userId): void
    {
        $batch = $this->batches->findByUuid($uuid);

        $this->db->insert('batch_movements', [
            'organization_id' => $this->tenant->organizationId(),
            'batch_id'        => $batch['id'],
            'type'            => 'disposal',
            'quantity'        => -1 * (float) $batch['quantity_remaining'],
            'note'            => $note,
            'created_by'      => $userId,
            'created_at'      => date('Y-m-d H:i:s'),
        ]);

        $this->batches->update($uuid, [
            'status'             => 'disposed',
            'quantity_remaining' => 0,
        ]);

        $this->audit->log('batch.disposed', 'batches', (int)$batch['id'], $batch, null, $userId);
    }


    // ── Product detail helpers ─────────────────────────────────────────────────

    public function getBatchesForProduct(int $productId): array
    {
        return $this->db->fetchAllAssociative(
            "SELECT b.* FROM batches b
             WHERE b.product_id = ? AND b.organization_id = ?
             ORDER BY b.expiry_date ASC",
            [$productId, $this->tenant->organizationId()]
        );
    }

    // ── Quantity update / recount ─────────────────────────────────────────────
    /**
     * Positive qty = stock in; negative = stock out.
     * For 'adjustment' (recount), pass the absolute new amount as a positive
     * number — this method calculates the delta automatically.
     */
    public function recordMovement(string $uuid, string $type, float $qty, string $note, int $userId): void
    {
        $batch = $this->batches->findByUuid($uuid);
        if (! $batch) {
            throw new \App\Exceptions\NotFoundException("Batch not found: {$uuid}");
        }

        $current = (float) $batch['quantity_remaining'];

        // For adjustments, qty is the new absolute count; compute delta
        if ($type === 'adjustment') {
            $delta = $qty - $current;
        } else {
            // sale / disposal: qty is always positive, stored as negative movement
            $delta = -1 * abs($qty);
        }

        $newRemaining = max(0, $current + $delta);

        $this->db->insert('batch_movements', [
            'organization_id' => $this->tenant->organizationId(),
            'batch_id'        => (int) $batch['id'],
            'type'            => $type,
            'quantity'        => $delta,
            'note'            => $note ?: ucfirst($type) . ' by user',
            'created_by'      => $userId,
            'created_at'      => date('Y-m-d H:i:s'),
        ]);

        $newStatus = $newRemaining <= 0 ? 'depleted' : $batch['status'];
        $this->batches->update($uuid, [
            'quantity_remaining' => $newRemaining,
            'status'             => $newStatus,
        ]);

        $this->audit->log(
            'batch.quantity_updated',
            'batches',
            (int) $batch['id'],
            ['quantity_remaining' => $current],
            ['quantity_remaining' => $newRemaining, 'movement_type' => $type, 'delta' => $delta],
            $userId
        );
    }

    // ── Excel/CSV Import ──────────────────────────────────────────────────────

    /**
     * Queues an import job. Returns ['queued' => true, 'import_id' => int].
     * Processing is async — user gets a notification when done.
     *
     * Expected columns (case-insensitive):
     *   Product Name, SKU, Category, Batch Number, Quantity,
     *   Manufacture Date (YYYY-MM-DD), Expiry Date (YYYY-MM-DD), Supplier, Location, Notes
     */
    public function queueImport(string $filePath, string $fileType, int $userId): array
    {
        $importId = $this->createImportJob($filePath, $fileType, $userId);

        $this->queue->push(
            'App\\Jobs\\ProcessInventoryImportJob',
            ['import_id' => $importId, 'user_id' => $userId],
            'default'
        );

        return ['queued' => true, 'import_id' => $importId];
    }

    /**
     * Synchronous import for small files (< 100 rows).
     * Returns ['imported' => int, 'errors' => [...]]
     */
    public function importSync(string $filePath, string $fileType, int $userId): array
    {
        $rows   = $this->parseImportFile($filePath, $fileType);
        $result = ['imported' => 0, 'errors' => []];

        foreach ($rows as $i => $row) {
            $rowNum = $i + 2; // 1-indexed, skip header

            try {
                $this->processImportRow($row, $userId);
                $result['imported']++;
            } catch (\Throwable $e) {
                $result['errors'][] = "Row {$rowNum}: " . $e->getMessage();
            }
        }

        return $result;
    }

    private function parseImportFile(string $filePath, string $fileType): array
    {
        if (in_array(strtolower($fileType), ['csv', 'text/csv'])) {
            $csv = Reader::createFromPath($filePath, 'r');
            $csv->setHeaderOffset(0);
            return iterator_to_array($csv->getRecords());
        }

        // Excel
        $spreadsheet = IOFactory::load($filePath);
        $sheet       = $spreadsheet->getActiveSheet();
        $rows        = $sheet->toArray(null, true, true, true);
        $headers     = array_shift($rows);
        $headers     = array_map('strtolower', array_map('trim', $headers));

        return array_map(fn($row) => array_combine($headers, array_map('trim', $row)), $rows);
    }

    private function processImportRow(array $row, int $userId): void
    {
        $row = array_change_key_case($row, CASE_LOWER);

        $productName = trim($row['product name'] ?? $row['name'] ?? '');
        $expiryDate  = trim($row['expiry date'] ?? $row['expiry_date'] ?? '');

        if (! $productName || ! $expiryDate) {
            throw new \InvalidArgumentException("Product name and expiry date are required.");
        }

        // Validate date
        $d = \DateTimeImmutable::createFromFormat('Y-m-d', $expiryDate);
        if (! $d) {
            throw new \InvalidArgumentException("Invalid expiry date format '{$expiryDate}'. Use YYYY-MM-DD.");
        }

        // Find or create product by name+SKU
        $sku     = trim($row['sku'] ?? '');
        $product = $this->db->fetchAssociative(
            "SELECT id FROM products WHERE organization_id = ? AND name = ? AND deleted_at IS NULL LIMIT 1",
            [$this->tenant->organizationId(), $productName]
        );

        if (! $product) {
            $productId = $this->products->create([
                'name'        => $productName,
                'sku'         => $sku ?: null,
                'description' => null,
            ], $userId);
        } else {
            $productId = $product['id'];
        }

        $batchNumber = trim($row['batch number'] ?? $row['batch_number'] ?? '') ?: 'IMP-' . uniqid();
        $quantity    = (float) ($row['quantity'] ?? 1);

        $this->batches->create([
            'product_id'       => $productId,
            'batch_number'     => $batchNumber,
            'quantity'         => $quantity,
            'manufacture_date' => ! empty($row['manufacture date']) ? $row['manufacture date'] : null,
            'expiry_date'      => $expiryDate,
            'warehouse_location' => $row['location'] ?? null,
            'notes'            => $row['notes'] ?? null,
            'created_by'       => $userId,
        ]);
    }

    // ── Plan limits ───────────────────────────────────────────────────────────

    private function enforcePlanLimit(string $resource): void
    {
        $sub = $this->db->fetchAssociative(
            "SELECT s.*, p.max_products, p.max_batches
             FROM subscriptions s JOIN plans p ON p.id = s.plan_id
             WHERE s.organization_id = ? AND s.status IN ('active','trialing','grace')
             ORDER BY s.id DESC LIMIT 1",
            [$this->tenant->organizationId()]
        );

        if (! $sub) {
            return; // No subscription check for trial without a plan row
        }

        $limit = $sub["max_{$resource}"] ?? null;
        if ($limit === null) {
            return; // Unlimited
        }

        $count = $resource === 'products'
            ? $this->products->totalCount()
            : $this->db->fetchOne(
                'SELECT COUNT(*) FROM batches WHERE organization_id = ? AND status = \'active\' AND deleted_at IS NULL',
                [$this->tenant->organizationId()]
            );

        if ((int)$count >= (int)$limit) {
            throw new \App\Exceptions\PlanLimitExceededException(
                "Your plan allows a maximum of {$limit} {$resource}. Upgrade to add more."
            );
        }
    }

    private function createImportJob(string $filePath, string $fileType, int $userId): int
    {
        $this->db->insert('import_jobs', [
            'organization_id' => $this->tenant->organizationId(),
            'user_id'         => $userId,
            'file_path'       => $filePath,
            'file_type'       => $fileType,
            'status'          => 'pending',
            'created_at'      => date('Y-m-d H:i:s'),
        ]);
        return (int) $this->db->lastInsertId();
    }
}
