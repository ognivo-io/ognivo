<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\DTO\Vm\SuspendVmDTO;
use App\Enums\SuspensionSource;
use App\Enums\Vm\VmSuspensionReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Form Request validating administrative suspension of a virtual machine.
 */
final class AdminSuspendVmRequest extends FormRequest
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
        return [
            'reason' => ['required', 'string', Rule::in(VmSuspensionReason::assignableValues())],
            'note' => ['nullable', 'string', 'max:1000'],
            'force' => ['sometimes', 'boolean'],
        ];
    }

    public function toDTO(?int $actorId, SuspensionSource $source = SuspensionSource::Admin): SuspendVmDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return SuspendVmDTO::fromArray($validated, $source, $actorId);
    }
}
