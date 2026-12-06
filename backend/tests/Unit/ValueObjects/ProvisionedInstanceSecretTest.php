<?php

declare(strict_types=1);

namespace Tests\Unit\ValueObjects;

use App\DTO\Vm\CreateVmDTO;
use App\Models\VirtualMachine;
use App\ValueObjects\Vm\ProvisionedInstance;
use JsonSerializable;
use LogicException;
use Tests\Support\SecretLeakHarness;
use Tests\TestCase;

final class ProvisionedInstanceSecretTest extends TestCase
{
    public function test_provisioned_instance_redacts_password_in_debug_info_and_blocks_serialization(): void
    {
        $secret = 'SuperSecretProvisionPass!987';
        $vm = new VirtualMachine(['name' => 'vm-secret-test']);
        $vm->id = 42;

        $vo = new ProvisionedInstance($vm, $secret);

        $this->assertNotInstanceOf(JsonSerializable::class, $vo);
        $this->assertSame($secret, $vo->generatedPassword);

        $debug = $vo->__debugInfo();
        $this->assertSame('[REDACTED]', $debug['generatedPassword']);

        $dumped = print_r($vo, true);
        $this->assertStringNotContainsString($secret, $dumped);
        $this->assertStringContainsString('[REDACTED]', $dumped);

        $this->expectException(LogicException::class);
        serialize($vo);
    }

    public function test_create_vm_dto_redacts_password_in_debug_info(): void
    {
        $secret = 'DtoSecretPassword!123';
        $dto = CreateVmDTO::fromArray([
            'name' => 'vm-dto-secret',
            'os_image' => 'ubuntu:24.04',
            'password_mode' => 'custom',
            'password' => $secret,
        ]);

        $debug = $dto->__debugInfo();
        $this->assertSame('[REDACTED]', $debug['password']);

        $dumped = print_r($dto, true);
        $this->assertStringNotContainsString($secret, $dumped);
    }

    public function test_secret_leak_harness_detects_no_leaks_when_logging_debug_representations(): void
    {
        $secret = 'HarnessSentinelPassword!456';
        $harness = new SecretLeakHarness()->start();

        try {
            $vm = new VirtualMachine(['name' => 'vm-harness']);
            $vm->id = 99;
            $vo = new ProvisionedInstance($vm, $secret);
            $dto = CreateVmDTO::fromArray([
                'name' => 'vm-harness',
                'os_image' => 'ubuntu:24.04',
                'password_mode' => 'custom',
                'password' => $secret,
            ]);

            logger()->info('Provision debug snapshot', [
                'vo' => $vo->__debugInfo(),
                'dto' => $dto->__debugInfo(),
            ]);

            $harness->assertNoSecretLeaks([$secret]);
        } finally {
            $harness->cleanup();
        }
    }
}
