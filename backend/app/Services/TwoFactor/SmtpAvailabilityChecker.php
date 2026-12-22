<?php

declare(strict_types=1);

namespace App\Services\TwoFactor;

use App\Models\SystemSetting;
use App\Support\Cast;

/**
 * Checks whether real SMTP mail delivery is configured and enabled.
 *
 * Strictly rejects non-SMTP mailers (e.g., `log`, `array`) so plaintext 2FA email codes
 * are never silently written to application logs.
 */
final class SmtpAvailabilityChecker
{
    public function isConfigured(): bool
    {
        $smtp = SystemSetting::getSmtpSettings();
        $dbHost = trim((string) $smtp['host']);

        if ($dbHost !== '') {
            return $smtp['enabled'];
        }

        $defaultMailer = Cast::string(config('mail.default', 'log'), 'log');
        if ($defaultMailer !== 'smtp') {
            return false;
        }

        $envHost = trim(Cast::string(config('mail.mailers.smtp.host', ''), ''));

        return $envHost !== '';
    }
}
