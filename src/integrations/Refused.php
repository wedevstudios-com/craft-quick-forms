<?php

namespace wedevstudios\quickforms\integrations;

use RuntimeException;

/**
 * An address an integration may not call: not HTTPS, on a private or reserved network, or not found. Not tried
 * again.
 */
final class Refused extends RuntimeException
{
}
