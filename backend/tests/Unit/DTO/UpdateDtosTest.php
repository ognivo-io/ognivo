<?php

declare(strict_types=1);

use App\DTO\Image\UpdateImageDTO;
use App\DTO\Network\UpdateIpPoolDTO;
use App\DTO\Vps\UpdateVpsPlanDTO;
use App\Support\Unchanged;

test('UpdateIpPoolDTO distinguishes omitted fields from explicit null', function (): void {
    $omitted = UpdateIpPoolDTO::fromArray(['name' => 'Updated']);

    expect($omitted->name)->toBe('Updated')
        ->and($omitted->gateway)->toBe(Unchanged::Value)
        ->and($omitted->description)->toBe(Unchanged::Value)
        ->and($omitted->excludedIps)->toBe(Unchanged::Value)
        ->and($omitted->ipVersion)->toBe(Unchanged::Value);

    $explicitNull = UpdateIpPoolDTO::fromArray([
        'gateway' => null,
        'description' => null,
        'excluded_ips' => [],
    ]);

    expect($explicitNull->name)->toBe(Unchanged::Value)
        ->and($explicitNull->gateway)->toBeNull()
        ->and($explicitNull->description)->toBeNull()
        ->and($explicitNull->excludedIps)->toBe([]);
});

test('UpdateVpsPlanDTO distinguishes omitted fields from explicit null', function (): void {
    $dto = UpdateVpsPlanDTO::fromArray([
        'name' => 'Pro',
        'description' => null,
    ]);

    expect($dto->name)->toBe('Pro')
        ->and($dto->slug)->toBe(Unchanged::Value)
        ->and($dto->description)->toBeNull()
        ->and($dto->sortOrder)->toBe(Unchanged::Value)
        ->and($dto->toPatchArray())->toBe([
            'name' => 'Pro',
            'description' => null,
        ]);
});

test('UpdateImageDTO tracks changed attributes and remote field changes', function (): void {
    $aliasOnly = UpdateImageDTO::fromArray(['alias' => 'Noble']);

    expect($aliasOnly->hasRemoteFieldChange())->toBeFalse()
        ->and($aliasOnly->toUpdateAttributes())->toBe(['alias' => 'Noble'])
        ->and($aliasOnly->hostIds)->toBe(Unchanged::Value);

    $withRemote = UpdateImageDTO::fromArray([
        'name' => 'ubuntu/24.04',
        'enabled' => false,
        'host_ids' => ['1', 2],
    ]);

    expect($withRemote->hasRemoteFieldChange())->toBeTrue()
        ->and($withRemote->toUpdateAttributes())->toBe([
            'name' => 'ubuntu/24.04',
            'enabled' => false,
        ])
        ->and($withRemote->hostIds)->toBe([1, 2]);

    $withNulls = UpdateImageDTO::fromArray([
        'name' => 'ubuntu/24.04',
        'protocol' => null,
        'os_type' => null,
    ]);

    expect($withNulls->protocol)->toBeNull()
        ->and($withNulls->osType)->toBeNull()
        ->and($withNulls->toUpdateAttributes())->toBe([
            'name' => 'ubuntu/24.04',
            'protocol' => '',
            'os_type' => '',
        ]);
});
