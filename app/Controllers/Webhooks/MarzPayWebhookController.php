<?php

declare(strict_types=1);

namespace App\Controllers\Webhooks;

use App\Jobs\VerifyPaymentJob;
use App\Support\Queue;
use App\Support\Config;
use Doctrine\DBAL\Connection;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * MarzPayWebhookController
 *
 * SECURITY: MarzPay callbacks are NOT signed. This controller treats every
 * incoming POST as an unverified hint. The only action taken synchronously
 * is:
 *   1. Return HTTP 200 immediately (required by MarzPay spec)
 *   2. Validate the URL secret token (cheap URL-level gate)
 *   3. Log the raw payload
 *   4. Enqueue VerifyPaymentJob — which calls MarzPay's API server-to-server
 *      to confirm the actual status before changing any payment state.
 *
 * We never mark a payment completed based on the callback body alone.
 * We never trust amount/status from the callback body.
 */
final class MarzPayWebhookController
{
    public function __construct(
        private readonly Queue           $queue,
        private readonly Connection      $db,
        private readonly Config          $config,
        private readonly LoggerInterface $logger,
    ) {}

    public function handle(Request $request, Response $response, array $args): Response
    {
        // ── Step 1: Return 200 immediately (before any processing) ───────────
        // MarzPay expects a fast 200. We do the real work asynchronously.
        // We write to the response body after processing so Slim can still send it.

        // ── Step 2: Validate URL secret ───────────────────────────────────────
        $urlSecret      = $args['secret']    ?? '';
        $expectedSecret = $this->config->get('marzpay.webhook_secret');

        if (! hash_equals($expectedSecret, $urlSecret)) {
            $this->logger->warning('MarzPay webhook: invalid URL secret', [
                'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
            ]);
            // Return 200 anyway — do not reveal whether the secret is wrong.
            // Returning 4xx would allow an attacker to probe for the right URL.
            $response->getBody()->write('ok');
            return $response->withStatus(200);
        }

        // ── Step 3: Parse body ────────────────────────────────────────────────
        $body = (string) $request->getBody();
        $data = json_decode($body, true);

        if (! is_array($data)) {
            $this->logger->warning('MarzPay webhook: unparseable body', ['raw' => substr($body, 0, 500)]);
            $response->getBody()->write('ok');
            return $response->withStatus(200);
        }

        $eventType = $data['event_type'] ?? '';
        $reference = $data['transaction']['reference'] ?? null;
        $txnUuid   = $data['transaction']['uuid']      ?? null;

        $this->logger->info('MarzPay webhook received', [
            'event_type' => $eventType,
            'reference'  => $reference,
            'status'     => $data['transaction']['status'] ?? 'unknown',
        ]);

        // ── Step 4: Only act on collection events ─────────────────────────────
        if (! str_starts_with($eventType, 'collection.')) {
            $response->getBody()->write('ok');
            return $response->withStatus(200);
        }

        // ── Step 5: Look up our payment record by reference ───────────────────
        if (! $reference) {
            $this->logger->warning('MarzPay webhook: missing reference');
            $response->getBody()->write('ok');
            return $response->withStatus(200);
        }

        $payment = $this->db->fetchAssociative(
            "SELECT id, status, gateway_txn_uuid FROM payments WHERE gateway_reference = ?",
            [$reference]
        );

        if (! $payment) {
            $this->logger->warning('MarzPay webhook: unknown reference', ['reference' => $reference]);
            $response->getBody()->write('ok');
            return $response->withStatus(200);
        }

        // ── Step 6: Idempotency — already completed payments are no-ops ───────
        if ($payment['status'] === 'completed') {
            $this->logger->info('MarzPay webhook: duplicate callback for completed payment', [
                'reference' => $reference,
            ]);
            $response->getBody()->write('ok');
            return $response->withStatus(200);
        }

        // ── Step 7: Store raw callback for forensics ──────────────────────────
        $this->db->executeStatement(
            "UPDATE payments SET raw_callback = ?, updated_at = NOW() WHERE id = ?",
            [json_encode($data), $payment['id']]
        );

        // ── Step 8: Enqueue server-side verification ──────────────────────────
        // We use the transaction UUID from MarzPay (not our reference) to
        // call GET /collect-money/{uuid} for the authoritative status.
        $gatewayTxnUuid = $txnUuid ?? $payment['gateway_txn_uuid'];

        if ($gatewayTxnUuid) {
            $this->queue->push(
                handler:    VerifyPaymentJob::class,
                data:       ['payment_id' => $payment['id'], 'gateway_txn_uuid' => $gatewayTxnUuid],
                queue:      'billing',
                dedupeKey:  'verify_payment_' . $payment['id'],
            );
        }

        $response->getBody()->write('ok');
        return $response->withStatus(200);
    }
}
