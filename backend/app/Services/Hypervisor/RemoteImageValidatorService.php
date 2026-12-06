<?php

declare(strict_types=1);

namespace App\Services\Hypervisor;

use App\Enums\Image\OsType;
use App\Services\Hypervisor\GuestOs\GuestOsResolver;
use App\ValueObjects\Image\RemoteImageValidationResult;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Validates OS image entries against remote image servers supporting simplestreams and Incus/LXD protocols.
 */
final class RemoteImageValidatorService
{
    private const int CATALOG_CACHE_TTL_SECONDS = 3600;

    private const int HTTP_TIMEOUT_SECONDS = 5;

    /**
     * Item `ftype` values that indicate container rootfs availability in simplestreams.
     *
     * @var list<string>
     */
    private const array CONTAINER_ITEM_FTYPES = [
        'squashfs',
        'root.tar.xz',
        'root.tar.gz',
    ];

    /**
     * Item `ftype` values that indicate KVM virtual-machine disk availability in simplestreams.
     *
     * @var list<string>
     */
    private const array VM_ITEM_FTYPES = [
        'disk-kvm.img',
        'disk1.img',
        'uefi1.img',
    ];

    /**
     * Official upstream hosts whose VM images are expected to bundle `incus-agent`.
     *
     * @var list<string>
     */
    private const array TRUSTED_AGENT_HOSTS = [
        'images.linuxcontainers.org',
        'cloud-images.ubuntu.com',
    ];

    /**
     * Supported instance types for per-type catalog discovery.
     *
     * @var list<string>
     */
    private const array INSTANCE_TYPES = [
        'container',
        'virtual-machine',
    ];

    public function __construct(
        private readonly GuestOsResolver $guestOsResolver = new GuestOsResolver,
    ) {}

    /**
     * Validate that an image alias exists on the specified remote image server.
     */
    public function validate(
        string $source,
        string $imageName,
        string $protocol = 'simplestreams',
        OsType|string|null $osType = null,
    ): RemoteImageValidationResult {
        $cleanAlias = $this->normalizeAlias($imageName);

        if ($cleanAlias === '') {
            return RemoteImageValidationResult::failure('Image name cannot be empty.');
        }

        $normalizedProtocol = strtolower(trim($protocol));

        if ($normalizedProtocol === 'simplestreams' || $normalizedProtocol === '') {
            return $this->validateSimplestreams($source, $cleanAlias);
        }

        if ($normalizedProtocol === 'incus' || $normalizedProtocol === 'lxd') {
            return $this->validateIncus($source, $cleanAlias);
        }

        return RemoteImageValidationResult::failure(
            "Unsupported image protocol '{$normalizedProtocol}'. Supported protocols: simplestreams, incus, lxd."
        );
    }

    /**
     * Strip leading CLI remote prefix (e.g. 'images:debian/12' -> 'debian/12').
     */
    private function normalizeAlias(string $imageName): string
    {
        $cleanAlias = trim($imageName);

        if (preg_match('/^[a-z0-9_-]+:([a-z0-9_.-]+\/.+)$/i', $cleanAlias, $matches) === 1) {
            return $matches[1];
        }

        return $cleanAlias;
    }

