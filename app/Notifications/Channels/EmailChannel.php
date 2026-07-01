<?php

declare(strict_types=1);

namespace App\Notifications\Channels;

use App\Notifications\NotificationChannel;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

final class EmailChannel implements NotificationChannel
{
    public function __construct(
        private readonly \Doctrine\DBAL\Connection $db,
        private readonly \Psr\Log\LoggerInterface $logger,
    ) {}

    public function send(array $payload): array
    {
        $orgId   = (int) ($payload['organization_id'] ?? 0);
        $ruleId  = $payload['rule_id'] ?? null;
        $batchId = $payload['batch_id'] ?? null;
        $recipient = $payload['recipient'] ?? '';
        $subject = $payload['subject'] ?? null;
        $body    = $payload['body'] ?? '';

        $bodyDigest = hash('sha256', $body);
        $dedupeKey  = hash('sha256', (string)($ruleId ?? '') . '|' . (string)($batchId ?? '') . '|' . $recipient . '|' . ($subject ?? '') );

        try {
            $this->db->insert('notification_logs', [
                'organization_id' => $orgId,
                'rule_id'         => $ruleId,
                'batch_id'        => $batchId,
                'channel'         => 'email',
                'recipient'       => $recipient,
                'subject'         => $subject,
                'body_digest'     => $bodyDigest,
                'status'          => 'queued',
                'dedupe_key'      => $dedupeKey,
                'created_at'      => date('Y-m-d H:i:s'),
            ]);

            return ['status' => 'queued'];
        } catch (\Throwable $e) {
            $this->logger->error('EmailChannel: failed to queue notification', ['error' => $e->getMessage()]);
            return ['status' => 'failed', 'error' => $e->getMessage()];
        }
    }
}
