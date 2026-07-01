<?php

declare(strict_types=1);

namespace App\Notifications\Channels;

use App\Notifications\NotificationChannel;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

final class InAppChannel implements NotificationChannel
{
    public function __construct(
        private readonly \Doctrine\DBAL\Connection $db,
        private readonly \Psr\Log\LoggerInterface $logger,
    ) {}

    public function send(array $payload): array
    {
        $orgId   = (int) ($payload['organization_id'] ?? 0);
        $userId  = (int) ($payload['user_id'] ?? 0);
        $type    = $payload['type'] ?? 'batch.expiry';
        $title   = $payload['title'] ?? '';
        $message = $payload['message'] ?? '';
        $data    = $payload['data'] ?? null;

        try {
            $this->db->insert('in_app_notifications', [
                'organization_id' => $orgId,
                'user_id'         => $userId,
                'type'            => $type,
                'title'           => $title,
                'message'         => $message,
                'data'            => $data === null ? null : json_encode($data),
                'created_at'      => date('Y-m-d H:i:s'),
            ]);

            // Also record in notification_logs for audit
            $this->db->insert('notification_logs', [
                'organization_id' => $orgId,
                'rule_id'         => $payload['rule_id'] ?? null,
                'batch_id'        => $payload['batch_id'] ?? null,
                'channel'         => 'in_app',
                'recipient'       => (string)$userId,
                'status'          => 'sent',
                'dedupe_key'      => hash('sha256', (string)($payload['rule_id'] ?? '') . '|' . (string)($payload['batch_id'] ?? '') . '|' . (string)$userId),
                'sent_at'         => date('Y-m-d H:i:s'),
                'created_at'      => date('Y-m-d H:i:s'),
            ]);

            return ['status' => 'sent'];
        } catch (\Throwable $e) {
            $this->logger->error('InAppChannel: failed to create notification', ['error' => $e->getMessage()]);
            return ['status' => 'failed', 'error' => $e->getMessage()];
        }
    }
}
