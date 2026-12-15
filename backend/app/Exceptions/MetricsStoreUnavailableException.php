<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when the VictoriaMetrics time-series store is unreachable or returns an error.
 */
final class MetricsStoreUnavailableException extends RuntimeException {}
