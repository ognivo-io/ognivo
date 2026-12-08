<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Access;

use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Enums\Vm\InstanceType;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\SshKey;
use App\Models\User;
use App\Services\Access\GuestPasswordPolicy;
use App\Services\Access\InitialAccessPlan;
use App\Services\Access\InitialAccessPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

final class InitialAccessPlannerTest extends TestCase
{
    use RefreshDatabase;

    public function test_plan_redacts_secrets_in_debug_info_and_rejects_serialization(): void
    {
        $user = User::factory()->create();
        $image = Image::create([
            'name' => 'ubuntu/planner-test',
            'source' => 'https://images.linuxcontainers.org',
            'protocol' => 'simplestreams',
            'os_type' => 'linux',
            'enabled' => true,
        ]);
        $profile = ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: true)->create([
            'image_id' => $image->id,
            'ssh_server' => SshServerMode::Present,
            'default_user' => 'ubuntu',
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        $plan = app(InitialAccessPlanner::class)->plan(
            image: $image,
            profile: $profile,
            instanceType: InstanceType::VirtualMachine,
            ownerUserId: $user->id,
            rawPasswordMode: 'generate',
            rawPassword: null,
            sshKeyIds: [],
            tenantUserData: null,
        );

        $this->assertInstanceOf(InitialAccessPlan::class, $plan);
        $this->assertNotNull($plan->generatedPassword);
        $this->assertNotNull($plan->hashedPassword);
        $this->assertTrue($plan->guestPasswordSet);
        $this->assertTrue($plan->sshPasswordAuth);

        $debug = $plan->__debugInfo();
        $this->assertSame('[REDACTED]', $debug['generatedPassword']);
        $this->assertSame('[REDACTED]', $debug['hashedPassword']);

        $this->expectException(LogicException::class);
        serialize($plan);
    }

    public function test_plan_enforces_password_policy_and_ssh_key_ownership(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $foreignKey = SshKey::factory()->create(['user_id' => $other->id]);

        $image = Image::create([
            'name' => 'ubuntu/planner-validation',
            'source' => 'https://images.linuxcontainers.org',
            'protocol' => 'simplestreams',
            'os_type' => 'linux',
            'enabled' => true,
        ]);
        $profile = ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: true)->create([
            'image_id' => $image->id,
            'ssh_server' => SshServerMode::Present,
            'default_user' => 'ubuntu',
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        $planner = app(InitialAccessPlanner::class);

        try {
            $planner->plan(
                image: $image,
                profile: $profile,
                instanceType: InstanceType::VirtualMachine,
                ownerUserId: $owner->id,
                rawPasswordMode: 'custom',
                rawPassword: str_repeat('a', GuestPasswordPolicy::MIN_LENGTH - 1),
                sshKeyIds: [],
                tenantUserData: null,
            );
            $this->fail('Expected ValidationException for short password.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('password', $e->errors());
        }

        try {
            $planner->plan(
                image: $image,
                profile: $profile,
                instanceType: InstanceType::VirtualMachine,
                ownerUserId: $owner->id,
                rawPasswordMode: 'none',
                rawPassword: null,
                sshKeyIds: [$foreignKey->id],
                tenantUserData: null,
            );
            $this->fail('Expected ValidationException for foreign SSH key.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ssh_key_ids', $e->errors());
        }
    }
}
