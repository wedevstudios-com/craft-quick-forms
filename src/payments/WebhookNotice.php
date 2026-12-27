<?php

namespace wedevstudios\quickforms\payments;

/**
 * What a verified notification is about. Nothing in it is trusted beyond that: the payment is asked for again
 * before anything changes.
 *
 * - `payment`: a checkout or payment changed, or was refunded. `objectId` is the ID the payment was started
 *   with (its `providerId`); `paymentObjectId` the provider's ID of the money taken (its `providerPaymentId`).
 * - `subscription`: a subscription changed; `objectId` is its ID.
 * - `ignore`: anything else.
 */
final class WebhookNotice
{
    public const PAYMENT = 'payment';
    public const SUBSCRIPTION = 'subscription';
    public const IGNORE = 'ignore';

    /**
     * @param string $eventId Empty for notifications without one (Mollie's), which aren't de-duplicated
     */
    public function __construct(
        public readonly string $eventId,
        public readonly string $kind,
        public readonly ?string $objectId = null,
        public readonly ?string $eventType = null,
        public readonly ?string $paymentObjectId = null,
    ) {
    }
}
