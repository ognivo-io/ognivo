<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ServiceToken;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;

/**
 * JSON Resource for administrative ServiceToken views (never exposes token_hash or plain-text secrets).
 *
 * @mixin ServiceToken
 */
final class ServiceTokenResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        $status = match (true) {
            $this->isRevoked() => 'revoked',
            $this->isExpired() => 'expired',
            default => 'active',
        };

        return [
            'id' => $this->id,
            'name' => $this->name,
            'token_prefix' => $this->token_prefix,
            'description' => $this->description,
            'abilities' => $this->abilities,
            'rate_limit_per_minute' => $this->rate_limit_per_minute,
            'status' => $status,
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'revoked_at' => $this->revoked_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'created_by_user_id' => $this->created_by_user_id,
            'revoked_by_user_id' => $this->revoked_by_user_id,
        ];
    }
}
