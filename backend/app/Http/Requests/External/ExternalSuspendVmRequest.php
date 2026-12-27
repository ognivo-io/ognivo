<?php

declare(strict_types=1);

namespace App\Http\Requests\External;

use App\DTO\Vm\SuspendVmDTO;
use App\Enums\SuspensionSource;
use App\Enums\Vm\VmSuspensionReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Form Request validating external integration suspension of a virtual machine.
 */
final class ExternalSuspendVmRequest extends FormRequest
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

    public function toDTO(?int $actorId = null, SuspensionSource $source = SuspensionSource::External): SuspendVmDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return SuspendVmDTO::fromArray($validated, $source, $actorId);
    }
}
