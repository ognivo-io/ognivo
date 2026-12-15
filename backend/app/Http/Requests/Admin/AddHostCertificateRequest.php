<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\DTO\Host\HostOnboardingDTO;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Form Request validating onboarding of a host node using a pre-trusted TLS certificate fingerprint.
 */
final class AddHostCertificateRequest extends FormRequest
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
            'address' => ['required', 'string', 'max:255'],
            'expected_fingerprint' => ['required', 'string', 'max:128'],
        ]);
    }

    public function toDTO(): HostOnboardingDTO
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return HostOnboardingDTO::fromArray($validated);
    }
}
