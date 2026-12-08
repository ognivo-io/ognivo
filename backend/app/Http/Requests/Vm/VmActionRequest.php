<?php

declare(strict_types=1);

namespace App\Http\Requests\Vm;

use App\DTO\Vm\VmActionDTO;
use App\Models\Image;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\ImageProfileValidator;
use App\Support\Cast;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Form Request validating virtual machine lifecycle actions.
 */
final class VmActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $vm = $this->resolveRouteVirtualMachine();
        $user = $this->user();
        $vmOwnerId = $vm !== null ? $vm->user_id : ($user !== null ? $user->id : 0);

        return [
            'action' => ['required', 'string', Rule::in(['start', 'stop', 'restart', 'suspend', 'delete', 'reinstall'])],
            'force' => ['nullable', 'boolean'],
            'os_image' => ['nullable', 'string', 'max:255', Rule::exists('images', 'name')->where('enabled', true)],
            'ssh_key_ids' => ['sometimes', 'nullable', 'array', 'max:50'],
            'ssh_key_ids.*' => [
                'required',
                'integer',
                Rule::exists('ssh_keys', 'id')->where('user_id', $vmOwnerId),
            ],
            'password_mode' => ['sometimes', 'nullable', 'string', Rule::in(['generate', 'custom', 'none'])],
            'password' => ['required_if:password_mode,custom', 'nullable', 'string', 'min:12', 'max:128'],
            'cloud_init' => ['nullable', 'array'],
            'cloud_init.user-data' => ['nullable', 'string'],
        ];
    }

    /**
     * Validate reinstall image capability profiles, guest access options, and tenant cloud-init syntax.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->input('action') !== 'reinstall') {
                return;
            }

            $rawSshKeyIds = $this->input('ssh_key_ids');
            /** @var array<array-key, mixed> $sshKeyIds */
            $sshKeyIds = is_array($rawSshKeyIds) ? array_values($rawSshKeyIds) : [];
            $hasSshKeys = $sshKeyIds !== [];
            $rawPasswordMode = $this->input('password_mode');

            if ($this->exists('password_mode') && $rawPasswordMode === 'none' && ! $hasSshKeys) {
                $validator->errors()->add(
                    'password_mode',
                    Cast::string(__('messages.vm.password_or_key_required')),
                );
            }

            $rawUser = $this->user();
            $user = $rawUser instanceof User ? $rawUser : null;
            CreateVmRequest::validateTenantCloudInit($this->input('cloud_init'), $user, $validator);

            $vm = $this->resolveRouteVirtualMachine();
            if ($vm === null) {
                return;
            }

            $imageName = $this->filled('os_image')
                ? $this->string('os_image')->value()
                : $vm->os_image;

            if ($imageName === '') {
                return;
            }

            /** @var Image|null $image */
            $image = Image::query()
                ->where('name', $imageName)
                ->where('enabled', true)
                ->first();

            if ($image === null) {
                return;
            }

            if ($vm->instance_type->isContainer() && ! $image->os_type->isLinux()) {
                $validator->errors()->add(
                    'os_image',
                    'Containers (LXC) can only run Linux operating system images.',
                );

                return;
            }

            $profile = $image->profileForType($vm->instance_type);
            if ($profile === null || ! $profile->isUsable()) {
                $validator->errors()->add(
                    'os_image',
                    Cast::string(__('messages.vm.image_profile_unusable', ['type' => $vm->instance_type->value])),
                );

                return;
            }

            $effectivePasswordMode = is_string($rawPasswordMode) && $rawPasswordMode !== ''
                ? $rawPasswordMode
                : 'generate';

            if ($hasSshKeys || $effectivePasswordMode === 'none') {
                try {
                    app(ImageProfileValidator::class)->validateAccessRequestOptions(
                        $profile,
                        $sshKeyIds,
                        $effectivePasswordMode,
                    );
                } catch (ValidationException $e) {
                    CreateVmRequest::addValidationErrorsTo($validator, $e, skipExisting: true);
                }
            }
        });
    }

    public function toDTO(): VmActionDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return VmActionDTO::fromArray($validated);
    }

    private function resolveRouteVirtualMachine(): ?VirtualMachine
    {
        $routeVm = $this->route('virtualMachine');
        if ($routeVm instanceof VirtualMachine) {
            return $routeVm;
        }

        if (is_string($routeVm) && ctype_digit($routeVm)) {
            return VirtualMachine::query()->find((int) $routeVm);
        }

        return null;
    }
}
