<?php

declare(strict_types=1);

namespace App\Http\Requests\SshKey;

use App\Models\SshKey;
use App\Models\User;
use App\Services\Ssh\SshPublicKeyParser;
use App\Support\Cast;
use App\ValueObjects\Ssh\ParsedSshPublicKey;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

/**
 * Form Request validating and parsing an OpenSSH public key registration payload.
 */
final class StoreSshKeyRequest extends FormRequest
{
    private ?ParsedSshPublicKey $cachedParsedKey = null;

    public function authorize(): bool
    {
        if ($this->attributes->get('service_token') !== null) {
            return false;
        }

        if (str_starts_with($this->bearerToken() ?? '', 'srv_')) {
            return false;
        }

        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'public_key' => ['required', 'string', 'max:16384'],
        ];
    }

    /**
     * Parse the submitted OpenSSH public key and enforce per-user fingerprint uniqueness.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('public_key')) {
                return;
            }

            $rawPublicKey = $this->input('public_key');
            if (! is_string($rawPublicKey)) {
                return;
            }

            try {
                $parsed = $this->parsePublicKey($rawPublicKey);
            } catch (InvalidArgumentException $e) {
                $message = $e->getMessage() !== ''
                    ? $e->getMessage()
                    : Cast::string(__('messages.ssh_key.invalid_public_key'));

                $validator->errors()->add('public_key', $message);

                return;
            }

            $user = $this->user();
            if ($user instanceof User) {
                $exists = SshKey::query()
                    ->where('user_id', $user->id)
                    ->where('fingerprint', $parsed->fingerprint)
                    ->exists();

                if ($exists) {
                    $validator->errors()->add(
                        'public_key',
                        Cast::string(__('messages.ssh_key.duplicate_fingerprint')),
                    );
                }
            }
        });
    }

    /**
     * Return the validated and normalized OpenSSH public key representation.
     */
    public function parsedKey(): ParsedSshPublicKey
    {
        if ($this->cachedParsedKey !== null) {
            return $this->cachedParsedKey;
        }

        return $this->parsePublicKey(Cast::string($this->input('public_key')));
    }

    private function parsePublicKey(string $rawPublicKey): ParsedSshPublicKey
    {
        return $this->cachedParsedKey ??= app(SshPublicKeyParser::class)->parse($rawPublicKey);
    }
}
