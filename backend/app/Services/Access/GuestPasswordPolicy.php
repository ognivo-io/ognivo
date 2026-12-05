<?php

declare(strict_types=1);

namespace App\Services\Access;

/**
 * Shared password length bounds and allowed password modes for guest access.
 */
final class GuestPasswordPolicy
{
    public const int MIN_LENGTH = 12;

    public const int MAX_LENGTH = 128;

    /**
     * Allowed password modes for initial VM creation and reinstallation.
     *
     * @var list<string>
     */
    public const array INITIAL_MODES = ['generate', 'custom', 'none'];

    /**
     * Allowed password modes for post-creation password resets.
     *
     * @var list<string>
     */
    public const array RESET_MODES = ['generate', 'custom'];
}
