<?php

declare(strict_types=1);

namespace Tests\Unit\Pipelines;

use App\Contracts\Data\VpsProvisioningAuthorizationRequest;
use App\Contracts\Data\VpsProvisioningAuthorizationResult;
use App\Contracts\VpsProvisioningAuthorizerInterface;
use App\DTO\Vm\CreateVmDTO;
use App\Enums\Vm\InstanceType;
use App\Enums\Vps\VpsAuthorizationStatus;
use App\Exceptions\Ipv6OnlyNotSupportedException;
use App\Models\Host;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VpsPlan;
use App\Models\VpsPlanVersion;
use App\Pipelines\Instances\Provisioning\AuthorizePlanProvisioningStage;
use App\Pipelines\Instances\Provisioning\EnsureUserIsActiveStage;
use App\Pipelines\Instances\Provisioning\ProvisioningContext;
use App\Pipelines\Instances\Provisioning\ResolvePlanOrCustomSpecStage;
use App\Pipelines\Instances\Provisioning\SelectOrValidateHostStage;
use App\Pipelines\Instances\Provisioning\ValidateImageAndAccessPlanStage;
use App\Pipelines\Instances\Provisioning\ValidateIpFamiliesStage;
use App\States\User\Suspended;
use App\States\VpsPlan\Published as PlanPublished;
use App\States\VpsPlanVersion\Published as VersionPublished;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class ProvisioningPipelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_ensure_user_is_active_stage_rejects_suspended_user(): void
    {
        $user = User::factory()->create(['status' => Suspended::$name]);
        $context = new ProvisioningContext(
            user: $user,
            dto: CreateVmDTO::fromArray(['name' => 'vm-1', 'os_image' => 'ubuntu:24.04']),
        );

        $this->expectException(ValidationException::class);

        app(EnsureUserIsActiveStage::class)->handle($context, static fn (ProvisioningContext $ctx): ProvisioningContext => $ctx);
    }

    public function test_validate_ip_families_stage_defaults_to_ipv4_and_rejects_ipv6_only(): void
    {
        $user = User::factory()->create();

        $defaultContext = new ProvisioningContext(
            user: $user,
            dto: CreateVmDTO::fromArray(['name' => 'vm-1', 'os_image' => 'ubuntu:24.04']),
        );

        /** @var ProvisioningContext $resolved */
        $resolved = app(ValidateIpFamiliesStage::class)->handle(
            $defaultContext,
            static fn (ProvisioningContext $ctx): ProvisioningContext => $ctx,
        );
        $this->assertSame([4], $resolved->ipFamilies);

        $ipv6OnlyContext = new ProvisioningContext(
            user: $user,
            dto: CreateVmDTO::fromArray(['name' => 'vm-2', 'os_image' => 'ubuntu:24.04', 'ip_families' => [6]]),
        );

        $this->expectException(Ipv6OnlyNotSupportedException::class);
        app(ValidateIpFamiliesStage::class)->handle(
            $ipv6OnlyContext,
            static fn (ProvisioningContext $ctx): ProvisioningContext => $ctx,
        );
    }

    public function test_resolve_plan_or_custom_spec_stage_resolves_published_plan_and_custom_spec(): void
    {
        $user = User::factory()->create();
        $plan = VpsPlan::factory()->create(['status' => PlanPublished::$name]);
        $version = VpsPlanVersion::factory()->create([
            'vps_plan_id' => $plan->id,
            'status' => VersionPublished::$name,
            'cpu_cores' => 4,
            'ram_mb' => 8192,
            'disk_gb' => 80,
            'instance_type' => InstanceType::VirtualMachine,
            'net_download_mbps' => 500,
            'net_upload_mbps' => 250,
        ]);
        $plan->update(['current_version_id' => $version->id]);

        $planContext = new ProvisioningContext(
            user: $user,
            dto: CreateVmDTO::fromArray([
                'name' => 'vm-plan',
                'os_image' => 'ubuntu:24.04',
                'vps_plan_id' => $plan->id,
            ]),
        );

        /** @var ProvisioningContext $resolved */
        $resolved = app(ResolvePlanOrCustomSpecStage::class)->handle(
            $planContext,
            static fn (ProvisioningContext $ctx): ProvisioningContext => $ctx,
        );

        $this->assertSame(4, $resolved->cpuCores);
        $this->assertSame(8192, $resolved->ramMb);
        $this->assertSame(80, $resolved->diskGb);
        $this->assertSame(InstanceType::VirtualMachine, $resolved->instanceType);
        $this->assertTrue($resolved->requiresNetworkLimits);
        $this->assertSame($version->id, $resolved->vpsPlanVersionId);
    }

    public function test_full_pre_lock_pipeline_populates_context_for_valid_request(): void
    {
        $user = User::factory()->create();

        $image = Image::firstOrCreate(
            ['name' => 'ubuntu:24.04'],
            [
                'source' => 'images:ubuntu/24.04',
                'enabled' => true,
                'os_type' => 'linux',
            ],
        );
        ImageTypeProfile::firstOrCreate(
            ['image_id' => $image->id, 'instance_type' => InstanceType::VirtualMachine],
            ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: true)->raw([
                'image_id' => $image->id,
            ]),
        );

        $host = Host::factory()->create([
            'is_active' => true,
            'status' => 'ok',
            'total_cpu_cores' => 16,
            'total_ram_mb' => 32768,
            'total_storage_gb' => 500,
        ]);
        IpPool::factory()->create([
            'host_id' => $host->id,
            'active' => true,
            'network_mode' => 'routed',
            'ip_version' => 4,
            'cidr' => '10.70.0.0/24',
            'first_usable' => '10.70.0.10',
            'last_usable' => '10.70.0.100',
        ]);

        $context = new ProvisioningContext(
            user: $user,
            dto: CreateVmDTO::fromArray([
                'name' => 'pipeline-vm',
                'cpu_cores' => 2,
                'ram_mb' => 2048,
                'disk_gb' => 20,
                'os_image' => 'ubuntu:24.04',
                'instance_type' => InstanceType::VirtualMachine->value,
                'password_mode' => 'generate',
            ]),
        );

        /** @var ProvisioningContext $result */
        $result = app(Pipeline::class)
            ->send($context)
            ->through([
                EnsureUserIsActiveStage::class,
                ValidateIpFamiliesStage::class,
                ResolvePlanOrCustomSpecStage::class,
                ValidateImageAndAccessPlanStage::class,
                SelectOrValidateHostStage::class,
                AuthorizePlanProvisioningStage::class,
            ])
            ->thenReturn();

        $this->assertSame([4], $result->ipFamilies);
        $this->assertSame($host->id, $result->hostId);
        $this->assertSame($image->id, $result->allowedImage?->id);
        $this->assertNotNull($result->accessPlan);
        $this->assertNotNull($result->accessPlan->generatedPassword);
        $this->assertSame('[REDACTED]', $result->__debugInfo()['accessPlan']['generatedPassword']);
    }

    public function test_authorize_plan_provisioning_stage_returns_503_when_authorizer_throws(): void
    {
        $this->app->instance(VpsProvisioningAuthorizerInterface::class, new class implements VpsProvisioningAuthorizerInterface
        {
            public function authorize(VpsProvisioningAuthorizationRequest $request): VpsProvisioningAuthorizationResult
            {
                throw new \RuntimeException('authorizer down');
            }
        });

        $user = User::factory()->create();
        $plan = VpsPlan::factory()->create(['status' => PlanPublished::$name]);
        $version = VpsPlanVersion::factory()->create([
            'vps_plan_id' => $plan->id,
            'status' => VersionPublished::$name,
        ]);

        $context = (new ProvisioningContext(
            user: $user,
            dto: CreateVmDTO::fromArray(['name' => 'vm-auth', 'os_image' => 'ubuntu:24.04']),
        ))->withResolvedSpec(2, 2048, 20, InstanceType::VirtualMachine, null, null, false, $version, $version->id);

        $this->expectException(HttpException::class);
        app(AuthorizePlanProvisioningStage::class)->handle($context, static fn (ProvisioningContext $ctx): ProvisioningContext => $ctx);
    }

    public function test_authorize_plan_provisioning_stage_rejects_pending_or_denied_result(): void
    {
        $this->app->instance(VpsProvisioningAuthorizerInterface::class, new class implements VpsProvisioningAuthorizerInterface
        {
            public function authorize(VpsProvisioningAuthorizationRequest $request): VpsProvisioningAuthorizationResult
            {
                return new VpsProvisioningAuthorizationResult(
                    status: VpsAuthorizationStatus::Denied,
                    safeMessage: 'Quota policy denied.',
                );
            }
        });

        $user = User::factory()->create();
        $plan = VpsPlan::factory()->create(['status' => PlanPublished::$name]);
        $version = VpsPlanVersion::factory()->create([
            'vps_plan_id' => $plan->id,
            'status' => VersionPublished::$name,
        ]);

        $context = (new ProvisioningContext(
            user: $user,
            dto: CreateVmDTO::fromArray(['name' => 'vm-denied', 'os_image' => 'ubuntu:24.04']),
        ))->withResolvedSpec(2, 2048, 20, InstanceType::VirtualMachine, null, null, false, $version, $version->id);

        $this->expectException(ValidationException::class);
        app(AuthorizePlanProvisioningStage::class)->handle($context, static fn (ProvisioningContext $ctx): ProvisioningContext => $ctx);
    }
}
