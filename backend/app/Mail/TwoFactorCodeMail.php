<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\TwoFactor\EmailCodePurpose;
use App\Support\Cast;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use SensitiveParameter;

/**
 * Synchronous transactional email delivering a single-use 6-digit 2FA verification code.
 *
 * Intentionally does NOT implement ShouldQueue so plaintext codes never enter queue payloads or failed_jobs.
 */
final class TwoFactorCodeMail extends Mailable
{
    public function __construct(
        #[SensitiveParameter]
        public readonly string $code,
        public readonly EmailCodePurpose $purpose,
        public readonly int $expiresInMinutes,
    ) {}

    public function envelope(): Envelope
    {
        $appName = Cast::string(config('app.name', 'Ognivo'), 'Ognivo');
        $subject = Cast::string(
            __('messages.two_factor.email_subject', ['app' => $appName]),
            sprintf('%s — Verification Code', $appName),
        );

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        $purposeKey = match ($this->purpose) {
            EmailCodePurpose::Setup => 'messages.two_factor.email_purpose_setup',
            EmailCodePurpose::Login => 'messages.two_factor.email_purpose_login',
            EmailCodePurpose::SensitiveAction => 'messages.two_factor.email_purpose_sensitive_action',
        };

        return new Content(
            view: 'emails.two-factor-code',
            text: 'emails.two-factor-code-text',
            with: [
                'appName' => Cast::string(config('app.name', 'Ognivo'), 'Ognivo'),
                'code' => $this->code,
                'purposeText' => Cast::string(__($purposeKey), ''),
                'expiresInMinutes' => $this->expiresInMinutes,
            ],
        );
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'code' => '[REDACTED]',
            'purpose' => $this->purpose->value,
            'expiresInMinutes' => (string) $this->expiresInMinutes,
        ];
    }
}
