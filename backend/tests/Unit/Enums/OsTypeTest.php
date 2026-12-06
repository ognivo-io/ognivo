<?php

declare(strict_types=1);

use App\Enums\Image\OsType;
use App\Models\Image;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('OsType exposes expected cases and tolerant mapping', function (): void {
    expect(OsType::values())->toBe(['linux', 'windows', 'bsd', 'other'])
        ->and(OsType::Linux->isLinux())->toBeTrue()
        ->and(OsType::Windows->isLinux())->toBeFalse()
        ->and(OsType::fromTolerant('linux'))->toBe(OsType::Linux)
        ->and(OsType::fromTolerant('windows'))->toBe(OsType::Windows)
        ->and(OsType::fromTolerant('bsd'))->toBe(OsType::Bsd)
        ->and(OsType::fromTolerant('unknown-os'))->toBe(OsType::Other)
        ->and(OsType::fromTolerant(null))->toBe(OsType::Other);
});

test('TolerantOsTypeCast reads unknown DB values as Other while preserving raw string writes', function (): void {
    $image = Image::factory()->create(['os_type' => 'custom-filter-value']);

    expect($image->os_type)->toBe(OsType::Other)
        ->and(DB::table('images')->where('id', $image->id)->value('os_type'))->toBe('custom-filter-value');
});
