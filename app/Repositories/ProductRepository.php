<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Auth\TenantContext;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

final class ProductRepository extends TenantAwareRepository
{
    public function __construct(Connection $db, TenantContext $tenant)
    {
        parent::__construct($db, $tenant);
    }

    public function findByUuid(string $uuid): array
    {
        return $this->assertTenantOwnership('products', $uuid);
    }

    public function list(array $filters = [], int $page = 1, int $perPage = 25): array
    {
        $qb = $this->tenantQuery('products', 'p')
            ->select('p.*, c.name AS category_name, b.name AS brand_name,
                      (SELECT COUNT(*) FROM batches bt WHERE bt.product_id = p.id
                       AND bt.status = \'active\' AND bt.deleted_at IS NULL) AS batch_count')
            ->leftJoin('p', 'categories', 'c', 'c.id = p.category_id')
            ->leftJoin('p', 'brands',     'b', 'b.id = p.brand_id')
            ->andWhere('p.deleted_at IS NULL')
            ->orderBy('p.name', 'ASC');

        if (! empty($filters['status'])) {
            $qb->andWhere('p.status = :status')->setParameter('status', $filters['status']);
        }
        if (! empty($filters['category_id'])) {
            $qb->andWhere('p.category_id = :cat')->setParameter('cat', (int)$filters['category_id']);
        }
        if (! empty($filters['brand_id'])) {
            $qb->andWhere('p.brand_id = :brand')->setParameter('brand', (int)$filters['brand_id']);
        }
        if (! empty($filters['supplier_id'])) {
            $qb->andWhere('p.supplier_id = :supplier')->setParameter('supplier', (int)$filters['supplier_id']);
        }
        if (! empty($filters['search'])) {
            $qb->andWhere('(p.name LIKE :s OR p.sku LIKE :s OR p.barcode LIKE :s OR p.internal_code LIKE :s)')
               ->setParameter('s', '%' . $filters['search'] . '%');
        }

        return $this->paginate($qb, $page, $perPage);
    }

    public function create(array $data, int $createdBy): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->insert('products', [
            'organization_id' => $this->orgId(),
            'uuid'            => Uuid::uuid4()->toString(),
            'category_id'     => $data['category_id']   ?? null,
            'brand_id'        => $data['brand_id']       ?? null,
            'supplier_id'     => $data['supplier_id']    ?? null,
            'name'            => $data['name'],
            'sku'             => ! empty($data['sku'])   ? $data['sku']    : null,
            'internal_code'   => ! empty($data['internal_code']) ? $data['internal_code'] : null,
            'barcode'         => ! empty($data['barcode'])       ? $data['barcode']       : null,
            'unit_of_measure' => $data['unit_of_measure'] ?? 'unit',
            'description'     => $data['description']    ?? null,
            'status'          => 'active',
            'created_by'      => $createdBy,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function update(string $uuid, array $data): void
    {
        $product = $this->assertTenantOwnership('products', $uuid);

        $updateData = array_filter([
            'category_id'     => $data['category_id']    ?? null,
            'brand_id'        => $data['brand_id']        ?? null,
            'supplier_id'     => $data['supplier_id']     ?? null,
            'name'            => $data['name']            ?? null,
            'sku'             => $data['sku']             ?? null,
            'internal_code'   => $data['internal_code']  ?? null,
            'barcode'         => $data['barcode']         ?? null,
            'unit_of_measure' => $data['unit_of_measure'] ?? null,
            'description'     => $data['description']    ?? null,
            'updated_at'      => date('Y-m-d H:i:s'),
        ], fn($v) => $v !== null);

        $this->db->update('products', $updateData, [
            'id'              => $product['id'],
            'organization_id' => $this->orgId(),
        ]);
    }

    public function archive(string $uuid): void
    {
        $product = $this->assertTenantOwnership('products', $uuid);
        $this->db->update('products',
            ['status' => 'archived', 'updated_at' => date('Y-m-d H:i:s')],
            ['id' => $product['id'], 'organization_id' => $this->orgId()]
        );
    }

    public function getCategories(): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT * FROM categories WHERE organization_id = ? ORDER BY name',
            [$this->orgId()]
        );
    }

    public function getBrands(): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT * FROM brands WHERE organization_id = ? ORDER BY name',
            [$this->orgId()]
        );
    }

    public function getSuppliers(): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT * FROM suppliers WHERE organization_id = ? ORDER BY name',
            [$this->orgId()]
        );
    }

    public function totalCount(string $status = 'active'): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM products WHERE organization_id = ? AND status = ? AND deleted_at IS NULL',
            [$this->orgId(), $status]
        );
    }
}
