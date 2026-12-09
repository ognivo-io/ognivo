<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\Cast;
use App\Support\Security\WebhookUrlGuard;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Form Request validating partial updates to a webhook endpoint.
 */
final class UpdateWebhookEndpointRequest extends FormRequest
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
            'name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'url' => [
                'sometimes',
                'required',
                'url',
                'max:500',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    $error = WebhookUrlGuard::validate(Cast::string($value));
                    if ($error !== null) {
                        $fail($error);
                    }
                },
            ],
            'subscribed_events' => ['sometimes', 'required', 'array', 'min:1'],
            'subscribed_events.*' => ['required', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
