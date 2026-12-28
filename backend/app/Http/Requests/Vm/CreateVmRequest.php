<?php

declare(strict_types=1);

namespace App\Http\Requests\Vm;

use App\DTO\Vm\CreateVmDTO;
use App\Enums\Vm\InstanceType;
use App\Models\Image;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\VpsPlan;
use App\Services\Hypervisor\CloudConfigComposer;
use App\Services\ImageProfileValidator;
use App\Support\Cast;
use App\Support\Vps\ResourceBounds;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

/**
 * Form Request validating virtual machine provisioning payload.
 */
final class CreateVmRequest extends FormRequest
{
    /**
     * Fields that are always restricted to administrators.
     *
     * @var list<string>
     */
    private const array ADMIN_ONLY_OVERRIDE_FIELDS = [
        'net_download_mbps',
        'net_upload_mbps',
        'host_storage_pool_id',
    ];

    /**
     * Custom resource fields allowed for non-administrators only when tenant custom resources are enabled
     * and no VPS plan is selected.
     *
     * @var list<string>
     */
    private const array CUSTOM_RESOURCE_FIELDS = [
        'cpu_cores',
        'ram_mb',
        'disk_gb',
        'instance_type',
    ];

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
        /** @var User $user */
        $user = $this->user();
        $isAdmin = $user->hasRole('admin');
        $canUseCustomResources = $isAdmin || SystemSetting::isTenantCustomResourcesAllowed();

        $hostId = $this->input('host_id');

        $nameRules = [
            'required',
            'string',
            'min:3',
            'max:63',
            'regex:/^[a-z0-9][a-z0-9\-]+[a-z0-9]$/',
        ];

        if ($hostId !== null) {
            $nameRules[] = Rule::unique('virtual_machines')->where(
                fn (Builder $query): Builder => $query
                    ->where('user_id', $user->id)
                    ->where('host_id', $hostId)
                    ->where('status', '!=', 'deleted')
            );
        }

        $rules = [
            'name' => $nameRules,
            'vps_plan_id' => $canUseCustomResources
                ? ['nullable', 'integer', 'exists:vps_plans,id']
                : ['required', 'integer', 'exists:vps_plans,id'],
            'os_image' => [
                'required',
                'string',
                'max:255',
                Rule::exists('images', 'name')->where('enabled', true),
            ],
            'host_id' => ['nullable', 'integer', 'exists:hosts,id'],
            'ip_families' => ['sometimes', 'array', 'min:1', 'max:2'],
            'ip_families.*' => ['required', 'integer', 'in:4,6', 'distinct'],
            'ssh_key_ids' => ['sometimes', 'nullable', 'array', 'max:50'],
            'ssh_key_ids.*' => [
                'required',
                'integer',
                Rule::exists('ssh_keys', 'id')->where('user_id', $user->id),
            ],
            'password_mode' => ['sometimes', 'nullable', 'string', Rule::in(['generate', 'custom', 'none'])],
            'password' => ['required_if:password_mode,custom', 'nullable', 'string', 'min:12', 'max:128'],
            'cloud_init' => ['nullable', 'array'],
            'cloud_init.user-data' => ['nullable', 'string'],
        ];

        if ($canUseCustomResources) {
            $rules['instance_type'] = ['nullable', 'string', Rule::in(ResourceBounds::INSTANCE_TYPES)];
            $rules['cpu_cores'] = [
                'required_without:vps_plan_id',
                'nullable',
                'integer',
                'min:'.ResourceBounds::CPU_MIN,
                'max:'.ResourceBounds::CPU_MAX,
            ];
            $rules['ram_mb'] = [
                'required_without:vps_plan_id',
                'nullable',
                'integer',
                'min:'.ResourceBounds::RAM_MB_MIN,
                'max:'.ResourceBounds::RAM_MB_MAX,
            ];
            $rules['disk_gb'] = [
                'required_without:vps_plan_id',
                'nullable',
                'integer',
                'min:'.ResourceBounds::DISK_GB_MIN,
                'max:'.ResourceBounds::DISK_GB_MAX,
            ];
        }

        if ($isAdmin) {
            $rules['host_storage_pool_id'] = [
                'nullable',
                'integer',
                'exists:host_storage_pools,id',
            ];
        }

