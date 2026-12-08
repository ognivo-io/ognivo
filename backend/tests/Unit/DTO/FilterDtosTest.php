<?php

declare(strict_types=1);

use App\DTO\Image\ImageFilterDTO;
use App\DTO\Network\IpAllocationFilterDTO;
use App\DTO\Network\IpPoolFilterDTO;
use App\DTO\Vm\VmFilterDTO;
use Illuminate\Http\Request;

test('IpPoolFilterDTO clamps per_page and preserves host_id', function (): void {
    $dto = IpPoolFilterDTO::fromRequest(Request::create('/admin/ip-pools', 'GET', [
        'host_id' => '4',
        'per_page' => '500',
    ]));

    expect($dto->hostId)->toBe(4)
        ->and($dto->perPage)->toBe(100);

    $defaults = IpPoolFilterDTO::fromRequest(Request::create('/admin/ip-pools', 'GET'));
    expect($defaults->hostId)->toBeNull()
        ->and($defaults->perPage)->toBe(15);
});

test('IpAllocationFilterDTO normalizes blank search and preserves defaults', function (): void {
    $dto = IpAllocationFilterDTO::fromRequest(Request::create('/admin/ip-pools/1/addresses', 'GET', [
        'state' => 'allocated',
        'search' => '   ',
        'page' => '2',
        'per_page' => '25',
    ]));

    expect($dto->state)->toBe('allocated')
        ->and($dto->search)->toBeNull()
        ->and($dto->page)->toBe(2)
        ->and($dto->perPage)->toBe(25);
});

test('ImageFilterDTO preserves falsy enabled=0 and normalizes tenant instance_type=vm', function (): void {
    $cursor = base64_encode((string) json_encode(['id' => 42]));
    $adminDto = ImageFilterDTO::fromAdminRequest(Request::create('/admin/images', 'GET', [
        'enabled' => '0',
        'cursor' => $cursor,
        'host_id' => '3',
        'attachment' => 'attached',
    ]));

    expect($adminDto->enabled)->toBeFalse()
        ->and($adminDto->hasCatalogFilters())->toBeTrue()
        ->and($adminDto->cursorId)->toBe(42)
        ->and($adminDto->hostId)->toBe(3)
        ->and($adminDto->attachment)->toBe('attached');

    $tenantDto = ImageFilterDTO::fromTenantRequest(Request::create('/images', 'GET', [
        'host_id' => '2',
        'instance_type' => 'vm',
    ]));

    expect($tenantDto->hostId)->toBe(2)
        ->and($tenantDto->instanceType)->toBe('virtual-machine');
});

test('VmFilterDTO ignores user_id for non-admin callers', function (): void {
    $request = Request::create('/vms', 'GET', [
        'user_id' => '99',
        'host_id' => '2',
        'status' => 'running',
        'instance_type' => 'container',
        'search' => 'web',
        'per_page' => '25',
    ]);

    $tenantDto = VmFilterDTO::fromRequest($request, false);
    $adminDto = VmFilterDTO::fromRequest($request, true);

    expect($tenantDto->userId)->toBeNull()
        ->and($tenantDto->hostId)->toBe(2)
        ->and($tenantDto->status)->toBe('running')
        ->and($tenantDto->instanceType)->toBe('container')
        ->and($tenantDto->search)->toBe('web')
        ->and($tenantDto->perPage)->toBe(25)
        ->and($adminDto->userId)->toBe(99);
});
