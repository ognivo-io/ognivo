<?php

declare(strict_types=1);

namespace App\Http\Requests\Vm;

use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\Access\GuestPasswordPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Form Request validating a post-creation guest password reset payload.
 */
final class ResetVmPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->attributes->get('service_token') !== null) {
            return false;
        }

        if (str_starts_with($this->bearerToken() ?? '', 'srv_')) {
            return false;
        }

        /** @var User|null $user */
        $user = $this->user();
        if ($user === null) {
            return false;
        }

        $vm = $this->route('virtualMachine');
        if ($vm instanceof VirtualMachine) {
            return $user->can('executeAction', $vm);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'password_mode' => ['required', 'string', Rule::in(GuestPasswordPolicy::RESET_MODES)],
            'password' => [
                'required_if:password_mode,custom',
                'nullable',
                'string',
                'min:'.GuestPasswordPolicy::MIN_LENGTH,
                'max:'.GuestPasswordPolicy::MAX_LENGTH,
            ],
        ];
    }
}
