<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\DTO\Host\HostOnboardingDTO;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Form Request validating onboarding of a host node using a single-use trust token.
 */
final class ConnectHostTokenRequest extends FormRequest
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
        return HostOnboardingRules::rules([
            'name' => ['required', 'string', 'max:255', 'unique:hosts,name'],
            'token' => ['required', 'string'],
        ]);
    }

    public function toDTO(): HostOnboardingDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return HostOnboardingDTO::fromArray($validated);
    }
}
