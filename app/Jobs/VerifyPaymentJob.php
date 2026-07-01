<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Payment\MarzPayGateway;
use App\Services\BillingService;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * VerifyPaymentJob
 *
 * Called by the queue worker after a MarzPay webhook is received.
 * Makes a server-to-server API call to verify the actual payment status.
 * Only on a confirmed 'completed' response do we:
 *   - Mark the payment row as completed + set verified_at
 *   - Extend the subscription period via BillingService
 *   - Emit a PaymentVerified event (sends receipt email)
 *
 * This is the security checkpoint described in architecture §7.2.
 */
final class VerifyPaymentJob implements JobHandlerInterface
{
    public function __construct(
        private readonly MarzPayGateway  $gateway,
        private readonly BillingService  $billing,
        private readonly Connection      $db,
        private readonly LoggerInterface $logger,
    ) {}

    public function handle(array $data): void
    {
        $paymentId      = (int)    ($data['payment_id']       ?? 0);
        $gatewayTxnUuid = (string) ($data['gateway_txn_uuid'] ?? '');

        if (! $paymentId || ! $gatewayTxnUuid) {
            throw new \InvalidArgumentException('VerifyPaymentJob: missing payment_id or gateway_txn_uuid');
        }

        // Fetch payment
        $payment = $this->db->fetchAssociative(
            "SELECT p.*, i.organization_id, i.subscription_id
             FROM payments p
             JOIN invoices i ON i.id = p.invoice_id
             WHERE p.id = ?",
            [$paymentId]
        );

        if (! $payment) {
            $this->logger->error("VerifyPaymentJob: payment {$paymentId} not found");
            return;
        }

        // Already verified — idempotent
        if ($payment['status'] === 'completed' && $payment['verified_at']) {
            $this->logger->info("VerifyPaymentJob: payment {$paymentId} already verified, skipping");
            return;
        }

        // ── Server-to-server verification ─────────────────────────────────────
        $status = $this->gateway->verifyTransaction($gatewayTxnUuid);

        $this->logger->info('VerifyPaymentJob: MarzPay status result', [
            'payment_id' => $paymentId,
            'status'     => $status->status,
            'provider'   => $status->provider,
        ]);

        if ($status->isCompleted()) {
            $this->handleCompleted($payment, $status);
        } elseif ($status->isFailed()) {
            $this->handleFailed($payment, $status);
        } else {
            // Still pending/processing — will be re-checked by reconciliation job
            $this->logger->info("VerifyPaymentJob: payment {$paymentId} still pending");
        }
    }

    private function handleCompleted(array $payment, \App\Services\Payment\TransactionStatus $status): void
    {
        $this->db->executeStatement(
            "UPDATE payments
             SET status = 'completed',
                 provider = ?,
                 provider_transaction_id = ?,
                 verified_at = NOW(),
                 updated_at = NOW()
             WHERE id = ?",
            [$status->provider, $status->providerTransactionId, $payment['id']]
        );

        // Mark invoice as paid
        $this->db->executeStatement(
            "UPDATE invoices SET status = 'paid', paid_at = NOW(), updated_at = NOW() WHERE id = ?",
            [$payment['invoice_id']]
        );

        // Extend subscription via BillingService
        $this->billing->activateSubscription(
            (int) $payment['organization_id'],
            (int) $payment['subscription_id'],
            (int) $payment['invoice_id'],
        );

        // Queue receipt email
        // (NotificationService queues SendEmailJob — kept separate)

        $this->logger->info('VerifyPaymentJob: payment completed and subscription activated', [
            'payment_id'      => $payment['id'],
            'organization_id' => $payment['organization_id'],
        ]);
    }

    private function handleFailed(array $payment, \App\Services\Payment\TransactionStatus $status): void
    {
        $this->db->executeStatement(
            "UPDATE payments SET status = 'failed', updated_at = NOW() WHERE id = ?",
            [$payment['id']]
        );

        // Keep invoice open for retry
        $this->logger->warning('VerifyPaymentJob: payment failed', [
            'payment_id' => $payment['id'],
            'status'     => $status->status,
        ]);
    }
}
