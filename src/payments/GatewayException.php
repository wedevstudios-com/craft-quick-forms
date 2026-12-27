<?php

namespace wedevstudios\quickforms\payments;

use RuntimeException;

/**
 * A payment provider refused a request or couldn't be reached. The message is safe to show to staff.
 */
class GatewayException extends RuntimeException
{
    /** The HTTP status of the provider's answer, when it answered. */
    public int $statusCode = 0;
}
