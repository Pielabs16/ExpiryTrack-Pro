<?php

declare(strict_types=1);

namespace App\Services\Payment;

interface PaymentGatewayInterface
{
    public function initiateCollection(CollectionRequest $req): CollectionResult;
    public function verifyTransaction(string $gatewayTxnUuid): TransactionStatus;
}

// ── Value Objects ─────────────────────────────────────────────────────────────

final class CollectionRequest
{
    public function __construct(
        public readonly int     $amountUgx,
        public readonly string  $description,
        public readonly string  $callbackUrl,
        public readonly string  $method       = 'mobile_money', // mobile_money | card
        public readonly ?string $phoneNumber  = null,
    ) {}
}

final class CollectionResult
{
    private function __construct(
        public readonly bool    $success,
        public readonly string  $gatewayReference,
        public readonly ?string $gatewayTxnUuid,
        public readonly string  $status,
        public readonly ?string $redirectUrl,
        public readonly ?string $errorMessage,
    ) {}

    public static function success(
        string  $gatewayReference,
        ?string $gatewayTxnUuid,
        string  $status,
        ?string $redirectUrl = null,
    ): self {
        return new self(
            success:          true,
            gatewayReference: $gatewayReference,
            gatewayTxnUuid:   $gatewayTxnUuid,
            status:           $status,
            redirectUrl:      $redirectUrl,
            errorMessage:     null,
        );
    }

    public static function failure(string $gatewayReference, string $error): self
    {
        return new self(
            success:          false,
            gatewayReference: $gatewayReference,
            gatewayTxnUuid:   null,
            status:           'failed',
            redirectUrl:      null,
            errorMessage:     $error,
        );
    }
}

final class TransactionStatus
{
    public function __construct(
        public readonly string  $uuid,
        public readonly string  $status,   // pending|processing|completed|failed|cancelled
        public readonly ?string $providerTransactionId,
        public readonly ?string $provider,
        public readonly int     $amount,
        public readonly string  $currency,
    ) {}

    public function isCompleted(): bool  { return $this->status === 'completed'; }
    public function isFailed(): bool     { return in_array($this->status, ['failed', 'cancelled']); }
    public function isPending(): bool    { return in_array($this->status, ['pending', 'processing']); }

    public static function unknown(string $uuid): self
    {
        return new self($uuid, 'unknown', null, null, 0, 'UGX');
    }
}
