<?php declare(strict_types=1);
namespace App\Controllers\Admin;

use Doctrine\DBAL\Connection;
use Psr\Http\Message\{ResponseInterface as Response, ServerRequestInterface as Request};
use Twig\Environment as Twig;
use App\Support\Session;

final class AdminPlanController
{
    public function __construct(
        private readonly Connection $db,
        private readonly Twig       $twig,
        private readonly Session    $session,
    ) {}

    public function index(Request $request, Response $response): Response
    {
        $plans = $this->db->fetchAllAssociative(
            "SELECT p.*, (SELECT COUNT(*) FROM subscriptions s WHERE s.plan_id = p.id AND s.status IN ('active','trialing')) AS active_subs
             FROM plans p ORDER BY p.sort_order ASC"
        );
        $html = $this->twig->render('admin/plans.twig', [
            'admin' => $request->getAttribute('admin_user'), 'plans' => $plans,
            'csrf_token' => $this->session->getCsrfToken(), 'flash' => $this->session->pullFlash(),
        ]);
        $response->getBody()->write($html);
        return $response;
    }

    public function store(Request $request, Response $response): Response
    {
        $body = (array)$request->getParsedBody();
        $features = array_filter(array_map('trim', explode("\n", $body['features'] ?? '')));
        $this->db->insert('plans', [
            'name'                       => trim($body['name'] ?? ''),
            'slug'                       => strtolower(preg_replace('/\s+/', '_', trim($body['name'] ?? ''))),
            'description'                => trim($body['description'] ?? ''),
            'price_monthly'              => (float)($body['price_monthly'] ?? 0),
            'price_annual'               => (float)($body['price_annual'] ?? 0),
            'currency'                   => 'UGX',
            'max_users'                  => ($body['max_users'] ?? '') !== '' ? (int)$body['max_users'] : null,
            'max_products'               => ($body['max_products'] ?? '') !== '' ? (int)$body['max_products'] : null,
            'max_batches'                => ($body['max_batches'] ?? '') !== '' ? (int)$body['max_batches'] : null,
            'max_branches'               => ($body['max_branches'] ?? '') !== '' ? (int)$body['max_branches'] : null,
            'notification_limit_per_month'=> ($body['notification_limit'] ?? '') !== '' ? (int)$body['notification_limit'] : null,
            'features'                   => json_encode(array_values($features)),
            'is_active'                  => (int)(bool)($body['is_active'] ?? 0),
            'sort_order'                 => (int)($body['sort_order'] ?? 0),
            'created_at'                 => date('Y-m-d H:i:s'),
            'updated_at'                 => date('Y-m-d H:i:s'),
        ]);
        $this->session->flash('success', 'Plan created.');
        return $response->withHeader('Location', '/admin/plans')->withStatus(302);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $body = (array)$request->getParsedBody();
        $id   = (int)$args['id'];
        $features = array_filter(array_map('trim', explode("\n", $body['features'] ?? '')));
        $this->db->update('plans', [
            'name'                        => trim($body['name'] ?? ''),
            'description'                 => trim($body['description'] ?? ''),
            'price_monthly'               => (float)($body['price_monthly'] ?? 0),
            'price_annual'                => (float)($body['price_annual'] ?? 0),
            'max_users'                   => ($body['max_users'] ?? '') !== '' ? (int)$body['max_users'] : null,
            'max_products'                => ($body['max_products'] ?? '') !== '' ? (int)$body['max_products'] : null,
            'max_batches'                 => ($body['max_batches'] ?? '') !== '' ? (int)$body['max_batches'] : null,
            'max_branches'                => ($body['max_branches'] ?? '') !== '' ? (int)$body['max_branches'] : null,
            'notification_limit_per_month'=> ($body['notification_limit'] ?? '') !== '' ? (int)$body['notification_limit'] : null,
            'features'                    => json_encode(array_values($features)),
            'is_active'                   => (int)(bool)($body['is_active'] ?? 0),
            'sort_order'                  => (int)($body['sort_order'] ?? 0),
            'updated_at'                  => date('Y-m-d H:i:s'),
        ], ['id' => $id]);
        $this->session->flash('success', 'Plan updated.');
        return $response->withHeader('Location', '/admin/plans')->withStatus(302);
    }
}
