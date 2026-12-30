<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Hypervisor;

use App\Models\Host;
use App\Services\Hypervisor\Transports\WebSocketIncusEventTransport;
use Illuminate\Support\Facades\Log;
use Ratchet\RFC6455\Messaging\Frame;
use RuntimeException;
use Tests\TestCase;

final class WebSocketIncusEventTransportTest extends TestCase
{
    public function test_build_masked_pong_frame_sets_mask_bit_and_echoes_payload(): void
    {
        $transport = new WebSocketIncusEventTransport;

        foreach (['', 'incus-ping-payload', "bin-\x00\x01\xfe\xff"] as $payload) {
            $frame = $transport->buildMaskedPongFrame($payload);
            $raw = $frame->getContents();

            $this->assertTrue($frame->isFinal());
            $this->assertSame(Frame::OP_PONG, $frame->getOpcode());
            $this->assertTrue($frame->isMasked());
            $this->assertGreaterThanOrEqual(2 + Frame::MASK_LENGTH, strlen($raw));
            $this->assertSame(0x80, ord($raw[1]) & 0x80, 'RFC 6455 client PONG mask bit must be set.');
            $this->assertSame($payload, $frame->getPayload());

            // Verify raw wire bytes decode back to the exact echoed payload via a fresh Frame
            $decoded = new Frame;
            $decoded->addBuffer($raw);
            $this->assertTrue($decoded->isCoalesced());
            $this->assertTrue($decoded->isMasked());
            $this->assertSame(Frame::OP_PONG, $decoded->getOpcode());
            $this->assertSame($payload, $decoded->getPayload());
        }
    }

    public function test_build_masked_ping_frame_sets_mask_bit(): void
    {
        $transport = new WebSocketIncusEventTransport;
        $frame = $transport->buildMaskedPingFrame('keepalive');
        $raw = $frame->getContents();

        $this->assertTrue($frame->isFinal());
        $this->assertSame(Frame::OP_PING, $frame->getOpcode());
        $this->assertTrue($frame->isMasked());
        $this->assertSame(0x80, ord($raw[1]) & 0x80, 'RFC 6455 client PING mask bit must be set.');
        $this->assertSame('keepalive', $frame->getPayload());
    }

    public function test_listen_logs_clean_disconnect_and_delays_before_reconnect(): void
    {
        Log::spy();

        $host = new Host([
            'name' => 'unit-incus-host',
            'endpoint_url' => 'https://192.0.2.10:8443',
            'driver' => 'incus',
        ]);

        $transport = new class extends WebSocketIncusEventTransport
        {
            public int $connectCalls = 0;

            /** @var list<int> */
            public array $sleeps = [];

            public function connectAndStream(Host $host, callable $onEvent, ?callable $shouldStop = null): void
            {
                $this->connectCalls++;
            }

            protected function sleepSeconds(int $seconds): void
            {
                $this->sleeps[] = $seconds;
            }
        };

        $transport->listen(
            $host,
            static function (): void {},
            static function () use ($transport): bool {
                return $transport->connectCalls >= 2;
            }
        );

        $this->assertSame(2, $transport->connectCalls);
        $this->assertSame([1, 1], $transport->sleeps, 'Expected a 2s delay between clean disconnect and reconnect.');

        Log::shouldHaveReceived('info')
            ->once()
            ->withArgs(static function (mixed $message): bool {
                return is_string($message)
                    && str_contains($message, 'closed cleanly')
                    && str_contains($message, 'unit-incus-host')
                    && str_contains($message, 'Reconnecting in 2s');
            });
    }

    public function test_listen_respects_should_stop_immediately_after_clean_disconnect(): void
    {
        Log::spy();

        $host = new Host([
            'name' => 'unit-incus-stop',
            'endpoint_url' => 'https://192.0.2.11:8443',
            'driver' => 'incus',
        ]);

        $shouldStop = false;

        $transport = new class($shouldStop) extends WebSocketIncusEventTransport
        {
            public int $connectCalls = 0;

            /** @var list<int> */
            public array $sleeps = [];

            public function __construct(private bool &$stopFlag)
            {
                parent::__construct();
            }

            public function connectAndStream(Host $host, callable $onEvent, ?callable $shouldStop = null): void
            {
                $this->connectCalls++;
                $this->stopFlag = true;
            }

            protected function sleepSeconds(int $seconds): void
            {
                $this->sleeps[] = $seconds;
            }
        };

        $transport->listen(
            $host,
            static function (): void {},
            static function () use (&$shouldStop): bool {
                return $shouldStop;
            }
        );

        $this->assertSame(1, $transport->connectCalls);
        $this->assertSame([], $transport->sleeps);
        Log::shouldNotHaveReceived('info');
    }

