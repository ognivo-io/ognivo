<?php

declare(strict_types=1);

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Logger as MonologLogger;

/**
 * Attaches RedactSensitiveContextProcessor to Monolog-backed Laravel log channels.
 */
final class SensitiveContextTap
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        if ($monolog instanceof MonologLogger) {
            $monolog->pushProcessor(new RedactSensitiveContextProcessor);
        }
    }
}
