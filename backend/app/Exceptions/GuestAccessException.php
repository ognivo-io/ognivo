<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Support\Cast;
use RuntimeException;
use Throwable;

/**
 * Sanitized exception thrown when guest instance access provisioning or verification fails.
 */
final class GuestAccessException extends RuntimeException
{
    public const string ERROR_AGENT_UNAVAILABLE = 'agent_unavailable';

    public const string ERROR_CHPASSWD_UNAVAILABLE = 'chpasswd_unavailable';

    public const string ERROR_SSH_INSTALL_FAILED = 'ssh_install_failed';

    public const string ERROR_CLOUD_INIT_FAILED = 'cloud_init_failed';

    public const string ERROR_AUTHORIZED_KEYS_FAILED = 'authorized_keys_failed';

    public const string ERROR_SSH_POLICY_NOT_EFFECTIVE = 'ssh_policy_not_effective';

    /**
     * @param  'agent_unavailable'|'chpasswd_unavailable'|'ssh_install_failed'|'cloud_init_failed'|'authorized_keys_failed'|'ssh_policy_not_effective'  $errorCode
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function agentUnavailable(?Throwable $previous = null): self
    {
        return new self(
            self::ERROR_AGENT_UNAVAILABLE,
            'Guest instance agent is currently unavailable.',
            0,
            $previous,
        );
    }

    public static function chpasswdUnavailable(): self
    {
        return new self(
            self::ERROR_CHPASSWD_UNAVAILABLE,
            'Unable to update guest password via chpasswd.',
        );
    }

    public static function sshInstallFailed(?Throwable $previous = null): self
    {
        return new self(
            self::ERROR_SSH_INSTALL_FAILED,
            'Failed to install or verify OpenSSH server inside the guest.',
            0,
            $previous,
        );
    }

    public static function cloudInitFailed(?Throwable $previous = null): self
    {
        return new self(
            self::ERROR_CLOUD_INIT_FAILED,
            'Guest cloud-init initialization failed or timed out.',
            0,
            $previous,
        );
    }

    public static function authorizedKeysFailed(?Throwable $previous = null): self
    {
        return new self(
            self::ERROR_AUTHORIZED_KEYS_FAILED,
            'Failed to synchronize guest SSH authorized keys.',
            0,
            $previous,
        );
    }

    public static function sshPolicyNotEffective(?Throwable $previous = null): self
    {
        return new self(
            self::ERROR_SSH_POLICY_NOT_EFFECTIVE,
            Cast::string(__('messages.vm.ssh_policy_not_effective')),
            0,
            $previous,
        );
    }
}
