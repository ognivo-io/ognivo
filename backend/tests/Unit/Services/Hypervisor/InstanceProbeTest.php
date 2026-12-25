<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Hypervisor;

use App\Enums\DriftSeverity;
use App\Exceptions\FingerprintMismatchException;
use App\Models\Host;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\Drivers\IncusDriver;
use App\Services\PanelCertificateService;
use App\ValueObjects\Hypervisor\InstanceProbeResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class InstanceProbeTest extends TestCase
{
    use RefreshDatabase;

    private Host $incusHost;

    protected function setUp(): void
    {
        parent::setUp();

        app(PanelCertificateService::class)->generate(365);

        $this->incusHost = Host::create([
            'name' => 'node-1',
            'endpoint_url' => 'https://incus.test:8443',
            'driver' => 'incus',
            'server_public_key_pin' => 'sha256//'.base64_encode(str_repeat('a', 32)),
            'is_active' => true,
        ]);
    }

    private function makeIncusDriver(): IncusDriver
    {
        return new IncusDriver($this->incusHost);
    }

    public function test_returns_found_with_live_status_on_2xx_response(): void
    {
        Http::fake([
            'https://incus.test:8443/1.0/instances/web-1*' => Http::response([
                'type' => 'sync',
                'status' => 'Success',
                'metadata' => ['status' => 'Running'],
            ], 200),
        ]);

        $result = $this->makeIncusDriver()->probeInstance('tenant-1', 'web-1');

        $this->assertTrue($result->isFound());
        $this->assertFalse($result->isNotFound());
        $this->assertFalse($result->isUnreachable());
        $this->assertFalse($result->isError());
        $this->assertSame('Running', $result->status);
    }

    public function test_returns_not_found_strictly_on_incus_json_404(): void
    {
        Http::fake([
            'https://incus.test:8443/1.0/instances/missing-vm*' => Http::response([
                'type' => 'error',
                'error' => 'Instance not found',
                'error_code' => 404,
            ], 404),
        ]);

        $result = $this->makeIncusDriver()->probeInstance('tenant-1', 'missing-vm');

        $this->assertTrue($result->isNotFound());
        $this->assertFalse($result->isFound());
        $this->assertSame(404, $result->httpStatus);
    }

    public function test_returns_error_on_html_404_from_proxy(): void
    {
        Http::fake([
            'https://incus.test:8443/1.0/instances/proxy-404*' => Http::response(
                '<html><body>404 Not Found</body></html>',
                404,
                ['Content-Type' => 'text/html']
            ),
        ]);

        $result = $this->makeIncusDriver()->probeInstance('tenant-1', 'proxy-404');

        $this->assertTrue($result->isError());
        $this->assertFalse($result->isNotFound());
        $this->assertSame(404, $result->httpStatus);
    }

    public function test_returns_error_on_http_500_response(): void
    {
        Http::fake([
            'https://incus.test:8443/1.0/instances/err-vm*' => Http::response([
                'type' => 'error',
                'error' => 'Internal server error',
                'error_code' => 500,
            ], 500),
        ]);

        $result = $this->makeIncusDriver()->probeInstance('tenant-1', 'err-vm');

        $this->assertTrue($result->isError());
        $this->assertFalse($result->isNotFound());
        $this->assertSame(500, $result->httpStatus);
        $this->assertSame('Internal server error', $result->error);
    }

    public function test_returns_unreachable_on_connection_exception(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Connection timed out'));

        $result = $this->makeIncusDriver()->probeInstance('tenant-1', 'timeout-vm');

        $this->assertTrue($result->isUnreachable());
        $this->assertFalse($result->isNotFound());
        $this->assertStringContainsString('timed out', (string) $result->error);
    }

    public function test_returns_unreachable_on_fingerprint_mismatch_exception(): void
    {
        Http::fake(fn () => throw new FingerprintMismatchException('TLS fingerprint mismatch'));

        $result = $this->makeIncusDriver()->probeInstance('tenant-1', 'fp-vm');

        $this->assertTrue($result->isUnreachable());
        $this->assertFalse($result->isNotFound());
    }

    public function test_fake_driver_supports_deterministic_probe_overrides(): void
    {
        $driver = new FakeHypervisorDriver;
        $driver->setProbeResult('tenant-1', 'vm-ok', InstanceProbeResult::found('Stopped'));
        $driver->setProbeResult('tenant-1', 'vm-gone', InstanceProbeResult::notFound());
        $driver->setProbeResult('tenant-1', 'vm-down', InstanceProbeResult::unreachable('down'));
        $driver->setProbeResult('tenant-1', 'vm-err', InstanceProbeResult::error('boom', 503));

        $this->assertTrue($driver->probeInstance('tenant-1', 'vm-ok')->isFound());
        $this->assertSame('Stopped', $driver->probeInstance('tenant-1', 'vm-ok')->status);
        $this->assertTrue($driver->probeInstance('tenant-1', 'vm-gone')->isNotFound());
        $this->assertTrue($driver->probeInstance('tenant-1', 'vm-down')->isUnreachable());
        $this->assertTrue($driver->probeInstance('tenant-1', 'vm-err')->isError());
    }

    public function test_drift_severity_maps_all_drift_kinds(): void
    {
        $this->assertSame(DriftSeverity::Critical, DriftSeverity::forKind('orphan_instance'));
        $this->assertSame(DriftSeverity::Critical, DriftSeverity::forKind('cleanup_failed'));
        $this->assertSame(DriftSeverity::Critical, DriftSeverity::forKind('missing_in_db'));
        $this->assertSame(DriftSeverity::Critical, DriftSeverity::forKind('orphan_volume'));
        $this->assertSame(DriftSeverity::Critical, DriftSeverity::forKind('volume_missing_on_host'));
        $this->assertSame(DriftSeverity::Warning, DriftSeverity::forKind('resource_mismatch'));
        $this->assertSame(DriftSeverity::Warning, DriftSeverity::forKind('missing_on_host'));
        $this->assertSame(DriftSeverity::Warning, DriftSeverity::forKind('pool_mismatch'));
        $this->assertSame(DriftSeverity::Warning, DriftSeverity::forKind('volume_missing_in_db'));
        $this->assertSame(DriftSeverity::Warning, DriftSeverity::forKind('volume_attachment_mismatch'));
        $this->assertSame(DriftSeverity::Info, DriftSeverity::forKind('state_mismatch'));

        $this->assertSame(
            ['orphan_instance', 'cleanup_failed', 'missing_in_db', 'orphan_volume', 'volume_missing_on_host'],
            DriftSeverity::kindsForSeverity(DriftSeverity::Critical),
        );
        $this->assertSame(
            ['resource_mismatch', 'missing_on_host', 'pool_mismatch', 'volume_missing_in_db', 'volume_attachment_mismatch'],
            DriftSeverity::kindsForSeverity(DriftSeverity::Warning),
        );
        $this->assertSame(
            ['state_mismatch'],
            DriftSeverity::kindsForSeverity(DriftSeverity::Info),
        );
    }
}
