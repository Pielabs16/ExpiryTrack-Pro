<?php

declare(strict_types=1);

namespace App\Controllers\Web;

use App\Services\InventoryService;
use App\Repositories\ProductRepository;
use App\Auth\{RbacService, TenantContext};
use App\Exceptions\{PlanLimitExceededException, NotFoundException};
use App\Support\Session;
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Twig\Environment as Twig;

final class ProductController
{
    public function __construct(
        private readonly ProductRepository $repo,
        private readonly InventoryService  $service,
        private readonly RbacService       $rbac,
        private readonly TenantContext     $tenant,
        private readonly Session           $session,
        private readonly Twig              $twig,
    ) {}

    /**
     * Common context every view in this controller needs, since they all
     * extend layouts/app.twig (sidebar + header require these keys).
     */
    private function baseContext(Request $req): array
    {
        return [
            'current_user'         => $req->getAttribute('user'),
            'current_org'          => $req->getAttribute('organization'),
            'csrf_token'           => $this->session->getCsrfToken(),
            'flash'                => $this->session->pullFlash(),
            'nav_permissions'      => $req->getAttribute('nav_permissions', []),
            'unread_notifications' => 0,
        ];
    }

    public function index(Request $req, Response $res): Response
    {
        $params  = $req->getQueryParams();
        $filters = array_intersect_key($params, array_flip(['status', 'category_id', 'brand_id', 'supplier_id', 'search']));

        $result     = $this->repo->list($filters, (int) ($params['page'] ?? 1));
        $categories = $this->repo->getCategories();
        $brands     = $this->repo->getBrands();
        $suppliers  = $this->repo->getSuppliers();

        $html = $this->twig->render('products/index.twig', array_merge($this->baseContext($req), [
            'products'      => $result['data'],
            'pagination'    => $result,
            'categories'    => $categories,
            'brands'        => $brands,
            'suppliers'     => $suppliers,
            'filters'       => $filters,
            'can_create'    => $this->rbac->can((int) $req->getAttribute('user_id'), 'products.create'),
            'current_route' => 'products.index',
        ]));
        $res->getBody()->write($html);
        return $res;
    }

    public function create(Request $req, Response $res): Response
    {
        $this->requirePermission($req, 'products.create', $res);

        $html = $this->twig->render('products/create.twig', array_merge($this->baseContext($req), [
            'categories'    => $this->repo->getCategories(),
            'brands'        => $this->repo->getBrands(),
            'suppliers'     => $this->repo->getSuppliers(),
            'current_route' => 'products.create',
        ]));
        $res->getBody()->write($html);
        return $res;
    }

    public function store(Request $req, Response $res): Response
    {
        $this->requirePermission($req, 'products.create', $res);

        $body   = (array) $req->getParsedBody();
        $errors = $this->validateProduct($body);

        if ($errors) {
            $this->session->flash('error', implode(' ', $errors));
            return $res->withHeader('Location', '/products/create')->withStatus(302);
        }

        try {
            $product = $this->service->createProduct($body, (int) $req->getAttribute('user_id'));
            $this->session->flash('success', "Product \"{$product['name']}\" created successfully.");
            return $res->withHeader('Location', '/products/' . $product['uuid'])->withStatus(302);
        } catch (PlanLimitExceededException $e) {
            $this->session->flash('error', $e->getMessage());
            return $res->withHeader('Location', '/products/create')->withStatus(302);
        }
    }

    public function show(Request $req, Response $res, array $args): Response
    {
        try {
            $product = $this->repo->findByUuid($args['uuid']);
        } catch (NotFoundException) {
            $res->getBody()->write('Product not found');
            return $res->withStatus(404);
        }

        $batches = $this->service->getBatchesForProduct((int) $product['id']);

        $html = $this->twig->render('products/show.twig', array_merge($this->baseContext($req), [
            'product'       => $product,
            'batches'       => $batches,
            'can_edit'      => $this->rbac->can((int) $req->getAttribute('user_id'), 'products.edit'),
            'current_route' => 'products.index',
        ]));
        $res->getBody()->write($html);
        return $res;
    }

