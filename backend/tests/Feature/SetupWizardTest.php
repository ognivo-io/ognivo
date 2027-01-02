<?php

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Models\AuditLog;
use App\Models\SystemSetting;
use App\Models\User;
use App\Notifications\QueuedVerifyEmailNotification;
use App\States\User\Active;
use App\States\User\Pending;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function clearSetupState(): void
{
    SystemSetting::query()
        ->whereIn('key', ['setup.completed_at', 'setup.dismissed_at'])
        ->delete();
}

function createAdminUser(): User
{
    $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['status' => Active::class]);
    $admin->assignRole($role);

    return $admin;
}

function createCustomerUser(): User
{
    $role = Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    $customer = User::factory()->create(['status' => Active::class]);
    $customer->assignRole($role);

    return $customer;
}

it('requires authentication and admin role for setup endpoints', function (): void {
    $this->getJson('/api/v1/admin/setup')->assertUnauthorized();
    $this->postJson('/api/v1/admin/setup/complete')->assertUnauthorized();
    $this->postJson('/api/v1/admin/setup/dismiss')->assertUnauthorized();

    $customer = createCustomerUser();

    $this->actingAs($customer)->getJson('/api/v1/admin/setup')->assertForbidden();
    $this->actingAs($customer)->postJson('/api/v1/admin/setup/complete')->assertForbidden();
    $this->actingAs($customer)->postJson('/api/v1/admin/setup/dismiss')->assertForbidden();
});

it('reports setup_required only for non-impersonating admins when setup is unfinished', function (): void {
    clearSetupState();

    $admin = createAdminUser();
    $customer = createCustomerUser();

    $this->actingAs($admin)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('setup_required', true)
        ->assertJsonPath('show_setup_wizard_nav', true);

    $this->actingAs($customer)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonMissingPath('setup_required');

    // During impersonation, setup_required must be omitted even if the underlying session is admin-started
    $this->actingAs($admin, 'web')
        ->withSession([
            'login_at' => now()->getTimestamp(),
            'session_version' => max(1, $admin->session_version),
            'impersonator_id' => $admin->id,
            'impersonation_expires_at' => now()->addMinutes(15)->getTimestamp(),
        ])
        ->getJson('/api/v1/me', ['Origin' => 'http://localhost'])
        ->assertOk()
        ->assertJsonMissingPath('setup_required');
});

it('blocks public registration until setup is completed or dismissed', function (): void {
    clearSetupState();
    SystemSetting::updateOrCreate(['key' => 'registration_enabled'], ['value' => true]);

    $this->getJson('/api/v1/settings/public')
        ->assertOk()
        ->assertJsonPath('registration_enabled', false);

    $this->get('/sanctum/csrf-cookie', ['Origin' => 'http://localhost']);

    $this->postJson('/api/v1/register', [
        'name' => 'New Tenant',
        'email' => 'tenant@example.org',
        'password' => 'StrongPass123!',
        'password_confirmation' => 'StrongPass123!',
    ], ['Origin' => 'http://localhost'])
        ->assertForbidden();

    $admin = createAdminUser();
    $this->actingAs($admin)
        ->postJson('/api/v1/admin/setup/complete')
        ->assertOk()
        ->assertJsonPath('is_finished', true);

    expect(AuditLog::where('action', AuditAction::SetupCompleted->value)->exists())->toBeTrue();

    $this->actingAs($admin)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('setup_required', false)
        ->assertJsonPath('show_setup_wizard_nav', false);

    $this->getJson('/api/v1/settings/public')
        ->assertOk()
        ->assertJsonPath('registration_enabled', true);
});

