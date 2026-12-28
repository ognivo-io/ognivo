<?php

declare(strict_types=1);

namespace App\Http\Requests\Vps;

use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VpsPlanVersion;
use App\Support\Vps\ResourceBounds;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Form Request validating VPS plan-change preview payloads.
 */
final class PlanChangePreviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return self::authorizePlanChangeRequest($this);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        /** @var User|null $user */
        $user = $this->user();
        $isAdmin = $user !== null && $user->hasRole('admin');

        return self::sharedRules($isAdmin);
    }

    public function withValidator(Validator $validator): void
    {
        self::applySharedValidator($this, $validator);
    }

    /**
     * Authorize a plan-change preview or store request while rejecting service tokens and leaking 404 for non-owners.
     */
    public static function authorizePlanChangeRequest(FormRequest $request): bool
    {
        if ($request->attributes->get('service_token') !== null) {
            return false;
        }

        if (str_starts_with($request->bearerToken() ?? '', 'srv_')) {
            return false;
        }

        /** @var User|null $user */
        $user = $request->user();
        if ($user === null) {
            return false;
        }

        $vm = $request->route('vm');
        if ($vm instanceof VirtualMachine && ! $user->hasRole('admin') && $vm->user_id !== $user->id) {
            throw (new ModelNotFoundException)->setModel(VirtualMachine::class, [$vm->id]);
        }

        return $user->can('vps.plan_change.request')
            && (! $vm instanceof VirtualMachine || $user->can('changePlan', $vm));
    }

    /**
     * Shared validation rules for plan-change preview and submission requests.
     *
     * @return array<string, list<mixed>>
     */
    public static function sharedRules(bool $isAdmin): array
    {
        $customRules = [
            'custom_resources' => ['nullable', 'array'],
            'custom_resources.cpu_cores' => ['required_with:custom_resources', 'integer', 'min:'.ResourceBounds::CPU_MIN, 'max:'.ResourceBounds::CPU_MAX],
            'custom_resources.ram_mb' => ['required_with:custom_resources', 'integer', 'min:'.ResourceBounds::RAM_MB_MIN, 'max:'.ResourceBounds::RAM_MB_MAX],
            'custom_resources.disk_gb' => ['required_with:custom_resources', 'integer', 'min:'.ResourceBounds::DISK_GB_MIN, 'max:'.ResourceBounds::DISK_GB_MAX],
        ];

        if ($isAdmin) {
            return array_merge([
                'vps_plan_id' => ['nullable', 'integer', 'exists:vps_plans,id'],
                'vps_plan_version_id' => ['nullable', 'integer', 'exists:vps_plan_versions,id'],
            ], $customRules);
        }

        return array_merge([
            'vps_plan_id' => ['nullable', 'integer', 'exists:vps_plans,id'],
            'vps_plan_version_id' => ['nullable', 'integer'],
        ], $customRules);
    }

    /**
     * Enforce admin-only `vps_plan_version_id` access and plan/version consistency.
     */
    public static function applySharedValidator(FormRequest $request, Validator $validator): void
    {
        $validator->after(function () use ($request, $validator): void {
            /** @var User|null $user */
            $user = $request->user();
            if ($user === null) {
                return;
            }

            $vm = $request->route('vm');
            if ($vm instanceof VirtualMachine) {
                $isCustomVm = $vm->vps_plan_version_id === null;
                $hasCustomPayload = $request->exists('custom_resources');
                $hasPlanPayload = $request->filled('vps_plan_id') || $request->filled('vps_plan_version_id');

                if (! $isCustomVm && $hasCustomPayload) {
                    $errors = [
                        'custom_resources' => ['Plan-based instances cannot be switched to custom resources.'],
                    ];

                    $exception = ValidationException::withMessages($errors);
                    $exception->response = response()->json([
                        'message' => 'Plan-based instances cannot be switched to custom resources.',
                        'code' => 'PLAN_MODE_MISMATCH',
                        'errors' => $errors,
                    ], 422);

                    throw $exception;
                }

                if ($isCustomVm && $hasCustomPayload && $hasPlanPayload) {
                    $errors = [
                        'vps_plan_id' => ['Cannot specify both a VPS plan and custom resources.'],
                    ];

                    $exception = ValidationException::withMessages($errors);
                    $exception->response = response()->json([
                        'message' => 'Cannot specify both a VPS plan and custom resources.',
                        'code' => 'PLAN_MODE_MISMATCH',
                        'errors' => $errors,
                    ], 422);

                    throw $exception;
                }
            }

            if (! $request->filled('vps_plan_id') && ! $request->filled('vps_plan_version_id') && ! $request->has('custom_resources')) {
                $validator->errors()->add('vps_plan_id', 'Either a target VPS plan or custom_resources must be provided.');
            }

            $isAdmin = $user->hasRole('admin');

            if (! $isAdmin) {
                if ($request->input('vps_plan_version_id') !== null) {
                    $errors = [
                        'vps_plan_version_id' => ['Selecting a specific VPS plan version is restricted to administrators.'],
                    ];

                    $exception = ValidationException::withMessages($errors);
                    $exception->response = response()->json([
                        'message' => 'Selecting a specific VPS plan version is restricted to administrators.',
                        'code' => 'RESOURCE_OVERRIDE_NOT_ALLOWED',
                        'errors' => $errors,
                    ], 422);

                    throw $exception;
                }

                return;
            }

            if ($request->filled('vps_plan_id') && $request->filled('vps_plan_version_id')) {
                $planId = $request->integer('vps_plan_id');
                $versionId = $request->integer('vps_plan_version_id');

                $matches = VpsPlanVersion::query()
                    ->where('id', $versionId)
                    ->where('vps_plan_id', $planId)
                    ->exists();

                if (! $matches) {
                    $validator->errors()->add(
                        'vps_plan_version_id',
                        'The selected VPS plan version does not belong to the specified VPS plan.'
                    );
                }
            }
        });
    }
}
