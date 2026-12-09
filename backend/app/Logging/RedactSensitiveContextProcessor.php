<?php

declare(strict_types=1);

namespace App\Logging;

use App\Audit\AuditRedactor;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Override;

/**
 * Scrubs sensitive credential fields from Monolog log record context and extra arrays.
 */
final class RedactSensitiveContextProcessor implements ProcessorInterface
{
    /**
     * Cached lowercase lookup set of redacted keys.
     *
     * @var array<string, true>|null
     */
    private static ?array $redactedKeySet = null;

    #[Override]
    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            context: $this->scrubArray($record->context),
            extra: $this->scrubArray($record->extra),
        );
    }

    /**
     * Recursively redact sensitive keys in log context or extra arrays.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function scrubArray(array $data): array
    {
        $redactedKeys = self::redactedKeySet();
        $result = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && isset($redactedKeys[strtolower($key)])) {
                $result[$key] = '[REDACTED]';

                continue;
            }

            if (is_array($value)) {
                $result[$key] = $this->scrubArray($value);
            } elseif (is_string($value)) {
                $result[$key] = preg_replace('/\bsrv_[A-Za-z0-9._\-]+/', '[REDACTED]', $value) ?? $value;
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * @return array<string, true>
     */
    private static function redactedKeySet(): array
    {
        if (self::$redactedKeySet !== null) {
            return self::$redactedKeySet;
        }

        $set = [];
        foreach (AuditRedactor::REDACTED_KEYS as $key) {
            $set[$key] = true;
        }

        return self::$redactedKeySet = $set;
    }
}
