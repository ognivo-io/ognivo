<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Audit\AuditContext;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;

/**
 * API Resource transforming User entity.
 *
 * @property-read User $resource
 *
 * @mixin User
 */
final class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        $user = $this->resource;
        $auditContext = app(AuditContext::class);
        $isImpersonated = $request->attributes->get('is_impersonated') === true
            || $auditContext->getImpersonatorId() !== null
            || $auditContext->impersonatorIdFromRequest($request) !== null;

        $activeTwoFactor = $isImpersonated
            ? null
            : ($user->relationLoaded('activeTwoFactorMethod')
                ? $user->activeTwoFactorMethod
                : $user->activeTwoFactorMethod()->first());

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'status' => $user->status->getValue(),
            'status_reason' => $user->status_reason?->value,
            'project_name' => $user->project_name,
            'email_verified_at' => $user->email_verified_at?->toISOString(),
            'quota_group_id' => $user->quota_group_id,
            'two_factor_enabled' => $isImpersonated ? null : ($activeTwoFactor !== null),
            'two_factor_method' => $isImpersonated ? null : $activeTwoFactor?->method->value,
            'created_at' => $user->created_at?->toISOString(),
            'updated_at' => $user->updated_at?->toISOString(),
            'roles' => $this->whenLoaded('roles', fn (): mixed => $user->roles),
            'quota' => $this->whenLoaded('quota', fn (): ?UserQuotaResource => $user->quota !== null ? new UserQuotaResource($user->quota) : null),
            'quota_group' => $this->whenLoaded('quotaGroup', fn (): ?QuotaGroupResource => $user->quotaGroup !== null ? new QuotaGroupResource($user->quotaGroup) : null),
        ];
    }
}
