<?php

declare(strict_types=1);

namespace App\Support\Network\Exceptions;

use InvalidArgumentException;

/**
 * Thrown when a CIDR notation string, prefix length, or address range is invalid.
 */
final class InvalidCidrException extends InvalidArgumentException {}
