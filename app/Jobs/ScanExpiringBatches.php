<?php

declare(strict_types=1);

namespace App\Jobs;

use Doctrine\DBAL\Connection;
use App\Auth\TenantContext;
use Psr\Log\LoggerInterface;

/**
 * ScanExpiringBatches
 *
 * Cron-invoked job (daily) that:
 * - Refreshes expiry_status_cache for each tenant
 * - Loads active notification rules and matches batches due on each rule's days_before
 * - Queues notifications via channels (email -> notification_logs, in_app -> in_app_notifications)
 */
final class ScanExpiringBatches implements \App\Jobs\JobHandlerInterface
{
    public function __construct(
        private readonly \Doctrine\DBAL\Connection     $db,
        private readonly \App\Auth\TenantContext  $tenant,
        private readonly \Psr\Log\LoggerInterface $logger,
    ) {}

    public function handle(array $data): void
    {
        // Load all active organizations
        $orgs = $this->db->fetchAllAssociative("SELECT * FROM organizations WHERE status = 'active'");

        foreach ($orgs as $org) {
            try {
                // Set tenant context for repository helpers if needed by other classes
                $this->tenant->setForAdminAccess($org);

                $timezone = $org['timezone'] ?? 'UTC';

                // Load org notification settings (rules)
                $rules = $this->db->fetchAllAssociative(
                    "SELECT * FROM notification_rules WHERE organization_id = ? AND is_active = 1",
                    [(int)$org['id']]
                );

                if (empty($rules)) continue;

                // Refresh expiry status cache for this org using thresholds from settings or defaults
                $settings = json_decode($org['settings'] ?? '{}', true) ?: [];
                $thresholds = [
                    'critical' => $settings['expiry_thresholds']['critical'] ?? 7,
                    'near'     => $settings['expiry_thresholds']['near']     ?? 30,
                ];

                // Bulk update cache
                $this->db->executeStatement(
                    // Delegate to BatchRepository in other contexts; here do inline update
                    "UPDATE batches
                     SET expiry_status_cache = CASE
                        WHEN expiry_date < :today THEN 'expired'
                        WHEN expiry_date <= :critical_date THEN 'critical'
                        WHEN expiry_date <= :near_date THEN 'near'
                        ELSE 'safe' END,
                      updated_at = NOW()
                     WHERE organization_id = :org_id AND status = 'active' AND deleted_at IS NULL",
                    [
                        'today' => (new \DateTimeImmutable('now', new \DateTimeZone($timezone)))->format('Y-m-d'),
                        'critical_date' => (new \DateTimeImmutable('now', new \DateTimeZone($timezone)))->modify("+{$thresholds['critical']} days")->format('Y-m-d'),
                        'near_date' => (new \DateTimeImmutable('now', new \DateTimeZone($timezone)))->modify("+{$thresholds['near']} days")->format('Y-m-d'),
                        'org_id' => (int)$org['id'],
                    ]
                );

                // For each rule, find batches expiring exactly days_before from now
                foreach ($rules as $rule) {
                    $days = (int)$rule['days_before'];

                    $targetDate = (new \DateTimeImmutable('now', new \DateTimeZone($timezone)))->modify("+{$days} days")->format('Y-m-d');

                    $batches = $this->db->fetchAllAssociative(
                        "SELECT b.*, p.name AS product_name, p.sku AS product_sku
                         FROM batches b JOIN products p ON p.id = b.product_id
                         WHERE b.organization_id = ? AND b.expiry_date = ? AND b.status = 'active' AND b.deleted_at IS NULL",
                        [(int)$org['id'], $targetDate]
                    );

                    if (empty($batches)) continue;

                    $channels = json_decode($rule['channels'] ?? '[]', true) ?: [];
                    $recipients = json_decode($rule['recipients'] ?? '[]', true) ?: [];

                    foreach ($batches as $batch) {
                        foreach ($recipients as $recipient) {
                            // Resolve recipient to actual user(s). Supported formats: 'role:slug' or integer user id
                            $userIds = $this->resolveRecipients((string)$recipient, (int)$org['id']);

                            foreach ($userIds as $userId) {
                                foreach ($channels as $channel) {
                                    if ($channel === 'email') {
                                        // Queue email via notification_logs
                                        $subject = "Expiry notice: {$batch['product_name']} ({$batch['batch_number']})";
                                        $body = "Batch {$batch['batch_number']} of {$batch['product_name']} expires on {$batch['expiry_date']} (rule: {$rule['name']}).";
                                        // Insert into notification_logs with dedupe
                                        $this->db->insert('notification_logs', [
                                            'organization_id' => (int)$org['id'],
                                            'rule_id'         => $rule['id'],
                                            'batch_id'        => $batch['id'],
                                            'channel'         => 'email',
                                            'recipient'       => $this->userIdentifierForEmail((int)$userId),
                                            'subject'         => $subject,
                                            'body_digest'     => hash('sha256', $body),
                                            'status'          => 'queued',
                                            'dedupe_key'      => hash('sha256', $rule['id'] . '|' . $batch['id'] . '|' . $userId . '|email'),
                                            'created_at'      => date('Y-m-d H:i:s'),
                                        ]);
                                    }

                                    if ($channel === 'in_app') {
                                        // Create in-app notification and log
                                        $this->db->insert('in_app_notifications', [
                                            'organization_id' => (int)$org['id'],
                                            'user_id'         => (int)$userId,
                                            'type'            => 'batch.expiry',
                                            'title'           => "Expiry: {$batch['product_name']}",
                                            'message'         => "Batch {$batch['batch_number']} expires on {$batch['expiry_date']}",
                                            'data'            => json_encode(['batch_id' => $batch['id']]),
                                            'created_at'      => date('Y-m-d H:i:s'),
                                        ]);

                                        $this->db->insert('notification_logs', [
                                            'organization_id' => (int)$org['id'],
                                            'rule_id'         => $rule['id'],
                                            'batch_id'        => $batch['id'],
                                            'channel'         => 'in_app',
                                            'recipient'       => (string)$userId,
                                            'status'          => 'sent',
                                            'dedupe_key'      => hash('sha256', $rule['id'] . '|' . $batch['id'] . '|' . $userId . '|in_app'),
                                            'sent_at'         => date('Y-m-d H:i:s'),
                                            'created_at'      => date('Y-m-d H:i:s'),
                                        ]);
                                    }
                                }
                            }
                        }
                    }
                }

            } catch (\Throwable $e) {
                $this->logger->error('ScanExpiringBatches: error for org', ['org' => $org['id'], 'error' => $e->getMessage()]);
                // continue to next org
            }
        }
    }

    private function resolveRecipients(string $recipientSpec, int $orgId): array
    {
        if (str_starts_with($recipientSpec, 'role:')) {
            $roleSlug = substr($recipientSpec, 5);
            $rows = $this->db->fetchAllAssociative(
                "SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE u.organization_id = ? AND r.slug = ?",
                [$orgId, $roleSlug]
            );
            return array_map(fn($r) => (int)$r['id'], $rows ?: []);
        }

        if (is_numeric($recipientSpec)) {
            return [(int)$recipientSpec];
        }

        return [];
    }

    private function userIdentifierForEmail(int $userId): string
    {
        $email = $this->db->fetchOne('SELECT email FROM users WHERE id = ?', [$userId]);
        return (string) $email;
    }
}
