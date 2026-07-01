<?php

declare(strict_types=1);

namespace App\Jobs;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

final class SendQueuedNotifications implements JobHandlerInterface
{
    public function __construct(
        private readonly Connection $db,
        private readonly \App\Support\Config $config,
        private readonly LoggerInterface $logger,
    ) {}

    public function handle(array $data): void
    {
        // Fetch queued email notification logs
        $rows = $this->db->fetchAllAssociative(
            "SELECT * FROM notification_logs WHERE status = 'queued' AND channel = 'email' ORDER BY created_at ASC LIMIT 50"
        );

        foreach ($rows as $row) {
            try {
                $recipient = $row['recipient'];
                $subject = $row['subject'] ?? 'Expiry notification';

                // Reconstruct minimal body from batch and rule info
                $batch = $this->db->fetchAssociative(
                    "SELECT b.batch_number, b.expiry_date, p.name AS product_name FROM batches b JOIN products p ON p.id = b.product_id WHERE b.id = ?",
                    [(int)$row['batch_id']]
                );

                $rule = $this->db->fetchAssociative("SELECT name FROM notification_rules WHERE id = ?", [$row['rule_id']]);

                if ($batch) {
                    $body = sprintf("Batch %s of %s expires on %s.", $batch['batch_number'], $batch['product_name'], $batch['expiry_date']);
                } else {
                    $body = "An item in your inventory is expiring soon.";
                }

                if ($rule) {
                    $body .= " (Rule: {$rule['name']})";
                }

                // Prepare PHPMailer
                $mail = new PHPMailer(true);
                $mail->isSMTP();
                $mail->SMTPDebug = SMTP::DEBUG_OFF;

                $m = $this->config->get('mail');
                $mail->Host = $m['host'] ?? 'localhost';
                $mail->SMTPAuth = true;
                $mail->Username = $m['username'] ?? '';
                $mail->Password = $m['password'] ?? '';
                $enc = $m['encryption'] ?? 'tls';
                if ($enc === 'ssl') {
                    $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
                } else {
                    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
                }
                $mail->Port = (int)($m['port'] ?? 587);

                $from = $m['from_address'] ?? 'noreply@example.com';
                $fromName = $m['from_name'] ?? 'ExpiryTrack Pro';
                $mail->setFrom($from, $fromName);

                $mail->addAddress($recipient);
                $mail->Subject = $subject;
                $mail->Body    = $body;
                $mail->AltBody = $body;
                $mail->isHTML(false);

                $mail->send();

                $this->db->executeStatement(
                    "UPDATE notification_logs SET status = 'sent', sent_at = NOW(), updated_at = NOW() WHERE id = ?",
                    [(int)$row['id']]
                );

            } catch (PHPMailerException | \Throwable $e) {
                $this->logger->error('SendQueuedNotifications: failed to send', ['id' => $row['id'], 'error' => $e->getMessage()]);
                $this->db->executeStatement(
                    "UPDATE notification_logs SET status = 'failed', error = ?, updated_at = NOW() WHERE id = ?",
                    [mb_substr($e->getMessage(), 0, 2000), (int)$row['id']]
                );
            }
        }
    }
}