        return $rules;
    }

    /**
     * Reject custom resource overrides for non-administrators and validate image capability profiles.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            /** @var User|null $user */
            $user = $this->user();
            if ($user === null) {
                return;
            }

            $isAdmin = $user->hasRole('admin');
            $tenantCustomAllowed = SystemSetting::isTenantCustomResourcesAllowed();
            if (! $isAdmin) {
                $forbiddenFields = self::ADMIN_ONLY_OVERRIDE_FIELDS;
                if (! $tenantCustomAllowed || $this->filled('vps_plan_id')) {
                    $forbiddenFields = array_merge($forbiddenFields, self::CUSTOM_RESOURCE_FIELDS);
                }

                $overrideFields = [];
                foreach ($forbiddenFields as $field) {
                    if ($this->exists($field)) {
                        $overrideFields[] = $field;
                    }
                }

                if ($overrideFields !== []) {
                    $errors = [];
                    foreach ($overrideFields as $field) {
                        $errors[$field] = ['Custom resource fields are not allowed. Please select a VPS plan.'];
                    }

                    $exception = ValidationException::withMessages($errors);
                    $exception->response = response()->json([
                        'message' => 'Custom resource overrides are not allowed. Please select a VPS plan.',
                        'code' => 'RESOURCE_OVERRIDE_NOT_ALLOWED',
                        'errors' => $errors,
                    ], 422);

                    throw $exception;
                }
            }

            if ($isAdmin && $this->filled('host_storage_pool_id') && ! $this->filled('host_id')) {
                $validator->errors()->add(
                    'host_id',
                    'A compute node (host_id) must be specified when selecting a storage pool.',
                );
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

            self::validateTenantCloudInit($this->input('cloud_init'), $user, $validator);

            $instanceType = null;
            if ($this->filled('vps_plan_id')) {
                /** @var VpsPlan|null $plan */
                $plan = VpsPlan::with('currentVersion')->find($this->integer('vps_plan_id'));
                /** @var InstanceType|null $instanceType */
                $instanceType = $plan?->currentVersion?->instance_type;
            } elseif (($isAdmin || $tenantCustomAllowed) && $this->filled('instance_type')) {
                $instanceType = InstanceType::tryFrom($this->string('instance_type')->value());
            } else {
                $instanceType = SystemSetting::isVmEnabled() ? InstanceType::VirtualMachine : InstanceType::Container;
            }

            if (! $this->filled('os_image') || $instanceType === null) {
                return;
            }

            /** @var Image|null $image */
            $image = Image::query()
                ->where('name', $this->string('os_image')->value())
                ->where('enabled', true)
                ->first();

            if ($image === null) {
                return;
            }

            $profile = $image->profileForType($instanceType);
            if ($profile === null || ! $profile->isUsable()) {
                $validator->errors()->add(
                    'os_image',
                    Cast::string(__('messages.vm.image_profile_unusable', ['type' => $instanceType->value])),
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
                    self::addValidationErrorsTo($validator, $e, skipExisting: true);
                }
            }
        });
    }

    /**
     * Enforce admin/setting gating and syntax validation for tenant-supplied cloud-init user-data.
     */
    public static function validateTenantCloudInit(mixed $cloudInit, ?User $user, Validator $validator): void
    {
        if (! is_array($cloudInit) || ! array_key_exists('user-data', $cloudInit) || ! is_string($cloudInit['user-data'])) {
            return;
        }

        $userData = $cloudInit['user-data'];
        $isAdmin = $user !== null && $user->hasRole('admin');

        if (trim($userData) !== '' && ! $isAdmin && ! SystemSetting::isTenantCloudInitAllowed()) {
            $message = Cast::string(__('messages.vm.cloud_init_not_allowed'));
            $errors = [
                'cloud_init.user-data' => [$message],
            ];

            $exception = ValidationException::withMessages($errors);
            $exception->response = response()->json([
                'message' => $message,
                'code' => 'CLOUD_INIT_NOT_ALLOWED',
                'errors' => $errors,
            ], 422);

            throw $exception;
        }

        try {
            app(CloudConfigComposer::class)->validateTenantUserData($userData);
        } catch (ValidationException $e) {
            self::addValidationErrorsTo($validator, $e);
        } catch (InvalidArgumentException $e) {
            $validator->errors()->add('cloud_init.user-data', $e->getMessage());
        }
    }

    public function toDTO(): CreateVmDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return CreateVmDTO::fromArray($validated);
    }

    public static function addValidationErrorsTo(
        Validator $validator,
        ValidationException $exception,
        bool $skipExisting = false,
    ): void {
        foreach ($exception->errors() as $field => $messages) {
            $fieldKey = (string) $field;
            if ($skipExisting && $validator->errors()->has($fieldKey)) {
                continue;
            }

            if (! is_array($messages)) {
                continue;
            }

            foreach ($messages as $message) {
                if (is_string($message) && $message !== '') {
                    $validator->errors()->add($fieldKey, $message);
                }
            }
        }
    }
}