it('records audit log when dismissing setup wizard', function (): void {
    clearSetupState();
    $admin = createAdminUser();

    $this->actingAs($admin)
        ->postJson('/api/v1/admin/setup/dismiss')
        ->assertOk()
        ->assertJsonPath('is_finished', true);

    expect(AuditLog::where('action', AuditAction::SetupDismissed->value)->exists())->toBeTrue();
    expect(SystemSetting::isSetupFinished())->toBeTrue();

    $this->actingAs($admin)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('setup_required', false)
        ->assertJsonPath('show_setup_wizard_nav', true);

    // Dismissed setup can still be completed later
    $this->actingAs($admin)
        ->postJson('/api/v1/admin/setup/complete')
        ->assertOk()
        ->assertJsonPath('is_finished', true);

    // Once completed, mutating setup endpoints are locked with 409
    $this->actingAs($admin)
        ->postJson('/api/v1/admin/setup/complete')
        ->assertConflict();
    $this->actingAs($admin)
        ->postJson('/api/v1/admin/setup/dismiss')
        ->assertConflict();
});

it('creates active user immediately and assigns customer role when registration_verification_enabled is false', function (): void {
    Notification::fake();
    SystemSetting::updateOrCreate(['key' => 'registration_enabled'], ['value' => true]);
    SystemSetting::updateOrCreate(['key' => 'registration_verification_enabled'], ['value' => false]);

    $this->get('/sanctum/csrf-cookie', ['Origin' => 'http://localhost']);
    $response = $this->withHeader('Origin', 'http://localhost')
        ->withSession(['_token' => 'test'])
        ->postJson('/api/v1/register', [
            'name' => 'Instant User',
            'email' => 'instant@example.org',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
        ]);

    $response->assertCreated()
        ->assertJsonPath('user.status', 'active');

    $user = User::where('email', 'instant@example.org')->firstOrFail();
    expect($user->status->equals(Active::class))->toBeTrue();
    expect($user->hasRole('customer'))->toBeTrue();

    Notification::assertNotSentTo($user, QueuedVerifyEmailNotification::class);
});

it('creates pending user and queues verification email when registration_verification_enabled is true', function (): void {
    Notification::fake();
    SystemSetting::updateOrCreate(['key' => 'registration_enabled'], ['value' => true]);
    SystemSetting::updateOrCreate(['key' => 'registration_verification_enabled'], ['value' => true]);

    $this->get('/sanctum/csrf-cookie', ['Origin' => 'http://localhost']);
    $response = $this->withHeader('Origin', 'http://localhost')
        ->withSession(['_token' => 'test'])
        ->postJson('/api/v1/register', [
            'name' => 'Verified User',
            'email' => 'verify@example.org',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
        ]);

    $response->assertCreated()
        ->assertJsonPath('user.status', 'pending');

    $user = User::where('email', 'verify@example.org')->firstOrFail();
    expect($user->status->equals(Pending::class))->toBeTrue();
    Notification::assertSentTo($user, QueuedVerifyEmailNotification::class);
});

it('supports upgrade migration backfill when users already exist', function (): void {
    clearSetupState();
    $migration = require database_path('migrations/2027_01_02_000001_seed_customer_role_and_setup_state.php');

    // Empty users table leaves setup unfinished
    expect(DB::table('users')->exists())->toBeFalse();
    $migration->up();
    expect(SystemSetting::isSetupFinished())->toBeFalse();
    expect(Role::where('name', 'customer')->where('guard_name', 'web')->exists())->toBeTrue();

    // Existing users table backfills setup.completed_at
    createAdminUser();
    $migration->up();
    expect(SystemSetting::isSetupFinished())->toBeTrue();
});

it('handles admin:create --if-none-exists idempotently', function (): void {
    $this->artisan('admin:create', [
        'email' => 'first-admin@example.org',
        '--name' => 'First Admin',
        '--if-none-exists' => true,
    ])->expectsOutputToContain('Generated password:')
        ->assertExitCode(0);

    expect(User::where('email', 'first-admin@example.org')->exists())->toBeTrue();

    $this->artisan('admin:create', [
        'email' => 'second-admin@example.org',
        '--name' => 'Second Admin',
        '--if-none-exists' => true,
    ])->expectsOutputToContain('already exists')
        ->assertExitCode(0);

    expect(User::where('email', 'second-admin@example.org')->exists())->toBeFalse();
});