    private function normalizeSourceUrl(string $source): ?string
    {
        $trimmed = trim($source);

        if (filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        return rtrim($trimmed, '/');
    }

    private function validateSimplestreams(
        string $source,
        string $cleanAlias,
    ): RemoteImageValidationResult {
        $normalizedSource = $this->normalizeSourceUrl($source);

        if ($normalizedSource === null) {
            return RemoteImageValidationResult::failure("Invalid source URL '{$source}'.");
        }

        $cacheKey = 'simplestreams:catalog:'.md5($normalizedSource);

        try {
            /** @var array<string, mixed> $catalog */
            $catalog = Cache::remember(
                $cacheKey,
                self::CATALOG_CACHE_TTL_SECONDS,
                fn (): array => $this->fetchSimplestreamsCatalog($normalizedSource)
            );
        } catch (Throwable $e) {
            return RemoteImageValidationResult::failure(
                "Failed to connect to remote simplestreams server '{$normalizedSource}': ".$e->getMessage()
            );
        }

        if (! is_array($catalog['products'] ?? null)) {
            return RemoteImageValidationResult::failure(
                "Image alias '{$cleanAlias}' was not found on remote simplestreams server '{$normalizedSource}'."
            );
        }

        ['baseAlias' => $baseAlias, 'requestedVariant' => $requestedVariant] = $this->parseRequestedVariant($cleanAlias);

        $primaryCandidates = $requestedVariant !== null
            ? [$cleanAlias]
            : [$cleanAlias, $cleanAlias.'/default'];

        $cloudSiblingAlias = $baseAlias.'/cloud';

        /** @var list<string> $architectures */
        $architectures = [];
        /** @var list<array{product: array<string, mixed>, ftypes: list<string>, variant: ?string, isCloud: bool}> $primaryMatches */
        $primaryMatches = [];
        /** @var list<array{product: array<string, mixed>, ftypes: list<string>, variant: ?string, isCloud: bool}> $cloudMatches */
        $cloudMatches = [];

        foreach ($catalog['products'] as $product) {
            if (! is_array($product)) {
                continue;
            }

            $aliasesRaw = $product['aliases'] ?? null;
            if (! is_string($aliasesRaw) || $aliasesRaw === '') {
                continue;
            }

            $productAliases = array_map('trim', explode(',', $aliasesRaw));
            $matchedPrimary = $this->matchesAnyAlias($primaryCandidates, $productAliases);
            $matchedCloudAlias = $this->matchesAnyAlias([$cloudSiblingAlias], $productAliases);

            if (! $matchedPrimary && ($requestedVariant === 'cloud' || ! $matchedCloudAlias)) {
                continue;
            }

            /** @var array<string, mixed> $typedProduct */
            $typedProduct = $product;
            $variant = $this->extractProductVariant($typedProduct);
            $entry = [
                'product' => $typedProduct,
                'ftypes' => $this->extractProductFtypes($typedProduct),
                'variant' => $variant,
                'isCloud' => $variant === 'cloud' || $matchedCloudAlias,
            ];

            if ($matchedPrimary) {
                $primaryMatches[] = $entry;
                $arch = $typedProduct['arch'] ?? null;

                if (is_string($arch) && $arch !== '' && ! in_array($arch, $architectures, true)) {
                    $architectures[] = $arch;
                }
            } else {
                $cloudMatches[] = $entry;
            }
        }

        if ($primaryMatches === []) {
            return RemoteImageValidationResult::failure(
                "Image alias '{$cleanAlias}' was not found on remote simplestreams server '{$normalizedSource}'."
            );
        }

        $types = $this->buildSimplestreamsTypes(
            primaryMatches: $primaryMatches,
            cloudMatches: $cloudMatches,
            cleanAlias: $cleanAlias,
            baseAlias: $baseAlias,
            requestedVariant: $requestedVariant,
            normalizedSource: $normalizedSource,
        );

        return RemoteImageValidationResult::success(
            $cleanAlias,
            $architectures,
            ['source' => $normalizedSource],
            $types,
        );
    }

    /**
     * Split a normalized alias into its base alias (without `/default` or `/cloud`) and requested variant.
     *
     * @return array{baseAlias: string, requestedVariant: ?string}
     */
    private function parseRequestedVariant(string $cleanAlias): array
    {
        if (str_ends_with($cleanAlias, '/default')) {
            return [
                'baseAlias' => substr($cleanAlias, 0, -strlen('/default')),
                'requestedVariant' => 'default',
            ];
        }

        if (str_ends_with($cleanAlias, '/cloud')) {
            return [
                'baseAlias' => substr($cleanAlias, 0, -strlen('/cloud')),
                'requestedVariant' => 'cloud',
            ];
        }

        return [
            'baseAlias' => $cleanAlias,
            'requestedVariant' => null,
        ];
    }

    /**
     * Build per-type capability discovery entries for simplestreams products.
     *
     * @param  list<array{product: array<string, mixed>, ftypes: list<string>, variant: ?string, isCloud: bool}>  $primaryMatches
     * @param  list<array{product: array<string, mixed>, ftypes: list<string>, variant: ?string, isCloud: bool}>  $cloudMatches
     * @return array<string, array<string, mixed>>
     */
    private function buildSimplestreamsTypes(
        array $primaryMatches,
        array $cloudMatches,
        string $cleanAlias,
        string $baseAlias,
        ?string $requestedVariant,
        string $normalizedSource,
    ): array {
        $types = [];

        foreach (self::INSTANCE_TYPES as $instanceType) {
            $primaryForType = array_values(array_filter(
                $primaryMatches,
                fn (array $entry): bool => $this->supportsInstanceType($entry['ftypes'], $instanceType)
            ));
            $cloudForType = array_values(array_filter(
                $cloudMatches,
                fn (array $entry): bool => $this->supportsInstanceType($entry['ftypes'], $instanceType)
            ));

            $allForType = array_merge($primaryForType, $cloudForType);
            $available = $allForType !== [];

            $defaultVariantExists = false;
            $cloudVariantExists = false;
            /** @var array<string, string> $requirements */
            $requirements = [];
            /** @var list<string> $ftypes */
            $ftypes = [];
            /** @var list<string> $variants */
            $variants = [];
            $os = null;
            $release = null;

            foreach ($allForType as $entry) {
                if ($entry['isCloud']) {
                    $cloudVariantExists = true;
                } else {
                    $defaultVariantExists = true;
                }

                $requirements = array_merge($requirements, $this->extractProductRequirements($entry['product']));

                foreach ($entry['ftypes'] as $ftype) {
                    if (! in_array($ftype, $ftypes, true)) {
                        $ftypes[] = $ftype;
                    }
                }

                if ($entry['variant'] !== null && ! in_array($entry['variant'], $variants, true)) {
                    $variants[] = $entry['variant'];
                }

                if ($os === null && is_string($entry['product']['os'] ?? null) && $entry['product']['os'] !== '') {
                    $os = $entry['product']['os'];
                }

                if ($release === null && is_string($entry['product']['release'] ?? null) && $entry['product']['release'] !== '') {
                    $release = $entry['product']['release'];
                }
            }

            $suggestedHasCloudInit = $available && ($cloudVariantExists || $requestedVariant === 'cloud');
            $effectiveVariant = $suggestedHasCloudInit
                ? 'cloud'
                : $this->resolveEffectiveVariant($primaryForType, $requestedVariant);

            $types[$instanceType] = $this->buildTypeCapabilityEntry(
                instanceType: $instanceType,
                available: $available,
                defaultVariantExists: $defaultVariantExists,
                cloudVariantExists: $cloudVariantExists,
                requirements: $requirements,
                suggestedHasCloudInit: $suggestedHasCloudInit,
                suggestedCloudInitAliasOverride: $available && $cloudVariantExists && $requestedVariant !== 'cloud'
                    ? $baseAlias.'/cloud'
                    : null,
                normalizedSource: $normalizedSource,
                osLookupHint: $cleanAlias,
                effectiveVariant: $effectiveVariant,
                discoveredMetadata: [
                    'ftypes' => $ftypes,
                    'variants' => $variants,
                    'requirements' => $requirements,
                    'os' => $os,
                    'release' => $release,
                ],
            );
        }

        return $types;
    }

    /**
     * @param  list<array{product: array<string, mixed>, ftypes: list<string>, variant: ?string, isCloud: bool}>  $primaryForType
     */
    private function resolveEffectiveVariant(
        array $primaryForType,
        ?string $requestedVariant,
    ): ?string {
        foreach ($primaryForType as $entry) {
            if ($entry['variant'] !== null) {
                return $entry['variant'];
            }
        }

        return $requestedVariant;
    }

    /**
     * Build a normalized capability discovery entry for a single instance type.
     *
     * @param  array<string, string>  $requirements
     * @param  array<string, mixed>  $discoveredMetadata
     * @return array<string, mixed>
     */
    private function buildTypeCapabilityEntry(
        string $instanceType,
        bool $available,
        bool $defaultVariantExists,
        bool $cloudVariantExists,
        array $requirements,
        bool $suggestedHasCloudInit,
        ?string $suggestedCloudInitAliasOverride,
        string $normalizedSource,
        string $osLookupHint,
        ?string $effectiveVariant,
        array $discoveredMetadata,
    ): array {
        $agentRequiresCdrom = $instanceType === 'virtual-machine'
            && ($requirements['cdrom_agent'] ?? null) === 'true';

        $suggestedHasAgent = $instanceType === 'virtual-machine'
            ? ($available && $this->isTrustedAgentSource($normalizedSource) ? true : null)
            : false;

        $suggestedDefaultUser = $available
            ? $this->guestOsResolver->suggestDefaultUser($osLookupHint, $effectiveVariant, $normalizedSource)
            : null;

        $suggestedSshServer = $available && $this->guestOsResolver->resolveKnown($osLookupHint)?->sshInstallSpec() !== null
            ? 'install'
            : null;

        return [
            'available' => $available,
            'default_variant_exists' => $defaultVariantExists,
            'cloud_variant_exists' => $cloudVariantExists,
            'requirements' => $requirements,
            'agent_requires_cdrom' => $agentRequiresCdrom,
            'suggested_has_cloud_init' => $suggestedHasCloudInit,
            'suggested_cloud_init_alias_override' => $suggestedCloudInitAliasOverride,
            'suggested_has_agent' => $suggestedHasAgent,
            'suggested_default_user' => $suggestedDefaultUser,
            'suggested_ssh_server' => $suggestedSshServer,
            'discovered_metadata' => $discoveredMetadata,
        ];
    }

    /**
     * @param  list<string>  $ftypes
     */
    private function supportsInstanceType(array $ftypes, string $instanceType): bool
    {
        $requiredFtypes = $instanceType === 'container'
            ? self::CONTAINER_ITEM_FTYPES
            : self::VM_ITEM_FTYPES;

        foreach ($ftypes as $ftype) {
            if (in_array($ftype, $requiredFtypes, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extract unique `ftype` values from the latest version's `items` map of a simplestreams product.
     *
     * @param  array<string, mixed>  $product
     * @return list<string>
     */
    private function extractProductFtypes(array $product): array
    {
        $versions = $product['versions'] ?? null;
        if (! is_array($versions) || $versions === []) {
            return [];
        }

        $sortableVersions = $versions;
        ksort($sortableVersions, SORT_STRING);

        $latestItems = null;
        foreach (array_reverse($sortableVersions, true) as $versionData) {
            if (is_array($versionData) && is_array($versionData['items'] ?? null)) {
                $latestItems = $versionData['items'];
                break;
            }
        }

        if ($latestItems === null) {
            return [];
        }

        /** @var list<string> $ftypes */
        $ftypes = [];
        foreach ($latestItems as $item) {
            if (! is_array($item)) {
                continue;
            }

            $ftype = $item['ftype'] ?? null;
            if (is_string($ftype) && $ftype !== '' && ! in_array($ftype, $ftypes, true)) {
                $ftypes[] = $ftype;
            }
        }

        return $ftypes;
    }

    /**
     * Extract stringified product requirements from a simplestreams product entry.
     *
     * @param  array<string, mixed>  $product
     * @return array<string, string>
     */
    private function extractProductRequirements(array $product): array
    {
        $rawRequirements = $product['requirements'] ?? null;
        if (! is_array($rawRequirements)) {
            return [];
        }

        /** @var array<string, string> $requirements */
        $requirements = [];
        foreach ($rawRequirements as $key => $value) {
            if (is_string($key) && $key !== '' && is_scalar($value)) {
                $requirements[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
        }

        return $requirements;
    }

    /**
     * @param  array<string, mixed>  $product
     */
    private function extractProductVariant(array $product): ?string
    {
        $variant = $product['variant'] ?? null;
        if (! is_string($variant)) {
            return null;
        }

        $normalized = strtolower(trim($variant));

        return $normalized !== '' ? $normalized : null;
    }

    private function isTrustedAgentSource(string $normalizedSource): bool
    {
        $host = parse_url($normalizedSource, PHP_URL_HOST);

        return is_string($host) && in_array(strtolower($host), self::TRUSTED_AGENT_HOSTS, true);
    }

    /**
     * Fetch and decode the simplestreams image downloads catalog from the remote server.
     *
     * @return array<string, mixed>
     */
    private function fetchSimplestreamsCatalog(string $source): array
    {
        /** @var Response $indexResponse */
        $indexResponse = Http::timeout(self::HTTP_TIMEOUT_SECONDS)
            ->get($source.'/streams/v1/index.json');

        if (! $indexResponse->successful()) {
            /** @var Response $directResponse */
            $directResponse = Http::timeout(self::HTTP_TIMEOUT_SECONDS)
                ->get($source.'/streams/v1/images.json');

            return $this->decodeCatalogResponse($directResponse);
        }

        $imagesPath = $this->extractImageDownloadsPath($indexResponse->json()) ?? 'streams/v1/images.json';
        /** @var Response $imagesResponse */
        $imagesResponse = Http::timeout(self::HTTP_TIMEOUT_SECONDS)
            ->get($source.'/'.ltrim($imagesPath, '/'));

        return $this->decodeCatalogResponse($imagesResponse);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeCatalogResponse(Response $response): array
    {
        if (! $response->successful()) {
            throw new RuntimeException("HTTP {$response->status()} fetching simplestreams catalog.");
        }

        $decoded = $response->json();
        if (! is_array($decoded)) {
            throw new RuntimeException('Invalid JSON payload from simplestreams images catalog.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function extractImageDownloadsPath(mixed $indexData): ?string
    {
        if (! is_array($indexData) || ! is_array($indexData['index'] ?? null)) {
            return null;
        }

        foreach ($indexData['index'] as $stream) {
            if (! is_array($stream)) {
                continue;
            }

            $datatype = $stream['datatype'] ?? null;
            $path = $stream['path'] ?? null;

            if ($datatype === 'image-downloads' && is_string($path) && $path !== '') {
                return $path;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $candidates
     * @param  list<string>  $productAliases
     */
    private function matchesAnyAlias(array $candidates, array $productAliases): bool
    {
        foreach ($candidates as $candidate) {
            if (in_array($candidate, $productAliases, true)) {
                return true;
            }
        }

        return false;
    }

    private function validateIncus(string $source, string $cleanAlias): RemoteImageValidationResult
    {
        $normalizedSource = $this->normalizeSourceUrl($source);

        if ($normalizedSource === null) {
            return RemoteImageValidationResult::failure("Invalid source URL '{$source}'.");
        }

        try {
            /** @var Response $response */
            $response = Http::timeout(self::HTTP_TIMEOUT_SECONDS)
                ->get($normalizedSource.'/1.0/images/aliases/'.rawurlencode($cleanAlias));
        } catch (Throwable $e) {
            return RemoteImageValidationResult::failure(
                "Failed to connect to remote Incus/LXD server '{$normalizedSource}': ".$e->getMessage()
            );
        }

        if ($response->status() === 200) {
            $target = $response->json('metadata.target');

            if (is_string($target) && $target !== '') {
                $aliasType = $response->json('metadata.type');
                $resolvedAliasType = is_string($aliasType) && in_array($aliasType, self::INSTANCE_TYPES, true)
                    ? $aliasType
                    : null;

                return $this->buildIncusValidationResult(
                    normalizedSource: $normalizedSource,
                    cleanAlias: $cleanAlias,
                    target: $target,
                    aliasType: $resolvedAliasType,
                );
            }
        }

        if ($response->status() === 404) {
            return RemoteImageValidationResult::failure(
                "Image alias '{$cleanAlias}' was not found on remote Incus/LXD server '{$normalizedSource}'."
            );
        }

        return RemoteImageValidationResult::failure(
            'Failed to verify image on remote Incus server: '.$response->body()
        );
    }

    /**
     * Inspect `GET /1.0/images/{target}` on best-effort basis and assemble Incus validation result.
     */
    private function buildIncusValidationResult(
        string $normalizedSource,
        string $cleanAlias,
        string $target,
        ?string $aliasType,
    ): RemoteImageValidationResult {
        $imageMetadata = $this->fetchIncusImageMetadata($normalizedSource, $target);

        $resolvedType = $aliasType;
        if (
            is_array($imageMetadata)
            && is_string($imageMetadata['type'] ?? null)
            && in_array($imageMetadata['type'], self::INSTANCE_TYPES, true)
        ) {
            $resolvedType = $imageMetadata['type'];
        }

        /** @var list<string> $architectures */
        $architectures = [];
        $architecture = is_array($imageMetadata) ? ($imageMetadata['architecture'] ?? null) : null;
        if (is_string($architecture) && $architecture !== '') {
            $architectures[] = $architecture;
        }

        /** @var array<string, mixed> $properties */
        $properties = is_array($imageMetadata) && is_array($imageMetadata['properties'] ?? null)
            ? $imageMetadata['properties']
            : [];

        /** @var array<string, mixed> $resultMetadata */
        $resultMetadata = ['target' => $target];
        if ($resolvedType !== null) {
            $resultMetadata['type'] = $resolvedType;
        }
        if ($properties !== []) {
            $resultMetadata['properties'] = $properties;
        }

        if ($resolvedType === null) {
            return RemoteImageValidationResult::success($cleanAlias, $architectures, $resultMetadata);
        }

        $types = $this->buildIncusTypes(
            resolvedType: $resolvedType,
            normalizedSource: $normalizedSource,
            cleanAlias: $cleanAlias,
            imageMetadata: $imageMetadata ?? [],
            properties: $properties,
        );

        return RemoteImageValidationResult::success($cleanAlias, $architectures, $resultMetadata, $types);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchIncusImageMetadata(string $normalizedSource, string $target): ?array
    {
        try {
            /** @var Response $imageResponse */
            $imageResponse = Http::timeout(self::HTTP_TIMEOUT_SECONDS)
                ->get($normalizedSource.'/1.0/images/'.rawurlencode($target));

            if ($imageResponse->status() !== 200) {
                return null;
            }

            $metadata = $imageResponse->json('metadata');

            if (! is_array($metadata)) {
                return null;
            }

            /** @var array<string, mixed> $metadata */
            return $metadata;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $imageMetadata
     * @param  array<string, mixed>  $properties
     * @return array<string, array<string, mixed>>
     */
    private function buildIncusTypes(
        string $resolvedType,
        string $normalizedSource,
        string $cleanAlias,
        array $imageMetadata,
        array $properties,
    ): array {
        $os = is_string($properties['os'] ?? null) && $properties['os'] !== '' ? $properties['os'] : null;
        $release = is_string($properties['release'] ?? null) && $properties['release'] !== '' ? $properties['release'] : null;
        $variant = is_string($properties['variant'] ?? null) && $properties['variant'] !== ''
            ? strtolower(trim($properties['variant']))
            : null;
        $propertyType = is_string($properties['type'] ?? null) && $properties['type'] !== '' ? $properties['type'] : null;

        /** @var array<string, string> $requirements */
        $requirements = [];
        foreach ($properties as $key => $value) {
            if (str_starts_with($key, 'requirements.') && is_scalar($value)) {
                $requirementName = substr($key, strlen('requirements.'));
                if ($requirementName !== '') {
                    $requirements[$requirementName] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
                }
            }
        }

        $osLookupHint = $this->resolveIncusOsHint($cleanAlias, $imageMetadata, $os);
        $types = [];

        foreach (self::INSTANCE_TYPES as $instanceType) {
            $isMatch = $instanceType === $resolvedType;
            $isCloud = $isMatch && $variant === 'cloud';

            $types[$instanceType] = $this->buildTypeCapabilityEntry(
                instanceType: $instanceType,
                available: $isMatch,
                defaultVariantExists: $isMatch && ! $isCloud,
                cloudVariantExists: $isCloud,
                requirements: $isMatch ? $requirements : [],
                suggestedHasCloudInit: $isCloud,
                suggestedCloudInitAliasOverride: null,
                normalizedSource: $normalizedSource,
                osLookupHint: $osLookupHint,
                effectiveVariant: $isMatch ? $variant : null,
                discoveredMetadata: $isMatch
                    ? [
                        'ftypes' => $propertyType !== null ? [$propertyType] : [],
                        'variants' => $variant !== null ? [$variant] : [],
                        'requirements' => $requirements,
                        'os' => $os,
                        'release' => $release,
                        'properties' => $properties,
                    ]
                    : [
                        'ftypes' => [],
                        'variants' => [],
                        'requirements' => [],
                        'os' => null,
                        'release' => null,
                        'properties' => [],
                    ],
            );
        }

        return $types;
    }

    /**
     * @param  array<string, mixed>  $imageMetadata
     */
    private function resolveIncusOsHint(string $cleanAlias, array $imageMetadata, ?string $os): string
    {
        if ($this->guestOsResolver->resolveKnown($cleanAlias) !== null) {
            return $cleanAlias;
        }

        $updateSource = $imageMetadata['update_source'] ?? null;
        if (is_array($updateSource) && is_string($updateSource['alias'] ?? null) && $updateSource['alias'] !== '') {
            if ($this->guestOsResolver->resolveKnown($updateSource['alias']) !== null) {
                return $updateSource['alias'];
            }
        }

        if ($os !== null && $this->guestOsResolver->resolveKnown($os) !== null) {
            return $os;
        }

        return $cleanAlias;
    }
}
