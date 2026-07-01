<?php

declare(strict_types=1);

namespace App\Controllers\Web;

use App\Services\InventoryService;
use App\Repositories\{BatchRepository, ProductRepository};
use App\Auth\RbacService;
use App\Exceptions\{PlanLimitExceededException, NotFoundException};
use App\Support\Session;
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Twig\Environment as Twig;

final class BatchController
{
    public function __construct(
        private readonly BatchRepository   $repo,
        private readonly ProductRepository $products,
        private readonly InventoryService  $service,
        private readonly RbacService       $rbac,
        private readonly Session           $session,
        private readonly Twig              $twig,
    ) {}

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
        $filters = array_intersect_key($params, array_flip(['status', 'expiry_status', 'product_id', 'search']));

        $result = $this->repo->list($filters, (int) ($params['page'] ?? 1));

        $html = $this->twig->render('batches/index.twig', array_merge($this->baseContext($req), [
            'batches'       => $result['data'],
            'pagination'    => $result,
            'filters'       => $filters,
            'status_counts' => $this->repo->expiryStatusCounts(),
            'can_create'    => $this->rbac->can((int) $req->getAttribute('user_id'), 'batches.create'),
            'current_route' => 'batches.index',
        ]));
        $res->getBody()->write($html);
        return $res;
    }

    public function create(Request $req, Response $res): Response
    {
        $html = $this->twig->render('batches/create.twig', array_merge($this->baseContext($req), [
            'products'      => $this->products->list([], 1, 1000)['data'],
            'suppliers'     => $this->products->getSuppliers(),
            'current_route' => 'batches.index',
        ]));
        $res->getBody()->write($html);
        return $res;
    }

    public function store(Request $req, Response $res): Response
    {
        $body   = (array) $req->getParsedBody();
        $errors = $this->validateBatch($body);

        if ($errors) {
            $this->session->flash('error', implode(' ', $errors));
            return $res->withHeader('Location', '/batches/create')->withStatus(302);
        }

        try {
            $batch = $this->service->createBatch($body, (int) $req->getAttribute('user_id'));
            $this->session->flash('success', "Batch #{$batch['batch_number']} registered successfully.");
            return $res->withHeader('Location', '/batches/' . $batch['uuid'])->withStatus(302);
        } catch (PlanLimitExceededException $e) {
            $this->session->flash('error', $e->getMessage());
            return $res->withHeader('Location', '/batches/create')->withStatus(302);
        }
    }

    public function show(Request $req, Response $res, array $args): Response
    {
        try {
            $batch = $this->repo->findByUuid($args['uuid']);
        } catch (NotFoundException) {
            $res->getBody()->write('Batch not found');
            return $res->withStatus(404);
        }

        $movements = $this->repo->getMovements((int) $batch['id']);

        $html = $this->twig->render('batches/show.twig', array_merge($this->baseContext($req), [
            'batch'         => $batch,
            'movements'     => $movements,
            'can_edit'      => $this->rbac->can((int) $req->getAttribute('user_id'), 'batches.edit'),
            'current_route' => 'batches.index',
        ]));
        $res->getBody()->write($html);
        return $res;
    }

    public function edit(Request $req, Response $res, array $args): Response
    {
        $batch = $this->repo->findByUuid($args['uuid']);

        $html = $this->twig->render('batches/edit.twig', array_merge($this->baseContext($req), [
            'batch'         => $batch,
            'products'      => $this->products->list([], 1, 1000)['data'],
            'suppliers'     => $this->products->getSuppliers(),
            'current_route' => 'batches.index',
        ]));
        $res->getBody()->write($html);
        return $res;
    }

    public function update(Request $req, Response $res, array $args): Response
    {
        $body   = (array) $req->getParsedBody();
        $errors = $this->validateBatch($body);

        if ($errors) {
            $this->session->flash('error', implode(' ', $errors));
            return $res->withHeader('Location', "/batches/{$args['uuid']}/edit")->withStatus(302);
        }

        $batch = $this->service->updateBatch($args['uuid'], $body, (int) $req->getAttribute('user_id'));
        $this->session->flash('success', 'Batch updated.');
        return $res->withHeader('Location', '/batches/' . $batch['uuid'])->withStatus(302);
    }

    public function dispose(Request $req, Response $res, array $args): Response
    {
        $body = (array) $req->getParsedBody();
        $this->service->disposeBatch(
            $args['uuid'],
            $body['note'] ?? 'Disposed',
            (int) $req->getAttribute('user_id')
        );
        $this->session->flash('success', 'Batch marked as disposed.');
        return $res->withHeader('Location', '/batches')->withStatus(302);
    }

    public function expiring(Request $req, Response $res): Response
    {
        $result = $this->repo->list(['expiry_status' => 'critical'], 1, 100);
        $near   = $this->repo->list(['expiry_status' => 'near'],     1, 100);

        $html = $this->twig->render('batches/expiring.twig', array_merge($this->baseContext($req), [
            'critical'      => $result['data'],
            'near'          => $near['data'],
            'current_route' => 'batches.expiring',
        ]));
        $res->getBody()->write($html);
        return $res;
    }

    public function expired(Request $req, Response $res): Response
    {
        $result = $this->repo->list(['expiry_status' => 'expired'], 1, (int) ($req->getQueryParams()['per_page'] ?? 50));

        $html = $this->twig->render('batches/expired.twig', array_merge($this->baseContext($req), [
            'batches'       => $result['data'],
            'pagination'    => $result,
            'current_route' => 'batches.index',
        ]));
        $res->getBody()->write($html);
        return $res;
    }

    // ── Quantity update / recount ─────────────────────────────────────────────

    public function updateQuantity(Request $req, Response $res, array $args): Response
    {
        $user = $req->getAttribute('user');
        $body = (array) $req->getParsedBody();
        $uuid = $args['uuid'];
        $type = in_array($body['type'] ?? '', ['adjustment', 'sale', 'disposal']) ? $body['type'] : 'adjustment';
        $qty  = (float) ($body['quantity'] ?? 0);
        $note = trim((string) ($body['note'] ?? ''));

        if ($qty === 0.0) {
            $this->session->flash('error', 'Quantity cannot be zero.');
            return $res->withHeader('Location', "/batches/{$uuid}")->withStatus(302);
        }

        $this->service->recordMovement($uuid, $type, $qty, $note, (int) $user['id']);
        $this->session->flash('success', 'Quantity updated and movement recorded.');
        return $res->withHeader('Location', "/batches/{$uuid}")->withStatus(302);
    }

    private function validateBatch(array $data): array
    {
        $errors = [];
        if (empty($data['product_id']))   $errors[] = 'Product is required.';
        if (empty($data['batch_number'])) $errors[] = 'Batch number is required.';
        if (empty($data['quantity']) || (float) $data['quantity'] <= 0) $errors[] = 'Quantity must be greater than 0.';
        if (empty($data['expiry_date']))  $errors[] = 'Expiry date is required.';
        if (! empty($data['expiry_date'])) {
            $d = \DateTimeImmutable::createFromFormat('Y-m-d', $data['expiry_date']);
            if (! $d) $errors[] = 'Expiry date must be in YYYY-MM-DD format.';
        }
        return $errors;
    }
}