    public function edit(Request $req, Response $res, array $args): Response
    {
        $this->requirePermission($req, 'products.edit', $res);
        $product = $this->repo->findByUuid($args['uuid']);

        $html = $this->twig->render('products/edit.twig', array_merge($this->baseContext($req), [
            'product'       => $product,
            'categories'    => $this->repo->getCategories(),
            'brands'        => $this->repo->getBrands(),
            'suppliers'     => $this->repo->getSuppliers(),
            'current_route' => 'products.index',
        ]));
        $res->getBody()->write($html);
        return $res;
    }

    public function update(Request $req, Response $res, array $args): Response
    {
        $this->requirePermission($req, 'products.edit', $res);
        $body   = (array) $req->getParsedBody();
        $errors = $this->validateProduct($body);

        if ($errors) {
            $this->session->flash('error', implode(' ', $errors));
            return $res->withHeader('Location', "/products/{$args['uuid']}/edit")->withStatus(302);
        }

        $product = $this->service->updateProduct($args['uuid'], $body, (int) $req->getAttribute('user_id'));
        $this->session->flash('success', 'Product updated.');
        return $res->withHeader('Location', '/products/' . $product['uuid'])->withStatus(302);
    }

    public function archive(Request $req, Response $res, array $args): Response
    {
        $this->requirePermission($req, 'products.delete', $res);
        $this->service->archiveProduct($args['uuid'], (int) $req->getAttribute('user_id'));
        $this->session->flash('success', 'Product archived.');
        return $res->withHeader('Location', '/products')->withStatus(302);
    }

    public function importForm(Request $req, Response $res): Response
    {
        $html = $this->twig->render('products/import.twig', array_merge($this->baseContext($req), [
            'current_route' => 'products.index',
        ]));
        $res->getBody()->write($html);
        return $res;
    }

    public function import(Request $req, Response $res): Response
    {
        $this->requirePermission($req, 'products.create', $res);

        $uploadedFiles = $req->getUploadedFiles();
        $file          = $uploadedFiles['import_file'] ?? null;

        if (! $file || $file->getError() !== UPLOAD_ERR_OK) {
            $this->session->flash('error', 'Please select a valid file.');
            return $res->withHeader('Location', '/products/import/form')->withStatus(302);
        }

        $ext     = strtolower(pathinfo($file->getClientFilename(), PATHINFO_EXTENSION));
        $allowed = ['csv', 'xlsx', 'xls'];
        if (! in_array($ext, $allowed)) {
            $this->session->flash('error', 'Only CSV and Excel files are allowed.');
            return $res->withHeader('Location', '/products/import/form')->withStatus(302);
        }

        $storagePath = BASE_PATH . '/storage/imports/' . uniqid('import_') . '.' . $ext;
        $file->moveTo($storagePath);

        $result = $this->service->importSync($storagePath, $ext, (int) $req->getAttribute('user_id'));

        @unlink($storagePath);

        $msg = "Imported {$result['imported']} rows.";
        if ($result['errors']) {
            $msg .= ' Errors: ' . implode(' | ', array_slice($result['errors'], 0, 5));
            $this->session->flash('error', $msg);
        } else {
            $this->session->flash('success', $msg);
        }

        return $res->withHeader('Location', '/products')->withStatus(302);
    }

    public function export(Request $req, Response $res): Response
    {
        $products = $this->repo->list([], 1, 10000)['data'];

        $csv = "Product Name,SKU,Internal Code,Barcode,Category,Brand,Unit,Status\n";
        foreach ($products as $p) {
            $csv .= implode(',', array_map(
                fn($v) => '"' . str_replace('"', '""', (string) $v) . '"',
                [$p['name'], $p['sku'], $p['internal_code'], $p['barcode'],
                 $p['category_name'], $p['brand_name'], $p['unit_of_measure'], $p['status']]
            )) . "\n";
        }

        $res->getBody()->write($csv);
        return $res
            ->withHeader('Content-Type', 'text/csv')
            ->withHeader('Content-Disposition', 'attachment; filename="products-' . date('Y-m-d') . '.csv"');
    }

    private function validateProduct(array $data): array
    {
        $errors = [];
        if (empty(trim($data['name'] ?? ''))) $errors[] = 'Product name is required.';
        return $errors;
    }

    private function requirePermission(Request $req, string $permission, Response $res): void
    {
        if (! $this->rbac->can((int) $req->getAttribute('user_id'), $permission)) {
            throw new \App\Exceptions\NotFoundException('Forbidden');
        }
    }
}
