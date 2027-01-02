<?php

declare(strict_types=1);

use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');
});

it('returns registration_verification_enabled default and metrics fields', function (): void {
    $response = $this->actingAs($this->admin)->getJson('/api/v1/admin/settings');

    $response->assertOk()
        ->assertJsonPath('settings.registration_verification_enabled', true)
        ->assertJsonStructure([
            'settings' => [
                'registration_enabled',
                'registration_verification_enabled',
                'metrics_enabled',
                'metrics_interval_seconds',
                'metrics_retention_days',
            ],
        ]);
});

it('updates registration_verification_enabled and metrics settings without touching smtp', function (): void {
    SystemSetting::updateOrCreate(
        ['key' => 'smtp_settings'],
        ['value' => [
            'enabled' => true,
            'host' => 'smtp.ognivo-cloud.io',
            'port' => 587,
            'encryption' => 'tls',
            'username' => 'mailer',
            'password' => '',
            'from_address' => 'noreply@ognivo-cloud.io',
            'from_name' => 'Ognivo',
        ]]
    );

    $response = $this->actingAs($this->admin)->putJson('/api/v1/admin/settings', [
        'registration_verification_enabled' => false,
        'metrics_enabled' => false,
        'metrics_interval_seconds' => 120,
    ]);

    $response->assertOk()
        ->assertJsonPath('settings.registration_verification_enabled', false)
        ->assertJsonPath('settings.metrics_enabled', false)
        ->assertJsonPath('settings.metrics_interval_seconds', 120)
        ->assertJsonPath('settings.smtp.enabled', true)
        ->assertJsonPath('settings.smtp.host', 'smtp.ognivo-cloud.io');

    expect(SystemSetting::isRegistrationVerificationEnabled())->toBeFalse();
});

it('rejects metrics_interval_seconds outside 30-300 range', function (int $invalidInterval): void {
    $this->actingAs($this->admin)->putJson('/api/v1/admin/settings', [
        'metrics_interval_seconds' => $invalidInterval,
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['metrics_interval_seconds']);
})->with([10, 29, 301, 600]);
