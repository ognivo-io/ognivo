<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Hypervisor;

use App\Enums\Vm\InstanceType;
use App\Exceptions\AccessConflictException;
use App\Services\Hypervisor\CloudConfigComposer;
use App\Services\Hypervisor\GuestOs\Adapters\AlpineOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\BsdOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\DebianOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\RhelOsAdapter;
use App\Services\Hypervisor\GuestOs\Adapters\SuseOsAdapter;
use App\ValueObjects\Hypervisor\SshInstallSpec;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\SecretLeakHarness;
use Tests\TestCase;

final class CloudConfigComposerTest extends TestCase
{
    private CloudConfigComposer $composer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->composer = new CloudConfigComposer;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseCloudConfig(string $cloudConfig): array
    {
        $this->assertStringStartsWith("#cloud-config\n", $cloudConfig);
        $body = substr($cloudConfig, strlen("#cloud-config\n"));
        $parsed = Yaml::parse($body, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        $this->assertIsArray($parsed);

        /** @var array<string, mixed> $parsed */
        return $parsed;
    }

    public function test_composes_full_cloud_config_when_no_user_data_and_fallback_with_default_user(): void
    {
        $harness = SecretLeakHarness::capture();
        $hash = '$6$rounds=5000$saltsaltsalt1234$FakeHashPayloadMustNeverLeak1234567890';
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIMockKeyOne test@ognivo';

        try {
            $result = $this->composer->compose(
                tenantUserData: null,
                accessMethod: 'cloud_init',
                defaultUser: 'ubuntu',
                hashedPassword: $hash,
                sshPublicKeys: [$key, $key],
            );

            $this->assertNotNull($result->userData);
            $this->assertNull($result->vendorData);
            $this->assertSame([], $result->warnings);

            $parsed = $this->parseCloudConfig($result->userData);
            $this->assertTrue($parsed['ssh_pwauth']);
            $this->assertSame([
                [
                    'name' => 'ubuntu',
                    'lock_passwd' => false,
                    'sudo' => 'ALL=(ALL:ALL) ALL',
                    'groups' => ['sudo'],
                    'shell' => '/bin/bash',
                    'passwd' => $hash,
                    'ssh_authorized_keys' => [$key],
                ],
            ], $parsed['users']);

            $harness->assertNoSecretLeaks([$hash]);
        } finally {
            $harness->cleanup();
        }
    }

    public function test_composes_locked_password_when_only_ssh_keys_provided_and_no_user_data(): void
    {
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIMockKeyOnly test@ognivo';

        $result = $this->composer->compose(
            tenantUserData: '',
            accessMethod: 'cloud_init',
            defaultUser: 'debian',
            hashedPassword: null,
            sshPublicKeys: [$key],
        );

        $this->assertNotNull($result->userData);
        $parsed = $this->parseCloudConfig($result->userData);
        $this->assertFalse($parsed['ssh_pwauth']);
        $this->assertSame([
            [
                'name' => 'debian',
                'lock_passwd' => true,
                'sudo' => 'ALL=(ALL) NOPASSWD:ALL',
                'groups' => ['sudo'],
                'shell' => '/bin/bash',
                'ssh_authorized_keys' => [$key],
            ],
        ], $parsed['users']);
    }

    public function test_sc2_composes_top_level_keys_when_default_user_is_null(): void
    {
        $harness = SecretLeakHarness::capture();
        $hash = '$6$rounds=5000$sc2saltsalt12345$FakeSc2HashPayloadMustNeverLeak987654';
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIMockKeySc2 test@ognivo';

        try {
            $result = $this->composer->compose(
                tenantUserData: null,
                accessMethod: 'cloud_init',
                defaultUser: null,
                hashedPassword: $hash,
                sshPublicKeys: [$key],
            );

            $this->assertNotNull($result->userData);
            $parsed = $this->parseCloudConfig($result->userData);

            $this->assertArrayNotHasKey('users', $parsed);
            $this->assertSame([$key], $parsed['ssh_authorized_keys']);
            $this->assertSame($hash, $parsed['password']);
            $this->assertSame(['expire' => false], $parsed['chpasswd']);
            $this->assertTrue($parsed['ssh_pwauth']);

            $harness->assertNoSecretLeaks([$hash]);
        } finally {
            $harness->cleanup();
        }
    }

    public function test_merges_into_cloud_config_without_users_key(): void
    {
        $tenantYaml = "#cloud-config\nhostname: web-01\npackage_update: true\n";
        $hash = '$6$rounds=5000$saltsaltsalt1234$FakeHashNoUsersKey123456';
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIMockKeyMerge1 test@ognivo';

        $result = $this->composer->compose(
            tenantUserData: $tenantYaml,
            accessMethod: 'cloud_init',
            defaultUser: 'ubuntu',
            hashedPassword: $hash,
            sshPublicKeys: [$key],
        );

        $this->assertNotNull($result->userData);
        $parsed = $this->parseCloudConfig($result->userData);

        $this->assertSame('web-01', $parsed['hostname']);
        $this->assertTrue($parsed['package_update']);
        $this->assertTrue($parsed['ssh_pwauth']);
        $this->assertSame([
            [
                'name' => 'ubuntu',
                'lock_passwd' => false,
                'sudo' => 'ALL=(ALL:ALL) ALL',
                'groups' => ['sudo'],
                'shell' => '/bin/bash',
                'passwd' => $hash,
                'ssh_authorized_keys' => [$key],
            ],
        ], $parsed['users']);
    }

    public function test_merges_deduped_ssh_keys_and_password_into_existing_default_user_entry(): void
    {
        $existingKey = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIExistingKey tenant@ognivo';
        $newKey = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAINewManagedKey panel@ognivo';
        $hash = '$6$rounds=5000$saltsaltsalt1234$FakeHashExistingUser12345';

        $tenantYaml = <<<YAML
#cloud-config
users:
  - name: ubuntu
    sudo: ALL=(ALL) NOPASSWD:ALL
    lock_passwd: true
    ssh_authorized_keys:
      - {$existingKey}
YAML;

        $result = $this->composer->compose(
            tenantUserData: $tenantYaml,
            accessMethod: 'cloud_init',
            defaultUser: 'ubuntu',
            hashedPassword: $hash,
            sshPublicKeys: [$existingKey, $newKey],
        );

        $this->assertNotNull($result->userData);
        $parsed = $this->parseCloudConfig($result->userData);

        $this->assertTrue($parsed['ssh_pwauth']);
        $this->assertSame([
            [
                'name' => 'ubuntu',
                'sudo' => 'ALL=(ALL) NOPASSWD:ALL',
                'lock_passwd' => false,
                'ssh_authorized_keys' => [$existingKey, $newKey],
                'passwd' => $hash,
            ],
        ], $parsed['users']);
    }

    public function test_merges_into_users_list_containing_default_token(): void
    {
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIDefaultTokenKey panel@ognivo';
        $tenantYaml = "#cloud-config\nusers:\n  - default\n  - name: ops\n";

        $result = $this->composer->compose(
            tenantUserData: $tenantYaml,
            accessMethod: 'cloud_init',
            defaultUser: 'ubuntu',
            hashedPassword: null,
            sshPublicKeys: [$key],
        );

        $this->assertNotNull($result->userData);
        $parsed = $this->parseCloudConfig($result->userData);

        $this->assertSame([], $result->warnings);
        $this->assertFalse($parsed['ssh_pwauth']);
        $this->assertSame([
            'default',
            ['name' => 'ops'],
            [
                'name' => 'ubuntu',
                'lock_passwd' => true,
                'sudo' => 'ALL=(ALL) NOPASSWD:ALL',
                'groups' => ['sudo'],
                'shell' => '/bin/bash',
                'ssh_authorized_keys' => [$key],
            ],
        ], $parsed['users']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function duplicatePasswordFieldProvider(): array
    {
        return [
            'passwd' => ['passwd'],
            'hashed_passwd' => ['hashed_passwd'],
            'plain_text_passwd' => ['plain_text_passwd'],
        ];
    }

    #[DataProvider('duplicatePasswordFieldProvider')]
    public function test_throws_access_conflict_422_on_duplicate_user_password(string $passwordField): void
    {
        $harness = SecretLeakHarness::capture();
        $hash = '$6$rounds=5000$saltsaltsalt1234$FakeHashConflictSecret987654321';
        $tenantYaml = "#cloud-config\nusers:\n  - name: ubuntu\n    {$passwordField}: existing-secret\n";

        try {
            try {
                $this->composer->compose(
                    tenantUserData: $tenantYaml,
                    accessMethod: 'cloud_init',
                    defaultUser: 'ubuntu',
                    hashedPassword: $hash,
                    sshPublicKeys: [],
                );
                $this->fail('Expected AccessConflictException.');
            } catch (AccessConflictException $e) {
                $this->assertSame('password', $e->field);
                $this->assertStringNotContainsString($hash, $e->getMessage());

                $response = $e->render(Request::create('/'));
                $this->assertSame(422, $response->getStatusCode());
                $payload = $response->getData(true);
                $this->assertSame([
                    'message' => $e->getMessage(),
                    'code' => 'ACCESS_CONFLICT',
                    'errors' => [
                        'password' => [$e->getMessage()],
                    ],
                ], $payload);
            }

            $harness->assertNoSecretLeaks([$hash]);
        } finally {
            $harness->cleanup();
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function disabledSshPwauthProvider(): array
    {
        return [
            'boolean false' => ['false'],
            'string no' => ["'no'"],
            'integer zero' => ['0'],
        ];
    }

    #[DataProvider('disabledSshPwauthProvider')]
    public function test_throws_access_conflict_422_when_ssh_pwauth_is_disabled(string $pwauthValue): void
    {
        $harness = SecretLeakHarness::capture();
        $hash = '$6$rounds=5000$saltsaltsalt1234$FakeHashPwauthConflict998877';
        $tenantYaml = "#cloud-config\nssh_pwauth: {$pwauthValue}\n";

        try {
            try {
                $this->composer->compose(
                    tenantUserData: $tenantYaml,
                    accessMethod: 'cloud_init',
                    defaultUser: 'ubuntu',
                    hashedPassword: $hash,
                    sshPublicKeys: [],
                );
                $this->fail('Expected AccessConflictException.');
            } catch (AccessConflictException $e) {
                $this->assertSame('password', $e->field);
                $response = $e->render(Request::create('/'));
                $this->assertSame(422, $response->getStatusCode());
                $payload = $response->getData(true);
                $this->assertIsArray($payload);
                $this->assertSame('ACCESS_CONFLICT', $payload['code']);
            }

            $harness->assertNoSecretLeaks([$hash]);
        } finally {
            $harness->cleanup();
        }
    }

    public function test_does_not_recreate_missing_default_user_and_emits_warning(): void
    {
        $tenantYaml = "#cloud-config\nusers:\n  - name: custom\n    sudo: ALL=(ALL) NOPASSWD:ALL\n";

        $result = $this->composer->compose(
            tenantUserData: $tenantYaml,
            accessMethod: 'cloud_init',
            defaultUser: 'ubuntu',
            hashedPassword: '$6$rounds=5000$saltsaltsalt1234$ShouldNotBeInjected',
            sshPublicKeys: ['ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIShouldNotBeInjected'],
        );

        // Neither users nor anything else was modified, so original payload passes verbatim.
        $this->assertSame($tenantYaml, $result->userData);
        $this->assertSame(['default_user_missing'], $result->warnings);
    }

    public function test_leaves_disable_root_and_related_keys_untouched_and_emits_warning_for_root_user(): void
    {
        $tenantYaml = "#cloud-config\ndisable_root: true\ndisable_root_opts: no-port-forwarding\nssh_deletekeys: false\n";
        $hash = '$6$rounds=5000$saltsaltsalt1234$RootUserHash123456';

        $result = $this->composer->compose(
            tenantUserData: $tenantYaml,
            accessMethod: 'cloud_init',
            defaultUser: 'root',
            hashedPassword: $hash,
            sshPublicKeys: [],
        );

        $this->assertContains('root_ssh_disabled', $result->warnings);
        $this->assertNotNull($result->userData);
        $parsed = $this->parseCloudConfig($result->userData);

        $this->assertTrue($parsed['disable_root']);
        $this->assertSame('no-port-forwarding', $parsed['disable_root_opts']);
        $this->assertFalse($parsed['ssh_deletekeys']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function nonYamlPayloadProvider(): array
    {
        return [
            'shell script' => ["#!/bin/sh\necho 'hello world'\n"],
            'multipart' => ["Content-Type: multipart/mixed; boundary=\"==BOUNDARY==\"\nMIME-Version: 1.0\n"],
            'cloud-init include' => ["#include\nhttps://example.invalid/cloud-init\n"],
            'jinja template' => ["## template: jinja\n#cloud-config\nhostname: {{ ds.meta_data.name }}\n"],
            'gzip binary' => ["\x1f\x8b\x08\x00\x00\x00\x00\x00\x02\xff"],
        ];
    }

    #[DataProvider('nonYamlPayloadProvider')]
    public function test_non_yaml_user_data_passes_verbatim_and_routes_managed_config_to_vendor_data(string $payload): void
    {
        $hash = '$6$rounds=5000$saltsaltsalt1234$NonYamlHash123456';
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAINonYamlKey test@ognivo';
        $alpine = new AlpineOsAdapter;

        $result = $this->composer->compose(
            tenantUserData: $payload,
            accessMethod: 'cloud_init',
            defaultUser: 'alpine',
            hashedPassword: $hash,
            sshPublicKeys: [$key],
            sshInstallSpec: $alpine->sshInstallSpec(),
            osAdapter: $alpine,
            instanceType: InstanceType::VirtualMachine,
            dnsServers: ['1.1.1.1'],
        );

        $this->assertSame($payload, $result->userData);
        $this->assertNotNull($result->vendorData);

        $vendor = $this->parseCloudConfig($result->vendorData);
        $this->assertTrue($vendor['manage_resolv_conf']);
        $this->assertSame(['nameservers' => ['1.1.1.1']], $vendor['resolv_conf']);
        $this->assertTrue($vendor['ssh_pwauth']);
        $this->assertSame(['openssh', 'sudo'], $vendor['packages']);
        $this->assertSame(['rc-update add sshd default', 'rc-service sshd start'], $vendor['runcmd']);
        $this->assertSame([
            [
                'name' => 'alpine',
                'lock_passwd' => false,
                'sudo' => 'ALL=(ALL:ALL) ALL',
                'groups' => ['wheel'],
                'shell' => '/bin/sh',
                'passwd' => $hash,
                'ssh_authorized_keys' => [$key],
            ],
        ], $vendor['users']);
    }

    public function test_non_yaml_user_data_with_bsd_routed_mode_puts_routing_into_vendor_data(): void
    {
        $script = "#!/bin/sh\necho custom\n";
        $bsd = new BsdOsAdapter;

        $result = $this->composer->compose(
            tenantUserData: $script,
            accessMethod: 'exec',
            defaultUser: 'freebsd',
            hashedPassword: null,
            sshPublicKeys: [],
            osAdapter: $bsd,
            instanceType: InstanceType::VirtualMachine,
            isRoutedMode: true,
        );

        $this->assertSame($script, $result->userData);
        $this->assertNotNull($result->vendorData);
        $vendor = $this->parseCloudConfig($result->vendorData);
        $this->assertArrayHasKey('write_files', $vendor);
        $this->assertIsArray($vendor['write_files']);
        $this->assertSame('/etc/rc.conf.d/routing', $vendor['write_files'][0]['path']);
    }

    public function test_rejects_user_data_exceeding_64kb_limit(): void
    {
        $oversized = "#cloud-config\nkey: ".str_repeat('a', CloudConfigComposer::MAX_USER_DATA_BYTES);

        try {
            $this->composer->compose(
                tenantUserData: $oversized,
                accessMethod: 'none',
                defaultUser: 'ubuntu',
                hashedPassword: null,
                sshPublicKeys: [],
            );
            $this->fail('Expected ValidationException for oversized user-data.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cloud_init.user-data', $e->errors());
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidYamlProvider(): array
    {
        return [
            'syntax error' => ["#cloud-config\nusers:\n  - [unclosed\n"],
            'php object tag' => ["#cloud-config\nfoo: !php/object 'O:8:\"stdClass\":0:{}'\n"],
            'php constant tag' => ["#cloud-config\nfoo: !php/const PHP_VERSION\n"],
            'scalar root' => ["#cloud-config\njust a plain string\n"],
            'list root' => ["#cloud-config\n- item1\n- item2\n"],
        ];
    }

    #[DataProvider('invalidYamlProvider')]
    public function test_rejects_invalid_or_unsafe_cloud_config_yaml(string $yaml): void
    {
        try {
            $this->composer->validateTenantUserData($yaml);
            $this->fail('Expected ValidationException for invalid YAML.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cloud_init.user-data', $e->errors());
        }
    }

    public function test_exec_access_method_passes_user_data_verbatim_and_only_collects_warnings(): void
    {
        $tenantYaml = "#cloud-config\n# preserve comment\nssh_pwauth: false\ndisable_root: true\nusers:\n  - name: custom\n    passwd: existing\n";
        $rhel = new RhelOsAdapter;

        $result = $this->composer->compose(
            tenantUserData: $tenantYaml,
            accessMethod: 'exec',
            defaultUser: 'root',
            hashedPassword: '$6$rounds=5000$saltsaltsalt1234$IgnoredOnExecPath',
            sshPublicKeys: ['ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIIgnoredOnExec'],
            sshInstallSpec: $rhel->sshInstallSpec(),
            osAdapter: $rhel,
            instanceType: InstanceType::Container,
            dnsServers: ['9.9.9.9'],
        );

        // R5: tenant user-data passes verbatim; no credentials or sshInstallSpec injected; no ACCESS_CONFLICT thrown.
        $this->assertSame($tenantYaml, $result->userData);
        $this->assertSame(['root_ssh_disabled', 'default_user_missing'], $result->warnings);
        $this->assertNotNull($result->vendorData);
        $this->assertStringContainsString('/etc/resolv.conf', $result->vendorData);
    }

    public function test_exec_and_none_merge_routed_user_data_when_routed_mode_is_enabled(): void
    {
        $tenantYaml = "#cloud-config\nhostname: bsd-routed\n";
        $bsd = new BsdOsAdapter;
        $ubuntu = new DebianOsAdapter;

        $bsdResult = $this->composer->compose(
            tenantUserData: $tenantYaml,
            accessMethod: 'none',
            defaultUser: 'freebsd',
            hashedPassword: null,
            sshPublicKeys: [],
            osAdapter: $bsd,
            instanceType: InstanceType::VirtualMachine,
            isRoutedMode: true,
        );

        $this->assertNotNull($bsdResult->userData);
        $parsedBsd = $this->parseCloudConfig($bsdResult->userData);
        $this->assertSame('bsd-routed', $parsedBsd['hostname']);
        $this->assertIsArray($parsedBsd['write_files']);
        $this->assertSame('/etc/rc.conf.d/routing', $parsedBsd['write_files'][0]['path']);

        $ubuntuResult = $this->composer->compose(
            tenantUserData: $tenantYaml,
            accessMethod: 'exec',
            defaultUser: 'ubuntu',
            hashedPassword: null,
            sshPublicKeys: [],
            osAdapter: $ubuntu,
            instanceType: InstanceType::VirtualMachine,
            isRoutedMode: true,
        );

        $this->assertSame($tenantYaml, $ubuntuResult->userData);

        $ubuntuNullResult = $this->composer->compose(
            tenantUserData: null,
            accessMethod: 'exec',
            defaultUser: 'ubuntu',
            hashedPassword: null,
            sshPublicKeys: [],
            osAdapter: $ubuntu,
            instanceType: InstanceType::VirtualMachine,
            isRoutedMode: true,
        );

        $this->assertNull($ubuntuNullResult->userData);
    }

    public function test_merges_ssh_install_spec_packages_and_runcmd_into_existing_cloud_config(): void
    {
        $tenantYaml = "#cloud-config\npackages:\n  - curl\n  - openssh-server\nruncmd:\n  - echo init\n";
        $spec = new SshInstallSpec(
            packages: ['openssh-server', 'ca-certificates'],
            installCommands: ['dnf install -y openssh-server'],
            enableStartCommands: ['systemctl enable --now sshd'],
            verifyCommand: 'systemctl is-active --quiet sshd',
            cloudInitRuncmd: ['systemctl enable --now sshd'],
        );

        $result = $this->composer->compose(
            tenantUserData: $tenantYaml,
            accessMethod: 'cloud_init',
            defaultUser: 'rocky',
            hashedPassword: null,
            sshPublicKeys: [],
            sshInstallSpec: $spec,
        );

        $this->assertNotNull($result->userData);
        $parsed = $this->parseCloudConfig($result->userData);

        $this->assertSame(['curl', 'openssh-server', 'ca-certificates'], $parsed['packages']);
        $this->assertSame(['echo init', 'systemctl enable --now sshd'], $parsed['runcmd']);
    }

    public function test_safely_quotes_yaml_special_characters_in_ssh_keys_and_user_strings(): void
    {
        $maliciousKey = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIMockKey user: {admin} #comment\nruncmd:\n  - touch /tmp/pwned";

        $result = $this->composer->compose(
            tenantUserData: null,
            accessMethod: 'cloud_init',
            defaultUser: 'ubuntu',
            hashedPassword: null,
            sshPublicKeys: [$maliciousKey],
        );

        $this->assertNotNull($result->userData);
        $parsed = $this->parseCloudConfig($result->userData);

        // Must NOT inject a top-level or nested runcmd key.
        $this->assertArrayNotHasKey('runcmd', $parsed);
        $this->assertIsArray($parsed['users']);
        $this->assertIsArray($parsed['users'][0]);
        $this->assertSame([$maliciousKey], $parsed['users'][0]['ssh_authorized_keys']);
    }

    public function test_injects_sudo_when_merging_existing_user_without_sudo_in_password_and_key_only_modes(): void
    {
        $hash = '$6$rounds=5000$saltsaltsalt1234$MergeSudoHash123456';
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIMergeSudoKey test@ognivo';
        $tenantYaml = "#cloud-config\nusers:\n  - name: rocky\n    gecos: Rocky User\n";

        $passwordResult = $this->composer->compose(
            tenantUserData: $tenantYaml,
            accessMethod: 'cloud_init',
            defaultUser: 'rocky',
            hashedPassword: $hash,
            sshPublicKeys: [],
            osAdapter: new RhelOsAdapter,
        );

        $this->assertNotNull($passwordResult->userData);
        $parsedPassword = $this->parseCloudConfig($passwordResult->userData);
        $this->assertTrue($parsedPassword['ssh_pwauth']);
        $this->assertSame([
            [
                'name' => 'rocky',
                'gecos' => 'Rocky User',
                'passwd' => $hash,
                'lock_passwd' => false,
                'sudo' => 'ALL=(ALL:ALL) ALL',
            ],
        ], $parsedPassword['users']);

        $keyOnlyResult = $this->composer->compose(
            tenantUserData: $tenantYaml,
            accessMethod: 'cloud_init',
            defaultUser: 'rocky',
            hashedPassword: null,
            sshPublicKeys: [$key],
            osAdapter: new RhelOsAdapter,
        );

        $this->assertNotNull($keyOnlyResult->userData);
        $parsedKeyOnly = $this->parseCloudConfig($keyOnlyResult->userData);
        $this->assertFalse($parsedKeyOnly['ssh_pwauth']);
        $this->assertSame([
            [
                'name' => 'rocky',
                'gecos' => 'Rocky User',
                'ssh_authorized_keys' => [$key],
                'sudo' => 'ALL=(ALL) NOPASSWD:ALL',
            ],
        ], $parsedKeyOnly['users']);
    }

    public function test_preserves_explicit_ssh_pwauth_in_key_only_mode(): void
    {
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIExplicitPwauthKey test@ognivo';
        $tenantYaml = "#cloud-config\nssh_pwauth: true\n";

        $result = $this->composer->compose(
            tenantUserData: $tenantYaml,
            accessMethod: 'cloud_init',
            defaultUser: 'ubuntu',
            hashedPassword: null,
            sshPublicKeys: [$key],
        );

        $this->assertNotNull($result->userData);
        $parsed = $this->parseCloudConfig($result->userData);
        $this->assertTrue($parsed['ssh_pwauth']);
    }

    public function test_root_user_does_not_get_sudo_groups_or_shell_injected(): void
    {
        $hash = '$6$rounds=5000$saltsaltsalt1234$RootNoSudoHash12345';
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIRootNoSudoKey test@ognivo';

        // Fresh users entry for root in password mode
        $freshResult = $this->composer->compose(
            tenantUserData: null,
            accessMethod: 'cloud_init',
            defaultUser: 'root',
            hashedPassword: $hash,
            sshPublicKeys: [$key],
            osAdapter: new DebianOsAdapter,
        );

        $this->assertNotNull($freshResult->userData);
        $parsedFresh = $this->parseCloudConfig($freshResult->userData);
        $this->assertTrue($parsedFresh['ssh_pwauth']);
        $this->assertFalse($parsedFresh['disable_root']);
        $this->assertSame([
            [
                'name' => 'root',
                'lock_passwd' => false,
                'passwd' => $hash,
                'ssh_authorized_keys' => [$key],
            ],
        ], $parsedFresh['users']);

        // Merged existing root entry in key-only mode
        $mergedResult = $this->composer->compose(
            tenantUserData: "#cloud-config\nusers:\n  - name: root\n",
            accessMethod: 'cloud_init',
            defaultUser: 'root',
            hashedPassword: null,
            sshPublicKeys: [$key],
            osAdapter: new RhelOsAdapter,
        );

        $this->assertNotNull($mergedResult->userData);
        $parsedMerged = $this->parseCloudConfig($mergedResult->userData);
        $this->assertFalse($parsedMerged['ssh_pwauth']);
        $this->assertSame([
            [
                'name' => 'root',
                'ssh_authorized_keys' => [$key],
            ],
        ], $parsedMerged['users']);
    }

    public function test_fresh_user_entry_sets_groups_and_shell_per_os_adapter_family(): void
    {
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOsAdapterKey test@ognivo';

        $ubuntuResult = $this->composer->compose(
            tenantUserData: null,
            accessMethod: 'cloud_init',
            defaultUser: 'ubuntu',
            hashedPassword: null,
            sshPublicKeys: [$key],
            osAdapter: new DebianOsAdapter,
        );
        $this->assertNotNull($ubuntuResult->userData);
        $ubuntuParsed = $this->parseCloudConfig($ubuntuResult->userData);
        $this->assertIsArray($ubuntuParsed['users']);
        $ubuntuUser = $ubuntuParsed['users'][0];
        $this->assertIsArray($ubuntuUser);
        $this->assertSame(['sudo'], $ubuntuUser['groups']);
        $this->assertSame('/bin/bash', $ubuntuUser['shell']);

        $rhelResult = $this->composer->compose(
            tenantUserData: null,
            accessMethod: 'cloud_init',
            defaultUser: 'rocky',
            hashedPassword: null,
            sshPublicKeys: [$key],
            osAdapter: new RhelOsAdapter,
        );
        $this->assertNotNull($rhelResult->userData);
        $rhelParsed = $this->parseCloudConfig($rhelResult->userData);
        $this->assertIsArray($rhelParsed['users']);
        $rhelUser = $rhelParsed['users'][0];
        $this->assertIsArray($rhelUser);
        $this->assertSame(['wheel'], $rhelUser['groups']);
        $this->assertSame('/bin/bash', $rhelUser['shell']);

        $alpineResult = $this->composer->compose(
            tenantUserData: null,
            accessMethod: 'cloud_init',
            defaultUser: 'alpine',
            hashedPassword: null,
            sshPublicKeys: [$key],
            osAdapter: new AlpineOsAdapter,
        );
        $this->assertNotNull($alpineResult->userData);
        $alpineParsed = $this->parseCloudConfig($alpineResult->userData);
        $this->assertIsArray($alpineParsed['users']);
        $alpineUser = $alpineParsed['users'][0];
        $this->assertIsArray($alpineUser);
        $this->assertSame(['wheel'], $alpineUser['groups']);
        $this->assertSame('/bin/sh', $alpineUser['shell']);

        $bsdResult = $this->composer->compose(
            tenantUserData: null,
            accessMethod: 'cloud_init',
            defaultUser: 'freebsd',
            hashedPassword: null,
            sshPublicKeys: [$key],
            osAdapter: new BsdOsAdapter,
        );
        $this->assertNotNull($bsdResult->userData);
        $bsdParsed = $this->parseCloudConfig($bsdResult->userData);
        $this->assertIsArray($bsdParsed['users']);
        $bsdUser = $bsdParsed['users'][0];
        $this->assertIsArray($bsdUser);
        $this->assertSame(['wheel'], $bsdUser['groups']);
        $this->assertSame('/bin/sh', $bsdUser['shell']);

        $suseResult = $this->composer->compose(
            tenantUserData: null,
            accessMethod: 'cloud_init',
            defaultUser: 'opensuse',
            hashedPassword: null,
            sshPublicKeys: [$key],
            osAdapter: new SuseOsAdapter,
        );
        $this->assertNotNull($suseResult->userData);
        $suseParsed = $this->parseCloudConfig($suseResult->userData);
        $this->assertIsArray($suseParsed['users']);
        $suseUser = $suseParsed['users'][0];
        $this->assertIsArray($suseUser);
        $this->assertSame(['users'], $suseUser['groups']);
        $this->assertSame('/bin/bash', $suseUser['shell']);
    }

    public function test_non_yaml_key_only_mode_sets_ssh_pwauth_false_and_nopasswd_sudo_in_vendor_data(): void
    {
        $script = "#!/bin/sh\necho custom\n";
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAINonYamlKeyOnly test@ognivo';

        $result = $this->composer->compose(
            tenantUserData: $script,
            accessMethod: 'cloud_init',
            defaultUser: 'ubuntu',
            hashedPassword: null,
            sshPublicKeys: [$key],
            osAdapter: new DebianOsAdapter,
        );

        $this->assertSame($script, $result->userData);
        $this->assertNotNull($result->vendorData);
        $vendor = $this->parseCloudConfig($result->vendorData);
        $this->assertFalse($vendor['ssh_pwauth']);
        $this->assertSame([
            [
                'name' => 'ubuntu',
                'lock_passwd' => true,
                'sudo' => 'ALL=(ALL) NOPASSWD:ALL',
                'groups' => ['sudo'],
                'shell' => '/bin/bash',
                'ssh_authorized_keys' => [$key],
            ],
        ], $vendor['users']);
    }

    public function test_ssh_pwauth_follows_explicit_ssh_password_auth_parameter(): void
    {
        $hash = '$6$rounds=5000$abcdefghijklmnop$ExampleHashedPassword1234567890';
        $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIExplicitPwauthTest12345678901234567890 explicit@test';

        $disabled = $this->composer->compose(
            tenantUserData: null,
            accessMethod: 'cloud_init',
            defaultUser: 'ubuntu',
            hashedPassword: $hash,
            sshPublicKeys: [$key],
            osAdapter: new DebianOsAdapter,
            sshPasswordAuth: false,
        );
        $this->assertNotNull($disabled->userData);
        $parsedDisabled = $this->parseCloudConfig($disabled->userData);
        $this->assertFalse($parsedDisabled['ssh_pwauth']);

        $enabled = $this->composer->compose(
            tenantUserData: null,
            accessMethod: 'cloud_init',
            defaultUser: 'ubuntu',
            hashedPassword: null,
            sshPublicKeys: [$key],
            osAdapter: new DebianOsAdapter,
            sshPasswordAuth: true,
        );
        $this->assertNotNull($enabled->userData);
        $parsedEnabled = $this->parseCloudConfig($enabled->userData);
        $this->assertTrue($parsedEnabled['ssh_pwauth']);
    }

    public function test_enforces_authoritative_hostname_and_user_in_linux_vendor_data_overriding_cloud_cfg(): void
    {
        $execNonRoot = $this->composer->compose(
            tenantUserData: null,
            accessMethod: 'exec',
            defaultUser: 'customadmin',
            hashedPassword: null,
            sshPublicKeys: [],
            osAdapter: new SuseOsAdapter,
            instanceType: InstanceType::Container,
            hostname: 'app-node-01',
        );

        $this->assertNull($execNonRoot->userData);
        $this->assertNotNull($execNonRoot->vendorData);
        $vendorNonRoot = $this->parseCloudConfig($execNonRoot->vendorData);
        $this->assertSame('app-node-01', $vendorNonRoot['hostname']);
        $this->assertFalse($vendorNonRoot['preserve_hostname']);
        $this->assertSame([
            [
                'name' => 'customadmin',
                'lock_passwd' => true,
                'groups' => ['users'],
                'shell' => '/bin/bash',
            ],
        ], $vendorNonRoot['users']);

        $execRoot = $this->composer->compose(
            tenantUserData: "#cloud-config\nhostname: tenant-host\n",
            accessMethod: 'exec',
            defaultUser: 'root',
            hashedPassword: null,
            sshPublicKeys: [],
            osAdapter: new DebianOsAdapter,
            instanceType: InstanceType::VirtualMachine,
            hostname: 'ignored-host',
        );

        $this->assertSame("#cloud-config\nhostname: tenant-host\n", $execRoot->userData);
        $this->assertNotNull($execRoot->vendorData);
        $vendorRoot = $this->parseCloudConfig($execRoot->vendorData);
        $this->assertArrayNotHasKey('hostname', $vendorRoot);
        $this->assertArrayNotHasKey('preserve_hostname', $vendorRoot);
        $this->assertSame([], $vendorRoot['users']);
        $this->assertFalse($vendorRoot['disable_root']);
    }

    public function test_suse_cloud_init_password_mode_writes_no_targetpw_sudoers_dropin(): void
    {
        $hash = '$6$rounds=5000$saltsaltsalt1234$SuseTargetPwHash12345';

        $result = $this->composer->compose(
            tenantUserData: null,
            accessMethod: 'cloud_init',
            defaultUser: 'opensuse',
            hashedPassword: $hash,
            sshPublicKeys: [],
            osAdapter: new SuseOsAdapter,
            instanceType: InstanceType::VirtualMachine,
            hostname: 'suse-vm-01',
        );

        $this->assertNotNull($result->userData);
        $userData = $this->parseCloudConfig($result->userData);
        $this->assertSame('/etc/sudoers.d/99-ognivo-access', $userData['write_files'][0]['path']);
        $this->assertSame('0440', $userData['write_files'][0]['permissions']);
        $this->assertSame(
            "Defaults:opensuse !targetpw, !rootpw, !runaspw\nopensuse ALL=(ALL:ALL) ALL\n",
            $userData['write_files'][0]['content'],
        );

        $this->assertNotNull($result->vendorData);
        $vendorData = $this->parseCloudConfig($result->vendorData);
        $this->assertSame('suse-vm-01', $vendorData['hostname']);
        $this->assertFalse($vendorData['preserve_hostname']);
        $this->assertArrayNotHasKey('users', $vendorData);
    }
}
