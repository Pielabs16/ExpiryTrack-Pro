<?php

declare(strict_types=1);

namespace App\Controllers\Web;

use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\ResponseInterface as Response;
use Doctrine\DBAL\Connection;
use App\Auth\RbacService;
use App\Support\Session;
use Twig\Environment as Twig;

final class NotificationController
{
    public function __construct(
        private readonly Connection    $db,
        private readonly RbacService   $rbac,
        private readonly Session       $session,
        private readonly Twig          $twig,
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

    private function orgId(Request $req): int
    {
        return (int) ($req->getAttribute('organization')['id'] ?? 0);
    }

    public function index(Request $req, Response $res): Response
    {
        return $this->feed($req, $res);
    }

    public function rules(Request $req, Response $res): Response
    {
        $rules = $this->db->fetchAllAssociative(
            'SELECT * FROM notification_rules WHERE organization_id = ? ORDER BY days_before DESC',
            [$this->orgId($req)]
        );

        $html = $this->twig->render('notifications/rules.twig', array_merge($this->baseContext($req), [
            'rules'         => $rules,
            'current_route' => 'notifications.rules',
        ]));
        $res->getBody()->write($html);
        return $res;
    }

    public function createRule(Request $req, Response $res): Response
    {
        $html = $this->twig->render('notifications/create.twig', array_merge($this->baseContext($req), [
            'current_route' => 'notifications.rules',
        ]));
        $res->getBody()->write($html);
        return $res;
    }

    public function storeRule(Request $req, Response $res): Response
    {
        $body = (array) $req->getParsedBody();
        $this->db->insert('notification_rules', [
            'organization_id' => $this->orgId($req),
            'name'            => $body['name'] ?? 'Rule',
            'days_before'     => (int) ($body['days_before'] ?? 0),
            'channels'        => json_encode($body['channels'] ?? ['in_app']),
            'recipients'      => json_encode($body['recipients'] ?? []),
            'scope'           => null,
            'is_active'       => isset($body['is_active']) ? (bool) $body['is_active'] : true,
            'created_at'      => date('Y-m-d H:i:s'),
            'updated_at'      => date('Y-m-d H:i:s'),
        ]);
        $this->session->flash('success', 'Notification rule created.');
        return $res->withHeader('Location', '/notifications/rules')->withStatus(302);
    }

    public function updateRule(Request $req, Response $res, array $args): Response
    {
        $body = (array) $req->getParsedBody();
        $id   = (int) $args['id'];
        $this->db->update('notification_rules', [
            'name'        => $body['name'] ?? 'Rule',
            'days_before' => (int) ($body['days_before'] ?? 0),
            'channels'    => json_encode($body['channels'] ?? ['in_app']),
            'recipients'  => json_encode($body['recipients'] ?? []),
            'is_active'   => isset($body['is_active']) ? (bool) $body['is_active'] : true,
            'updated_at'  => date('Y-m-d H:i:s'),
        ], ['id' => $id, 'organization_id' => $this->orgId($req)]);

        $this->session->flash('success', 'Notification rule updated.');
        return $res->withHeader('Location', '/notifications/rules')->withStatus(302);
    }

    public function deleteRule(Request $req, Response $res, array $args): Response
    {
        $id = (int) $args['id'];
        $this->db->executeStatement(
            'DELETE FROM notification_rules WHERE id = ? AND organization_id = ?',
            [$id, $this->orgId($req)]
        );
        $this->session->flash('success', 'Notification rule deleted.');
        return $res->withHeader('Location', '/notifications/rules')->withStatus(302);
    }

    public function logs(Request $req, Response $res): Response
    {
        $logs = $this->db->fetchAllAssociative(
            'SELECT * FROM notification_logs WHERE organization_id = ? ORDER BY created_at DESC LIMIT 200',
            [$this->orgId($req)]
        );
        $html = $this->twig->render('notifications/logs.twig', array_merge($this->baseContext($req), [
            'logs'          => $logs,
            'current_route' => 'notifications.logs',
        ]));
        $res->getBody()->write($html);
        return $res;
    }

    // ── In-app notification feed (the actual bell-icon list, not rule mgmt) ───

    public function feed(Request $req, Response $res): Response
    {
        $userId = (int) $req->getAttribute('user_id');
        $items = $this->db->fetchAllAssociative(
            'SELECT * FROM in_app_notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 50',
            [$userId]
        );
        $html = $this->twig->render('notifications/feed.twig', array_merge($this->baseContext($req), [
            'items'         => $items,
            'current_route' => 'notifications.index',
        ]));
        $res->getBody()->write($html);
        return $res;
    }

    public function markRead(Request $req, Response $res, array $args): Response
    {
        $userId = (int) $req->getAttribute('user_id');
        $id     = (int) $args['id'];
        $this->db->executeStatement(
            'UPDATE in_app_notifications SET read_at = NOW() WHERE id = ? AND user_id = ?',
            [$id, $userId]
        );
        $res->getBody()->write(json_encode(['ok' => true]));
        return $res->withHeader('Content-Type', 'application/json');
    }

    public function markAllRead(Request $req, Response $res): Response
    {
        $userId = (int) $req->getAttribute('user_id');
        $this->db->executeStatement(
            'UPDATE in_app_notifications SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL',
            [$userId]
        );
        $this->session->flash('success', 'All notifications marked as read.');
        return $res->withHeader('Location', '/notifications')->withStatus(302);
    }
}
