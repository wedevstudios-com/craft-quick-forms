<?php

namespace wedevstudios\quickforms\payments;

/**
 * A started payment: the provider's ID for it, and its payment page.
 */
final class CheckoutSession
{
    public function __construct(
        public readonly string $providerId,
        public readonly string $url,
        public readonly ?string $providerPaymentId = null,
    ) {
    }
}