    public function test_stream_frames_replies_to_ping_with_masked_pong_echoing_payload(): void
    {
        [$client, $server] = $this->createSocketPair();
        stream_set_blocking($server, false);

        $host = new Host([
            'name' => 'unit-incus-pong',
            'endpoint_url' => 'https://192.0.2.12:8443',
            'driver' => 'incus',
        ]);

        $serverPing = new Frame('hello-incus', true, Frame::OP_PING);
        fwrite($server, $serverPing->getContents());
        stream_socket_shutdown($server, STREAM_SHUT_WR);

        $transport = new class extends WebSocketIncusEventTransport
        {
            /** @param resource $socket */
            public function runStream($socket, Host $host): void
            {
                $this->streamFrames($socket, $host, static function (): void {});
            }
        };

        $transport->runStream($client, $host);

        $wire = stream_get_contents($server);
        fclose($server);

        $this->assertIsString($wire);
        $decoded = new Frame;
        $decoded->addBuffer($wire);
        $this->assertTrue($decoded->isCoalesced());
        $this->assertSame(Frame::OP_PONG, $decoded->getOpcode());
        $this->assertTrue($decoded->isMasked());
        $this->assertSame(0x80, ord($wire[1]) & 0x80);
        $this->assertSame('hello-incus', $decoded->getPayload());
    }

    public function test_stream_frames_sends_masked_ping_every_10s_and_times_out_after_30s_of_silence(): void
    {
        Log::spy();

        [$client, $server] = $this->createSocketPair();
        stream_set_blocking($server, false);

        $host = new Host([
            'name' => 'unit-incus-keepalive',
            'endpoint_url' => 'https://192.0.2.13:8443',
            'driver' => 'incus',
        ]);

        $transport = new class extends WebSocketIncusEventTransport
        {
            public float $clock = 100.0;

            /** @param resource $socket */
            public function runStream($socket, Host $host): void
            {
                $this->streamFrames($socket, $host, static function (): void {});
            }

            protected function now(): float
            {
                return $this->clock;
            }

            protected function readSocketChunk($socket): string|false|null
            {
                $this->clock += 5.0;

                return null;
            }
        };

        $transport->runStream($client, $host);

        $wire = stream_get_contents($server);
        fclose($server);

        $this->assertIsString($wire);
        $frames = $this->parseAllFrames($wire);
        $this->assertCount(2, $frames, 'Expected masked client PING frames at 10s and 20s before 30s timeout.');

        foreach ($frames as $frame) {
            $this->assertSame(Frame::OP_PING, $frame->getOpcode());
            $this->assertTrue($frame->isMasked());
            $this->assertTrue($frame->isFinal());
        }

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(static function (mixed $message): bool {
                return is_string($message)
                    && str_contains($message, 'no bytes received for 30s')
                    && str_contains($message, 'unit-incus-keepalive');
            });
    }

    public function test_stream_frames_resets_read_timeout_when_bytes_arrive(): void
    {
        Log::spy();

        [$client, $server] = $this->createSocketPair();
        fclose($server);

        $host = new Host([
            'name' => 'unit-incus-reset',
            'endpoint_url' => 'https://192.0.2.14:8443',
            'driver' => 'incus',
        ]);

        $transport = new class extends WebSocketIncusEventTransport
        {
            public float $clock = 0.0;

            public int $polls = 0;

            /** @param resource $socket */
            public function runStream($socket, Host $host, callable $shouldStop): void
            {
                $this->streamFrames($socket, $host, static function (): void {}, $shouldStop);
            }

            protected function now(): float
            {
                return $this->clock;
            }

            protected function readSocketChunk($socket): string|false|null
            {
                $this->polls++;
                $this->clock += 20.0;

                if ($this->polls === 1) {
                    // Deliver a harmless empty server PONG frame to keep the connection alive past 30s total.
                    return (new Frame('', true, Frame::OP_PONG))->getContents();
                }

                return null;
            }
        };

        $transport->runStream($client, $host, static function () use ($transport): bool {
            return $transport->polls >= 2;
        });

        Log::shouldNotHaveReceived('warning');
    }

    /**
     * @return array{0: resource, 1: resource}
     */
    private function createSocketPair(): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if (! is_array($pair) || count($pair) !== 2) {
            throw new RuntimeException('Failed to create Unix socket pair.');
        }

        return [$pair[0], $pair[1]];
    }

    /**
     * @return list<Frame>
     */
    private function parseAllFrames(string $wire): array
    {
        $frames = [];
        $remaining = $wire;

        while ($remaining !== '') {
            $frame = new Frame;
            $frame->addBuffer($remaining);
            $this->assertTrue($frame->isCoalesced());
            $remaining = $frame->extractOverflow();
            $frames[] = $frame;
        }

        return $frames;
    }
}
