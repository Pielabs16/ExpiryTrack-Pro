<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use Doctrine\DBAL\Connection;
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Twig\Environment as Twig;
use App\Support\Session;
use Ramsey\Uuid\Uuid;

final class AdminMasterDataController
{
    public function __construct(
        private readonly Connection $db,
        private readonly Twig $twig,
        private readonly Session $session,
    ) {}

    public function index(Request $request, Response $response, array $args): Response
    {
        $type = strtolower((string) ($args['type'] ?? ''));
        if (! in_array($type, ['categories', 'brands', 'suppliers'], true)) {
            return $response->withStatus(404);
        }

        $orgId = $this->platformOrganizationId();
        $records = $this->db->fetchAllAssociative(
            $this->selectSql($type),
            [$orgId]
        );

        $editId = (int) ($request->getQueryParams()['edit_id'] ?? 0);
        $edit = $editId > 0 ? $this->db->fetchAssociative(
            $this->selectOneSql($type),
            [$editId, $orgId]
        ) : null;

        $html = $this->twig->render('admin/master_data.twig', [
            'admin' => $request->getAttribute('admin_user'),
            'type' => $type,
            'records' => $records,
            'edit' => $edit,
            'csrf_token' => $this->session->getCsrfToken(),
            'flash' => $this->session->pullFlash(),
        ]);

        $response->getBody()->write($html);
        return $response;
    }

    public function store(Request $request, Response $response, array $args): Response
    {
        $type = strtolower((string) ($args['type'] ?? ''));
        $body = (array) $request->getParsedBody();
        $name = trim((string) ($body['name'] ?? ''));

        if ($name === '') {
            $this->session->flash('error', 'Name is required.');
            return $response->withHeader('Location', $this->redirectUrl($type))->withStatus(302);
        }

        $orgId = $this->platformOrganizationId();
        if ($type === 'suppliers') {
            $this->db->insert('suppliers', [
                'organization_id' => $orgId,
                'uuid' => Uuid::uuid4()->toString(),
                'name' => $name,
                'contact_name' => trim((string) ($body['contact_name'] ?? '')) ?: null,
                'phone' => trim((string) ($body['phone'] ?? '')) ?: null,
                'email' => trim((string) ($body['email'] ?? '')) ?: null,
                'address' => trim((string) ($body['address'] ?? '')) ?: null,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } elseif ($type === 'categories') {
            $this->db->insert('categories', [
                'organization_id' => $orgId,
                'name' => $name,
                'parent_id' => null,
            ]);
        } elseif ($type === 'brands') {
            $this->db->insert('brands', [
                'organization_id' => $orgId,
                'name' => $name,
            ]);
        }

        $this->session->flash('success', ucfirst($type) . ' created.');
        return $response->withHeader('Location', $this->redirectUrl($type))->withStatus(302);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $type = strtolower((string) ($args['type'] ?? ''));
        $id = (int) ($args['id'] ?? 0);
        $body = (array) $request->getParsedBody();
        $name = trim((string) ($body['name'] ?? ''));

        if ($id <= 0 || $name === '') {
            $this->session->flash('error', 'Valid name is required.');
            return $response->withHeader('Location', $this->redirectUrl($type))->withStatus(302);
        }

        $orgId = $this->platformOrganizationId();
        if ($type === 'suppliers') {
            $this->db->update('suppliers', [
                'name' => $name,
                'contact_name' => trim((string) ($body['contact_name'] ?? '')) ?: null,
                'phone' => trim((string) ($body['phone'] ?? '')) ?: null,
                'email' => trim((string) ($body['email'] ?? '')) ?: null,
                'address' => trim((string) ($body['address'] ?? '')) ?: null,
            ], ['id' => $id, 'organization_id' => $orgId]);
        } elseif ($type === 'categories') {
            $this->db->update('categories', ['name' => $name], ['id' => $id, 'organization_id' => $orgId]);
        } elseif ($type === 'brands') {
            $this->db->update('brands', ['name' => $name], ['id' => $id, 'organization_id' => $orgId]);
        }

        $this->session->flash('success', ucfirst($type) . ' updated.');
        return $response->withHeader('Location', $this->redirectUrl($type))->withStatus(302);
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $type = strtolower((string) ($args['type'] ?? ''));
        $id = (int) ($args['id'] ?? 0);
        $orgId = $this->platformOrganizationId();

        if ($id > 0) {
            $this->db->delete($this->tableName($type), ['id' => $id, 'organization_id' => $orgId]);
            $this->session->flash('success', ucfirst($type) . ' deleted.');
        }

        return $response->withHeader('Location', $this->redirectUrl($type))->withStatus(302);
    }

    private function platformOrganizationId(): int
    {
        $org = $this->db->fetchAssociative("SELECT id FROM organizations WHERE slug = 'platform' LIMIT 1");
        return (int) ($org['id'] ?? 0);
    }

    private function tableName(string $type): string
    {
        return match ($type) {
            'categories' => 'categories',
            'brands' => 'brands',
            'suppliers' => 'suppliers',
            default => 'categories',
        };
    }

    private function selectSql(string $type): string
    {
        return match ($type) {
            'categories' => 'SELECT id, name, parent_id FROM categories WHERE organization_id = ? ORDER BY name',
            'brands' => 'SELECT id, name FROM brands WHERE organization_id = ? ORDER BY name',
            'suppliers' => 'SELECT id, name, contact_name, phone, email, address FROM suppliers WHERE organization_id = ? ORDER BY name',
            default => 'SELECT id, name FROM categories WHERE organization_id = ? ORDER BY name',
        };
    }

    private function selectOneSql(string $type): string
    {
        return match ($type) {
            'categories' => 'SELECT id, name FROM categories WHERE id = ? AND organization_id = ? LIMIT 1',
            'brands' => 'SELECT id, name FROM brands WHERE id = ? AND organization_id = ? LIMIT 1',
            'suppliers' => 'SELECT id, name, contact_name, phone, email, address FROM suppliers WHERE id = ? AND organization_id = ? LIMIT 1',
            default => 'SELECT id, name FROM categories WHERE id = ? AND organization_id = ? LIMIT 1',
        };
    }

    private function redirectUrl(string $type): string
    {
        return '/admin/master-data/' . $type;
    }
}
