<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\SshKey;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;

/**
 * API Resource transforming an SSH public key owned by a tenant.
 *
 * @property-read SshKey $resource
 *
 * @mixin SshKey
 */
final class SshKeyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        $sshKey = $this->resource;

        return [
            'id' => $sshKey->id,
            'name' => $sshKey->name,
            'fingerprint' => $sshKey->fingerprint,
            'public_key' => $sshKey->public_key,
            'created_at' => $sshKey->created_at?->toISOString(),
            'updated_at' => $sshKey->updated_at?->toISOString(),
        ];
    }
}
