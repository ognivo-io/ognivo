<?php

declare(strict_types=1);

namespace App\Support\Network\Exceptions;

use InvalidArgumentException;

/**
 * Thrown when an IP address string or packed byte representation is invalid or incompatible.
 */
final class InvalidIpAddressException extends InvalidArgumentException {}
