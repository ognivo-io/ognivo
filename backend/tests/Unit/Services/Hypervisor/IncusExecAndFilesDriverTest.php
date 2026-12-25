<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Hypervisor;

use App\Models\Host;
use App\Models\PanelCertificate;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\Drivers\IncusDriver;
use App\Services\Hypervisor\HypervisorGateway;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\PanelCertificateService;
use App\ValueObjects\Hypervisor\ExecResult;
use App\ValueObjects\Hypervisor\GuestFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\Support\SecretLeakHarness;
use Tests\TestCase;

final class IncusExecAndFilesDriverTest extends TestCase
{
    use RefreshDatabase;

    private Host $incusHost;

    private VirtualMachine $vm;

    private VirtualMachine $container;

    private PanelCertificate $cert;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create([
            'project_name' => 'tenant-exec-proj',
        ]);

        $this->cert = app(PanelCertificateService::class)->generate(365);

        $this->incusHost = Host::create([
            'name' => 'incus-exec-node',
            'endpoint_url' => 'https://incus-exec.local:8443',
            'driver' => 'incus',
            'server_public_key_pin' => 'sha256//'.base64_encode(str_repeat('e', 32)),
            'is_active' => true,
        ]);

        $this->vm = VirtualMachine::create([
            'user_id' => $user->id,
            'host_id' => $this->incusHost->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->incusHost->id),
            'name' => 'ognivo-spike-b1-s3',
            'incus_project' => 'tenant-exec-proj',
            'instance_type' => 'virtual-machine',
            'status' => 'running',
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => 'images:ubuntu/24.04',
        ]);

        $this->container = VirtualMachine::create([
            'user_id' => $user->id,
            'host_id' => $this->incusHost->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->incusHost->id),
            'name' => 'ct-exec-01',
            'incus_project' => 'tenant-exec-proj',
            'instance_type' => 'container',
            'status' => 'running',
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'images:ubuntu/24.04',
        ]);
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function loadFixture(string $filename): array
    {
        $raw = file_get_contents(base_path('tests/Fixtures/Incus/'.$filename));
        $this->assertIsString($raw);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    public function test_exec_instance_parses_record_output_fixture_and_deletes_output_files(): void
    {
        $fixture = $this->loadFixture('incus-6.0-exec-record-output.json');
        /** @var array<string, mixed> $recordOutput */
        $recordOutput = $fixture['exec_record_output'];

        $stdoutPath = '/1.0/instances/ognivo-spike-b1-s3/logs/exec-output/exec_b4f0a81b-85cc-48f1-852d-d0468ea6e82a.stdout';
        $stderrPath = '/1.0/instances/ognivo-spike-b1-s3/logs/exec-output/exec_b4f0a81b-85cc-48f1-852d-d0468ea6e82a.stderr';

        $deletedPaths = [];

        Http::fake(function (Request $request) use ($recordOutput, $stdoutPath, $stderrPath, &$deletedPaths) {
            $url = $request->url();

            if ($request->method() === 'POST' && str_contains($url, '/1.0/instances/ognivo-spike-b1-s3/exec')) {
                /** @var array<string, mixed> $body */
                $body = $recordOutput['post_body'];

                return Http::response($body, (int) $recordOutput['post_status']);
            }

            if ($request->method() === 'GET' && str_contains($url, '/1.0/operations/b4f0a81b-85cc-48f1-852d-d0468ea6e82a/wait')) {
                /** @var array<string, mixed> $body */
                $body = $recordOutput['wait_body'];

                return Http::response($body, (int) $recordOutput['wait_status']);
            }

            if ($request->method() === 'GET' && str_contains($url, $stdoutPath)) {
                /** @var array<string, mixed> $stdoutGet */
                $stdoutGet = $recordOutput['stdout_get'];

                return Http::response((string) $stdoutGet['body'], (int) $stdoutGet['status'], [
                    'Content-Type' => (string) $stdoutGet['content_type'],
                ]);
            }

            if ($request->method() === 'GET' && str_contains($url, $stderrPath)) {
                /** @var array<string, mixed> $stderrGet */
                $stderrGet = $recordOutput['stderr_get'];

                return Http::response((string) $stderrGet['body'], (int) $stderrGet['status'], [
                    'Content-Type' => (string) $stderrGet['content_type'],
                ]);
            }

            if ($request->method() === 'DELETE' && str_contains($url, $stdoutPath)) {
                $deletedPaths[] = $stdoutPath;
                /** @var array<string, mixed> $stdoutDel */
                $stdoutDel = $recordOutput['stdout_delete'];

                return Http::response((array) $stdoutDel['body'], (int) $stdoutDel['status']);
            }

            if ($request->method() === 'DELETE' && str_contains($url, $stderrPath)) {
                $deletedPaths[] = $stderrPath;
                /** @var array<string, mixed> $stderrDel */
                $stderrDel = $recordOutput['stderr_delete'];

                return Http::response((array) $stderrDel['body'], (int) $stderrDel['status']);
            }

            return Http::response(['error' => 'Unexpected request: '.$url], 500);
        });

        $driver = new IncusDriver($this->incusHost);
        $result = $driver->execInstance($this->vm, ['/bin/sh', '-c', 'echo out-line; echo err-line >&2; exit 7'], 30);

        $this->assertSame(7, $result->exitCode);
        $this->assertSame("out-line\n", $result->stdout);
        $this->assertSame("err-line\n", $result->stderr);
        $this->assertFalse($result->timedOut);

        $this->assertSame([$stdoutPath, $stderrPath], $deletedPaths);

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST' || ! str_contains($request->url(), '/1.0/instances/ognivo-spike-b1-s3/exec')) {
                return false;
            }
            $data = $request->data();

            return ($data['wait-for-websocket'] ?? null) === false
                && ($data['interactive'] ?? null) === false
                && ($data['record-output'] ?? null) === true
                && str_contains($request->url(), 'project=tenant-exec-proj');
        });

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && str_contains($request->url(), '/1.0/operations/b4f0a81b-85cc-48f1-852d-d0468ea6e82a/wait?timeout=30'));
    }

    public function test_exec_instance_returns_timed_out_result_on_context_deadline_exceeded(): void
    {
        $fixture = $this->loadFixture('incus-6.0-exec-record-output.json');
        /** @var array<string, mixed> $timeoutFixture */
        $timeoutFixture = $fixture['exec_timeout_cancel'];

        Http::fake(function (Request $request) use ($timeoutFixture) {
            $url = $request->url();

            if ($request->method() === 'POST' && str_contains($url, '/1.0/instances/ognivo-spike-b1-s3/exec')) {
                return Http::response([
                    'type' => 'async',
                    'status' => 'Operation created',
                    'status_code' => 100,
                    'operation' => (string) $timeoutFixture['operation_url'],
                    'error_code' => 0,
                    'error' => '',
                    'metadata' => [
                        'id' => '8bbcf0f4-deab-41b8-89e3-73e0aaddc653',
                    ],
                ], (int) $timeoutFixture['post_status']);
            }

            if ($request->method() === 'GET' && str_contains($url, '/1.0/operations/8bbcf0f4-deab-41b8-89e3-73e0aaddc653/wait')) {
                /** @var array<string, mixed> $body */
                $body = $timeoutFixture['wait_timeout_2_body'];

                return Http::response($body, (int) $timeoutFixture['wait_timeout_2_status']);
            }

            return Http::response(['error' => 'Unexpected request'], 500);
        });

        $driver = new IncusDriver($this->incusHost);
        $result = $driver->execInstance($this->vm, ['/bin/sleep', '30'], 2);

        $this->assertTrue($result->timedOut);
        $this->assertSame(124, $result->exitCode);
        $this->assertSame('', $result->stdout);
        $this->assertSame('Command timed out.', $result->stderr);
    }

    public function test_exec_instance_returns_exit_127_when_wait_returns_command_not_found(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if ($request->method() === 'POST' && str_contains($url, '/1.0/instances/ognivo-spike-b1-s3/exec')) {
                return Http::response([
                    'type' => 'async',
                    'status' => 'Operation created',
                    'status_code' => 100,
                    'operation' => '/1.0/operations/op-cmd-not-found',
                    'metadata' => ['id' => 'op-cmd-not-found'],
                ], 202);
            }

            if ($request->method() === 'GET' && str_contains($url, '/1.0/operations/op-cmd-not-found/wait')) {
                return Http::response([
                    'type' => 'error',
                    'error_code' => 400,
                    'error' => 'Command not found',
                ], 200);
            }

            return Http::response(['error' => 'Unexpected request: '.$url], 500);
        });

        $driver = new IncusDriver($this->incusHost);
        $result = $driver->execInstance($this->vm, ['nonexistent-binary'], 10);

        $this->assertFalse($result->timedOut);
        $this->assertSame(127, $result->exitCode);
        $this->assertSame('', $result->stdout);
        $this->assertSame('Command not found.', $result->stderr);
    }

    public function test_exec_instance_throws_when_vm_agent_is_not_running(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if ($request->method() === 'POST' && str_contains($url, '/exec')) {
                return Http::response([
                    'type' => 'async',
                    'status' => 'Operation created',
                    'status_code' => 100,
                    'operation' => '/1.0/operations/op-agent-down',
                    'metadata' => ['id' => 'op-agent-down'],
                ], 202);
            }

            if ($request->method() === 'GET' && str_contains($url, '/1.0/operations/op-agent-down/wait')) {
                return Http::response([
                    'type' => 'sync',
                    'status' => 'Success',
                    'status_code' => 200,
                    'metadata' => [
                        'id' => 'op-agent-down',
                        'status' => 'Failure',
                        'status_code' => 400,
                        'err' => "VM agent isn't currently running",
                    ],
                ], 200);
            }

            return Http::response([], 404);
        });

        $driver = new IncusDriver($this->incusHost);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("VM agent isn't currently running");

        $driver->execInstance($this->vm, ['/bin/true'], 5);
    }

    public function test_exec_instance_throws_sanitized_message_on_http_400_without_leaking_command_args(): void
    {
        $secretArg = 'SecretPasswordArg_99887766';

        Http::fake([
            '*/1.0/instances/ognivo-spike-b1-s3/exec*' => Http::response([
                'type' => 'error',
                'error_code' => 400,
                'error' => 'Instance is not running',
            ], 400),
        ]);

        $driver = new IncusDriver($this->incusHost);

        try {
            $driver->execInstance($this->vm, ['/usr/sbin/chpasswd', $secretArg], 10);
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Instance is not running', $e->getMessage());
            $this->assertStringNotContainsString($secretArg, $e->getMessage());
        }
    }

    public function test_files_api_write_read_missing_and_ensure_directory_against_fixture(): void
    {
        $fixture = $this->loadFixture('incus-6.0-files-api-sample.json');
        /** @var array<string, mixed> $postRunFile */
        $postRunFile = $fixture['post_run_file'];
        /** @var array<string, mixed> $getRunFile */
        $getRunFile = $fixture['get_run_file'];
        /** @var array<string, mixed> $getMissing */
        $getMissing = $fixture['get_missing_file'];
        /** @var array<string, mixed> $postDirMissing */
        $postDirMissing = $fixture['post_dir_when_missing'];
        /** @var array<string, mixed> $postDirExists */
        $postDirExists = $fixture['post_dir_when_exists_idempotent'];

        $dirCalls = 0;

        Http::fake(function (Request $request) use ($postRunFile, $getRunFile, $getMissing, $postDirMissing, $postDirExists, &$dirCalls) {
            $url = $request->url();

            if ($request->method() === 'POST' && str_contains($url, 'path=%2Frun%2Fognivo-test-pw')) {
                return Http::response((array) $postRunFile['body'], (int) $postRunFile['status']);
            }

            if ($request->method() === 'GET' && str_contains($url, 'path=%2Frun%2Fognivo-test-pw')) {
                return Http::response((string) $getRunFile['body'], (int) $getRunFile['status'], [
                    'x-incus-uid' => '0',
                    'x-incus-gid' => '0',
                    'x-incus-mode' => '0600',
                    'Content-Type' => 'application/octet-stream',
                ]);
            }

            if ($request->method() === 'GET' && str_contains($url, 'path=%2Fnonexistent')) {
                return Http::response((array) $getMissing['body'], (int) $getMissing['status']);
            }

            if ($request->method() === 'POST' && str_contains($url, 'path=%2Froot%2F.ssh')) {
                $dirCalls++;
                $dirFixture = $dirCalls === 1 ? $postDirMissing : $postDirExists;

                return Http::response((array) $dirFixture['body'], (int) $dirFixture['status']);
            }

            return Http::response(['error' => 'Unexpected request: '.$url], 500);
        });

        $driver = new IncusDriver($this->incusHost);

        $driver->writeFile($this->vm, '/run/ognivo-test-pw', "test-content\n", 0, 0, '0600');

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && str_contains($request->url(), '/1.0/instances/ognivo-spike-b1-s3/files')
                && str_contains($request->url(), 'project=tenant-exec-proj')
                && str_contains($request->url(), 'path=%2Frun%2Fognivo-test-pw')
                && $request->header('X-Incus-uid') === ['0']
                && $request->header('X-Incus-gid') === ['0']
                && $request->header('X-Incus-mode') === ['0600']
                && $request->header('X-Incus-type') === ['file']
                && $request->header('X-Incus-write') === ['overwrite']
                && $request->body() === "test-content\n";
        });

        $file = $driver->readFile($this->vm, '/run/ognivo-test-pw');
        $this->assertInstanceOf(GuestFile::class, $file);
        $this->assertSame("test-content\n", $file->content);
        $this->assertSame(0, $file->uid);
        $this->assertSame(0, $file->gid);
        $this->assertSame('0600', $file->mode);

        $missing = $driver->readFile($this->vm, '/nonexistent');
        $this->assertNull($missing);

        $driver->ensureDirectory($this->vm, '/root/.ssh', 0, 0, '0700');
        $driver->ensureDirectory($this->vm, '/root/.ssh', 0, 0, '0700');
        $this->assertSame(2, $dirCalls);

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && str_contains($request->url(), 'path=%2Froot%2F.ssh')
                && $request->header('X-Incus-type') === ['directory']
                && $request->header('X-Incus-mode') === ['0700']
                && $request->body() === '';
        });
    }

    public function test_is_agent_ready_returns_false_for_vm_when_processes_is_negative_one(): void
    {
        $driver = new IncusDriver($this->incusHost);

        Http::fake([
            '*/1.0/instances/ognivo-spike-b1-s3/state*' => Http::response([
                'type' => 'sync',
                'status' => 'Success',
                'status_code' => 200,
                'metadata' => [
                    'status' => 'Running',
                    'processes' => -1,
                ],
            ], 200),
        ]);

        $this->assertFalse($driver->isAgentReady($this->vm));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/exec'));
    }

    public function test_is_agent_ready_returns_true_for_vm_when_processes_positive_and_bin_true_succeeds(): void
    {
        $driver = new IncusDriver($this->incusHost);

        Http::fake(function (Request $request) {
            $url = $request->url();
            if ($request->method() === 'GET' && str_contains($url, '/1.0/instances/ognivo-spike-b1-s3/state')) {
                return Http::response([
                    'type' => 'sync',
                    'status' => 'Success',
                    'status_code' => 200,
                    'metadata' => [
                        'status' => 'Running',
                        'processes' => 17,
                    ],
                ], 200);
            }
            if ($request->method() === 'POST' && str_contains($url, '/1.0/instances/ognivo-spike-b1-s3/exec')) {
                return Http::response([
                    'type' => 'async',
                    'operation' => '/1.0/operations/op-true-ok',
                    'metadata' => ['id' => 'op-true-ok'],
                ], 202);
            }
            if ($request->method() === 'GET' && str_contains($url, '/1.0/operations/op-true-ok/wait')) {
                return Http::response([
                    'type' => 'sync',
                    'status' => 'Success',
                    'status_code' => 200,
                    'metadata' => [
                        'id' => 'op-true-ok',
                        'status' => 'Success',
                        'status_code' => 200,
                        'metadata' => [
                            'return' => 0,
                            'output' => [],
                        ],
                    ],
                ], 200);
            }

            return Http::response([], 404);
        });

        $this->assertTrue($driver->isAgentReady($this->vm));
    }

    public function test_is_agent_ready_returns_false_for_vm_when_bin_true_fails(): void
    {
        $driver = new IncusDriver($this->incusHost);

        Http::fake(function (Request $request) {
            $url = $request->url();
            if ($request->method() === 'GET' && str_contains($url, '/1.0/instances/ognivo-spike-b1-s3/state')) {
                return Http::response([
                    'type' => 'sync',
                    'status' => 'Success',
                    'status_code' => 200,
                    'metadata' => [
                        'status' => 'Running',
                        'processes' => 17,
                    ],
                ], 200);
            }
            if ($request->method() === 'POST' && str_contains($url, '/1.0/instances/ognivo-spike-b1-s3/exec')) {
                return Http::response([
                    'type' => 'async',
                    'operation' => '/1.0/operations/op-true-fail',
                    'metadata' => ['id' => 'op-true-fail'],
                ], 202);
            }
            if ($request->method() === 'GET' && str_contains($url, '/1.0/operations/op-true-fail/wait')) {
                return Http::response([
                    'type' => 'sync',
                    'status' => 'Success',
                    'status_code' => 200,
                    'metadata' => [
                        'id' => 'op-true-fail',
                        'status' => 'Failure',
                        'status_code' => 400,
                        'err' => "VM agent isn't currently running",
                    ],
                ], 200);
            }

            return Http::response([], 404);
        });

        $this->assertFalse($driver->isAgentReady($this->vm));
    }

    public function test_is_agent_ready_checks_running_status_for_containers_without_exec(): void
    {
        $driver = new IncusDriver($this->incusHost);

        Http::fake([
            '*/1.0/instances/ct-exec-01/state*' => Http::response([
                'type' => 'sync',
                'status' => 'Success',
                'status_code' => 200,
                'metadata' => [
                    'status' => 'Running',
                ],
            ], 200),
        ]);

        $this->assertTrue($driver->isAgentReady($this->container));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/ct-exec-01/exec'));
    }

    public function test_fake_hypervisor_driver_supports_filesystem_exec_simulation_and_agent_ready(): void
    {
        $fake = new FakeHypervisorDriver;

        $this->assertTrue($fake->isAgentReady($this->vm));

        $fake->ensureDirectory($this->vm, '/root/.ssh', 0, 0, '0700');
        $fake->writeFile($this->vm, '/root/.ssh/authorized_keys', "ssh-ed25519 AAAA test@ognivo\n", 0, 0, '0600');

        $read = $fake->readFile($this->vm, '/root/.ssh/authorized_keys');
        $this->assertInstanceOf(GuestFile::class, $read);
        $this->assertSame("ssh-ed25519 AAAA test@ognivo\n", $read->content);
        $this->assertSame('0600', $read->mode);
        $this->assertNull($fake->readFile($this->vm, '/does/not/exist'));

        $shadow = $fake->readFile($this->vm, '/etc/shadow');
        $this->assertInstanceOf(GuestFile::class, $shadow);
        $this->assertStringContainsString('root:', $shadow->content);

        $getent = $fake->execInstance($this->vm, ['getent', 'passwd', 'root']);
        $this->assertSame(0, $getent->exitCode);
        $this->assertStringContainsString('root:x:0:0:', $getent->stdout);

        $cloudInit = $fake->execInstance($this->vm, ['cloud-init', 'status', '--wait']);
        $this->assertSame(0, $cloudInit->exitCode);
        $this->assertStringContainsString('status: done', $cloudInit->stdout);

        $chpasswd = $fake->execInstance($this->vm, ['chpasswd', '-e']);
        $this->assertSame(0, $chpasswd->exitCode);

        $this->assertCount(3, $fake->getExecHistory($this->vm));

        $fake->setExecHandler($this->vm, fn (VirtualMachine $vm, array $cmd, int $timeout): ExecResult => new ExecResult(
            exitCode: 42,
            stdout: 'custom-out',
            stderr: 'custom-err',
        ));
        $custom = $fake->execInstance($this->vm, ['/usr/bin/custom']);
        $this->assertSame(42, $custom->exitCode);
        $this->assertSame('custom-out', $custom->stdout);

        $fake->setAgentReady($this->vm, false);
        $this->assertFalse($fake->isAgentReady($this->vm));
    }

    public function test_hypervisor_gateway_never_logs_command_arguments_outputs_or_file_contents(): void
    {
        $harness = SecretLeakHarness::capture();

        try {
            $secretArg = 'SecretCmdArgument_987654321!';
            $secretStdout = 'SecretStdoutLeak_1122334455!';
            $secretStderr = 'SecretStderrLeak_6677889900!';
            $secretFileContent = 'root:$6$saltsalt$SecretPasswordHashValue_AABBCCDD';

            $fake = HypervisorManager::fake();
            $fake->setExecHandler($this->vm, fn (): ExecResult => new ExecResult(
                exitCode: 0,
                stdout: $secretStdout,
                stderr: $secretStderr,
            ));

            /** @var list<array{message: string, context: array<string, mixed>}> $debugLogs */
            $debugLogs = [];
            Log::listen(function (MessageLogged $event) use (&$debugLogs): void {
                if ($event->level === 'debug') {
                    /** @var array<string, mixed> $ctx */
                    $ctx = $event->context;
                    $debugLogs[] = [
                        'message' => $event->message,
                        'context' => $ctx,
                    ];
                }
            });

            $gateway = app(HypervisorGateway::class);
            $gateway->ensureDirectory($this->vm, '/run/ognivo-secrets', 0, 0, '0700');
            $gateway->writeFile($this->vm, '/run/ognivo-secrets/pw', $secretFileContent, 0, 0, '0600');
            $result = $gateway->execInstance($this->vm, ['/usr/sbin/chpasswd', '-e', $secretArg], 15);
            $readBack = $gateway->readFile($this->vm, '/run/ognivo-secrets/pw');
            $ready = $gateway->isAgentReady($this->vm);

            $this->assertSame(0, $result->exitCode);
            $this->assertSame($secretStdout, $result->stdout);
            $this->assertSame($secretFileContent, $readBack?->content);
            $this->assertTrue($ready);

            $execLogs = array_values(array_filter(
                $debugLogs,
                static fn (array $entry): bool => $entry['message'] === 'Hypervisor exec completed',
            ));
            $this->assertCount(1, $execLogs);
            $this->assertSame([
                'vm_id' => $this->vm->id,
                'command' => 'chpasswd',
                'exit_code' => 0,
                'timed_out' => false,
            ], $execLogs[0]['context']);

            $harness->assertNoSecretLeaks([
                $secretArg,
                $secretStdout,
                $secretStderr,
                $secretFileContent,
            ]);
        } finally {
            $harness->tearDown();
        }
    }
}
