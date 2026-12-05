<?php

declare(strict_types=1);

namespace Tests\Unit\Logging;

use App\Logging\RedactSensitiveContextProcessor;
use App\Logging\SensitiveContextTap;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;
use Monolog\Level;
use Monolog\LogRecord;
use stdClass;
use Tests\TestCase;

final class RedactSensitiveContextProcessorTest extends TestCase
{
    public function test_processor_scrubs_sensitive_keys_in_context_and_extra(): void
    {
        $processor = new RedactSensitiveContextProcessor;

        $secrets = [
            'plain-pass-1',
            'plain-confirm-2',
            '$6$rounds=4096$testsalt$secrethash3',
            'passwd-secret-4',
            'GenPassSecret-5',
            'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAISecretKey6',
            'root:chpasswd-secret-7',
            'nested-pass-8',
            '$6$nested$hash9',
            'extra-secret-10',
            'extra-gen-11',
        ];

        $record = new LogRecord(
            datetime: new DateTimeImmutable,
            channel: 'test',
            level: Level::Info,
            message: 'Guest provisioning event',
            context: [
                'vm_id' => 42,
                'password' => $secrets[0],
                'Password_Confirmation' => $secrets[1],
                'hashed_passwd' => $secrets[2],
                'PASSWD' => $secrets[3],
                'Generated_Password' => $secrets[4],
                'ssh_authorized_keys' => [$secrets[5]],
                'chpasswd' => $secrets[6],
                'nested' => [
                    'hostname' => 'web-01',
                    'deep' => [
                        'Password' => $secrets[7],
                        'HASHED_PASSWD' => $secrets[8],
                        'safe' => 'ok',
                    ],
                ],
                'items' => [
                    0 => ['passwd' => 'indexed-secret', 'label' => 'keep'],
                ],
            ],
            extra: [
                'request_id' => 'req-123',
                'password' => $secrets[9],
                'nested_extra' => [
                    'generated_password' => $secrets[10],
                    'node' => 'hv-01',
                ],
            ],
        );

        $processed = $processor($record);

        $this->assertSame(42, $processed->context['vm_id']);
        $this->assertSame('[REDACTED]', $processed->context['password']);
        $this->assertSame('[REDACTED]', $processed->context['Password_Confirmation']);
        $this->assertSame('[REDACTED]', $processed->context['hashed_passwd']);
        $this->assertSame('[REDACTED]', $processed->context['PASSWD']);
        $this->assertSame('[REDACTED]', $processed->context['Generated_Password']);
        $this->assertSame('[REDACTED]', $processed->context['ssh_authorized_keys']);
        $this->assertSame('[REDACTED]', $processed->context['chpasswd']);

        $nested = $processed->context['nested'];
        $this->assertIsArray($nested);
        $this->assertSame('web-01', $nested['hostname']);

        $deep = $nested['deep'];
        $this->assertIsArray($deep);
        $this->assertSame('[REDACTED]', $deep['Password']);
        $this->assertSame('[REDACTED]', $deep['HASHED_PASSWD']);
        $this->assertSame('ok', $deep['safe']);

        $items = $processed->context['items'];
        $this->assertIsArray($items);
        $item0 = $items[0];
        $this->assertIsArray($item0);
        $this->assertSame('[REDACTED]', $item0['passwd']);
        $this->assertSame('keep', $item0['label']);

        $this->assertSame('req-123', $processed->extra['request_id']);
        $this->assertSame('[REDACTED]', $processed->extra['password']);

        $nestedExtra = $processed->extra['nested_extra'];
        $this->assertIsArray($nestedExtra);
        $this->assertSame('[REDACTED]', $nestedExtra['generated_password']);
        $this->assertSame('hv-01', $nestedExtra['node']);

        $serialized = json_encode([$processed->context, $processed->extra]);
        $this->assertIsString($serialized);
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $serialized);
        }
        $this->assertStringNotContainsString('indexed-secret', $serialized);
    }

    public function test_processor_leaves_objects_scalars_and_null_under_safe_keys_intact(): void
    {
        $processor = new RedactSensitiveContextProcessor;
        $obj = new stdClass;
        $obj->name = 'instance-a';

        $record = new LogRecord(
            datetime: new DateTimeImmutable,
            channel: 'test',
            level: Level::Debug,
            message: 'Safe values',
            context: [
                'object' => $obj,
                'nullable' => null,
                'flag' => true,
                'count' => 7,
                0 => 'zero-indexed',
            ],
            extra: [],
        );

        $processed = $processor($record);

        $this->assertSame($obj, $processed->context['object']);
        $this->assertNull($processed->context['nullable']);
        $this->assertTrue($processed->context['flag']);
        $this->assertSame(7, $processed->context['count']);
        $this->assertSame('zero-indexed', $processed->context[0]);
    }

    public function test_logging_channels_configure_sensitive_context_tap(): void
    {
        $expectedChannels = [
            'audit_file',
            'single',
            'daily',
            'monthly',
            'slack',
            'papertrail',
            'stderr',
            'syslog',
            'errorlog',
        ];

        foreach ($expectedChannels as $channel) {
            $taps = config("logging.channels.{$channel}.tap");
            $this->assertIsArray($taps, "Channel [{$channel}] must define a tap array.");
            $this->assertContains(SensitiveContextTap::class, $taps);
        }
    }

    public function test_laravel_single_channel_scrubs_secrets_written_to_disk(): void
    {
        $tempLogPath = sys_get_temp_dir().'/ognivo-scrub-test-'.bin2hex(random_bytes(8)).'.log';
        $originalPath = config('logging.channels.single.path');

        $secretPassword = 'PlainSecretPassword!987';
        $secretHash = '$6$rounds=4096$saltsalt$hashedsecretvalue987';
        $secretGenerated = 'GenSecretOneTime!654';

        try {
            config(['logging.channels.single.path' => $tempLogPath]);
            Log::forgetChannel('single');

            Log::channel('single')->info('Provisioning VM credentials test', [
                'vm_id' => 101,
                'password' => $secretPassword,
                'hashed_passwd' => $secretHash,
                'generated_password' => $secretGenerated,
                'safe_field' => 'non-sensitive-marker',
            ]);

            $this->assertFileExists($tempLogPath);
            $contents = file_get_contents($tempLogPath);
            $this->assertIsString($contents);

            $this->assertStringNotContainsString($secretPassword, $contents);
            $this->assertStringNotContainsString($secretHash, $contents);
            $this->assertStringNotContainsString($secretGenerated, $contents);
            $this->assertStringContainsString('[REDACTED]', $contents);
            $this->assertStringContainsString('non-sensitive-marker', $contents);
        } finally {
            config(['logging.channels.single.path' => $originalPath]);
            Log::forgetChannel('single');
            if (file_exists($tempLogPath)) {
                @unlink($tempLogPath);
            }
        }
    }
}
