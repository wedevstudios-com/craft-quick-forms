<?php

namespace wedevstudios\quickforms\payments;

/**
 * What a gateway needs to know of a stored payment to ask its provider about it.
 */
final class PaymentRef
{
    public function __construct(
        public readonly string $uid,
        public readonly string $providerId,
        public readonly string $currency,
        public readonly int $amount,
        public readonly ?string $providerPaymentId = null,
    ) {
    }

    /**
     * @param array<string, mixed> $row A row of the payments table
     */
    public static function fromRow(array $row): self
    {
        return new self((string)$row['uid'], (string)$row['providerId'], (string)$row['currency'], (int)$row['amount'], $row['providerPaymentId'] !== null ? (string)$row['providerPaymentId'] : null);
    }
}
