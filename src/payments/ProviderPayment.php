<?php

namespace wedevstudios\quickforms\payments;

/**
 * A payment as its provider reports it when asked.
 */
final class ProviderPayment
{
    public const PENDING = 'pending';
    public const SUCCEEDED = 'succeeded';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';

    /**
     * @param int|null $amount What was taken, in minor units, when the provider says
     * @param int $refunded What the provider has refunded of it, in minor units
     */
    public function __construct(
        public readonly string $status,
        public readonly ?int $amount = null,
        public readonly ?string $currency = null,
        public readonly ?string $providerPaymentId = null,
        public readonly ?string $payerName = null,
        public readonly ?string $payerEmail = null,
        public readonly ?string $failureReason = null,
        public readonly int $refunded = 0,
        public readonly ?string $subscriptionId = null,
        public readonly ?string $subscriptionStatus = null,
    ) {
    }
}
