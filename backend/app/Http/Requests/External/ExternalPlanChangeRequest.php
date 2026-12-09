<?php

declare(strict_types=1);

namespace App\Http\Requests\External;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Form Request validating external integration plan-change submissions.
 */
final class ExternalPlanChangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->get('service_token') !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'vps_plan_id' => ['required', 'integer', 'exists:vps_plans,id'],
        ];
    }
}
