<?php

declare(strict_types=1);

namespace App\DTO\Image;

use App\Support\Cast;
use Illuminate\Http\Request;

/**
 * Immutable filter DTO for admin and tenant OS image catalog queries.
 */
final readonly class ImageFilterDTO
{
    public function __construct(
        public ?string $search = null,
        public ?string $osType = null,
        public ?string $protocol = null,
        public ?bool $enabled = null,
        public ?int $hostId = null,
        public string $attachment = 'all',
        public ?int $cursorId = null,
        public int $perPage = 50,
        public ?string $instanceType = null,
    ) {}

    public static function fromAdminRequest(Request $request): self
    {
        $cursorId = null;
        if ($request->filled('cursor')) {
            $cursor = Cast::string($request->input('cursor'));
            $decodedJson = (string) base64_decode($cursor, true);
            /** @var array{id: int|string} $decoded */
            $decoded = json_decode($decodedJson, true, 512, JSON_THROW_ON_ERROR);
            $cursorId = (int) $decoded['id'];
        }

        $hasEnabled = $request->has('enabled') && $request->input('enabled') !== '' && $request->input('enabled') !== null;

        return new self(
            search: $request->filled('search') ? Cast::string($request->input('search')) : null,
            osType: $request->filled('os_type') ? Cast::string($request->input('os_type')) : null,
            protocol: $request->filled('protocol') ? Cast::string($request->input('protocol')) : null,
            enabled: $hasEnabled ? $request->boolean('enabled') : null,
            hostId: $request->filled('host_id') ? $request->integer('host_id') : null,
            attachment: Cast::string($request->input('attachment', 'all')),
            cursorId: $cursorId,
            perPage: max(1, min(100, $request->integer('per_page', 50))),
        );
    }

    public static function fromTenantRequest(Request $request): self
    {
        $instanceType = null;
        if ($request->filled('instance_type')) {
            $rawType = $request->string('instance_type')->value();
            $instanceType = $rawType === 'vm' ? 'virtual-machine' : $rawType;
        }

        return new self(
            hostId: $request->filled('host_id') ? $request->integer('host_id') : null,
            instanceType: $instanceType,
        );
    }

    public function hasCatalogFilters(): bool
    {
        return $this->search !== null
            || $this->osType !== null
            || $this->protocol !== null
            || $this->enabled !== null;
    }
}
