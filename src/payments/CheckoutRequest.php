<?php

namespace wedevstudios\quickforms\payments;

/**
 * What a provider's payment page is asked to take.
 */
final class CheckoutRequest
{
    /**
     * @param int $amount In minor units, worked out on the server
     * @param string $reference The payment's UID, sent as the provider's reference
     * @param string $idempotencyKey Makes a repeated request harmless: the reference and the attempt
     * @param string|null $interval `week`, `month` or `year` for a subscription; null for one payment
     */
    public function __construct(
        public readonly int $amount,
        public readonly string $currency,
        public readonly string $description,
        public readonly string $reference,
        public readonly string $idempotencyKey,
        public readonly string $returnUrl,
        public readonly string $cancelUrl,
        public readonly string $webhookUrl,
        public readonly ?string $customerEmail = null,
        public readonly ?string $locale = null,
        public readonly ?string $interval = null,
    ) {
    }
}
