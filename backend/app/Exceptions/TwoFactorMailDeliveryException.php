<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Support\Cast;
use RuntimeException;
use Throwable;

/**
 * Thrown when a 2FA email verification code cannot be delivered synchronously via SMTP.
 */
final class TwoFactorMailDeliveryException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly ?string $errorClass = null,
        string $message = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            $message !== '' ? $message : Cast::string(__('messages.two_factor.email_send_failed'), 'Failed to send verification code email.'),
            0,
            $previous,
        );
    }

    public static function smtpNotConfigured(): self
    {
        return new self(
            reason: 'smtp_not_configured',
            message: Cast::string(__('messages.two_factor.smtp_not_configured'), 'SMTP is not configured.'),
        );
    }

    public static function transportError(Throwable $previous): self
    {
        return new self(
            reason: 'transport_error',
            errorClass: $previous::class,
            message: Cast::string(__('messages.two_factor.email_send_failed'), 'Failed to send verification code email.'),
            previous: $previous,
        );
    }
}
