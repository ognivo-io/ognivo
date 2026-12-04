<?php

declare(strict_types=1);

namespace App\Http\Requests\Vm;

use App\Models\User;
use App\Models\VirtualMachine;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Form Request validating post-creation SSH key synchronization for an instance.
 */
final class UpdateVmSshKeysRequest extends FormRequest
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
        $vm = $this->route('virtualMachine');
        /** @var User|null $user */
        $user = $this->user();
        $vmOwnerId = $vm instanceof VirtualMachine ? $vm->user_id : ($user !== null ? $user->id : 0);

        return [
            'ssh_key_ids' => ['present', 'array', 'max:50'],
            'ssh_key_ids.*' => [
                'required',
                'integer',
                Rule::exists('ssh_keys', 'id')->where('user_id', $vmOwnerId),
            ],
        ];
    }
}
