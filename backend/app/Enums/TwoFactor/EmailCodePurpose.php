<?php

declare(strict_types=1);

namespace App\Enums\TwoFactor;

/**
 * Purpose binding for single-use email two-factor verification codes.
 */
enum EmailCodePurpose: string
{
    case Setup = 'setup';
    case Login = 'login';
    case SensitiveAction = 'sensitive_action';
}
