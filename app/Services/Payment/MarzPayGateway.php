<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Support\Config;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;

/**
 * MarzPayGateway
 *
 * Implements the PaymentGatewayInterface against the MarzPay API.
 *
 * SECURITY DESIGN NOTE:
 * MarzPay callbacks are not cryptographically signed.
 * Therefore this class treats every callback as an UNVERIFIED HINT.
 * The webhook handler queues a VerifyPaymentJob which calls verifyTransaction()
 * server-to-server before any state change occurs. This prevents anyone who
 * discovers the webhook URL from faking a "completed" payment.
 *
 * See: MarzPay API documentation / webhook guide
 * Ref: architecture doc §7.2
 */
final class MarzPayGateway implements PaymentGatewayInterface
{
    private string $baseUrl;
    private string $credentials; // Base64-encoded "username:password"

    public function __construct(
        private readonly Config          $config,
        private readonly LoggerInterface $logger,
    ) {
        $this->baseUrl     = rtrim($config->get('marzpay.api_url'), '/');
        $this->credentials = base64_encode(
            $config->get('marzpay.username') . ':' . $config->get('marzpay.password')
        );
    }

    // ── Initiate collection ───────────────────────────────────────────────────

    public function initiateCollection(CollectionRequest $req): CollectionResult
    {
        // Generate a fresh UUID v4 for this transaction.
        // MarzPay requires UUID format and it must never be reused.
        // The unique constraint on payments.gateway_reference enforces this at DB level.
        $reference = Uuid::uuid4()->toString();

        $body = [
            'amount'       => $req->amountUgx,
            'country'      => 'UG',
            'reference'    => $reference,
            'description'  => $req->description,
            'callback_url' => $req->callbackUrl,
        ];

        if ($req->method === 'card') {
            $body['method'] = 'card';
            // phone_number intentionally omitted for card
        } else {
            $body['method']       = 'mobile_money';
            $body['phone_number'] = $req->phoneNumber;
        }

        try {
            $response = $this->post('/collect-money', $body);

            if (($response['status'] ?? '') !== 'success') {
                $this->logger->warning('MarzPay collection initiation failed', [
                    'reference' => $reference,
                    'response'  => $response,
                ]);
                return CollectionResult::failure($reference, $response['message'] ?? 'Unknown error');
            }

            $txn = $response['data']['transaction'] ?? [];

            return CollectionResult::success(
                gatewayReference:   $reference,
                gatewayTxnUuid:     $txn['uuid']      ?? null,
                status:             $txn['status']    ?? 'processing',
                redirectUrl:        $response['data']['redirect_url'] ?? null,
            );

        } catch (\Throwable $e) {
            $this->logger->error('MarzPay HTTP error during collection', [
                'reference' => $reference,
                'error'     => $e->getMessage(),
            ]);
            return CollectionResult::failure($reference, $e->getMessage());
        }
    }

    // ── Verify transaction (server-to-server; the only source of truth) ───────

    public function verifyTransaction(string $gatewayTxnUuid): TransactionStatus
    {
        try {
            $response = $this->get("/collect-money/{$gatewayTxnUuid}");

            if (($response['status'] ?? '') !== 'success') {
                return TransactionStatus::unknown($gatewayTxnUuid);
            }

            $txn = $response['data']['transaction'] ?? [];

            return new TransactionStatus(
                uuid:                  $txn['uuid']   ?? $gatewayTxnUuid,
                status:                $txn['status'] ?? 'unknown',
                providerTransactionId: $response['data']['collection']['provider_transaction_id'] ?? null,
                provider:              $response['data']['collection']['provider']               ?? null,
                amount:                $response['data']['collection']['amount']['raw']          ?? 0,
                currency:              $response['data']['collection']['amount']['currency']     ?? 'UGX',
            );

        } catch (\Throwable $e) {
            $this->logger->error('MarzPay verification failed', [
                'gateway_txn_uuid' => $gatewayTxnUuid,
                'error'            => $e->getMessage(),
            ]);
            return TransactionStatus::unknown($gatewayTxnUuid);
        }
    }

    // ── HTTP helpers ──────────────────────────────────────────────────────────

    private function post(string $path, array $body): array
    {
        return $this->request('POST', $path, $body);
    }

    private function get(string $path): array
    {
        return $this->request('GET', $path);
    }

    private function request(string $method, string $path, array $body = []): array
    {
        $url = $this->baseUrl . $path;

        $headers = [
            'Authorization: Basic ' . $this->credentials,
            'Accept: application/json',
        ];

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        if ($method === 'POST') {
            // MarzPay accepts multipart/form-data for collections
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $raw      = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($curlErr) {
            throw new \RuntimeException("cURL error: {$curlErr}");
        }

        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \RuntimeException("MarzPay returned non-JSON (HTTP {$httpCode}): " . substr($raw, 0, 200));
        }

        $this->logger->debug('MarzPay API call', [
            'method'    => $method,
            'path'      => $path,
            'http_code' => $httpCode,
            'response'  => $decoded,
        ]);

        return $decoded;
    }
}
