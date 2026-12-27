<?php

namespace wedevstudios\quickforms\payments;

use RuntimeException;

/**
 * A notification that isn't genuine: a wrong or missing signature, or a body that isn't the provider's.
 */
class WebhookException extends RuntimeException
{
}
