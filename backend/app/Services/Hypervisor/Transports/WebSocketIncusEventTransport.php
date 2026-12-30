<?php

declare(strict_types=1);

namespace App\Services\Hypervisor\Transports;

use App\Exceptions\FingerprintMismatchException;
use App\Exceptions\MissingPinException;
use App\Models\Host;
use App\Services\Hypervisor\Contracts\IncusEventTransportInterface;
use App\Services\Hypervisor\HypervisorGateway;
use App\Services\Hypervisor\TlsPeerCertificateFetcherInterface;
use App\Services\PanelCertificateService;
use App\States\Host\FingerprintMismatch;
use App\States\Host\NotTrusted;
use Illuminate\Support\Facades\Log;
use OpenSSLCertificate;
use Override;
use Ratchet\RFC6455\Messaging\CloseFrameChecker;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\FrameInterface;
use Ratchet\RFC6455\Messaging\MessageBuffer;
use Ratchet\RFC6455\Messaging\MessageInterface;
use RuntimeException;

/**
 * WebSocket transport connecting to Incus /1.0/events?type=lifecycle&all-projects=true with mTLS.
 */
class WebSocketIncusEventTransport implements IncusEventTransportInterface
{
    protected const int CLEAN_DISCONNECT_DELAY_SECONDS = 2;

    protected const int PING_INTERVAL_SECONDS = 10;

    protected const int READ_TIMEOUT_SECONDS = 30;

    public function __construct(
        protected readonly ?PanelCertificateService $certService = null,
        protected readonly ?TlsPeerCertificateFetcherInterface $tlsPeerFetcher = null,
    ) {}

    #[Override]
    public function listen(Host $host, callable $onEvent, ?callable $shouldStop = null): void
    {
        $retryCount = 0;
        $maxDelay = 60;

        while ($shouldStop === null || ! $shouldStop()) {
            try {
                $this->connectAndStream($host, $onEvent, $shouldStop);
                $retryCount = 0; // Reset counter on normal connection lifecycle

                if ($shouldStop !== null && $shouldStop()) {
                    break;
                }

                $delay = self::CLEAN_DISCONNECT_DELAY_SECONDS;
                Log::info(sprintf('Incus event stream closed cleanly for host [%s] (%s). Reconnecting in %ds...', $host->name, $host->endpoint_url, $delay));
                $this->sleepBeforeReconnect($delay, $shouldStop);
            } catch (\Throwable $e) {
                $retryCount++;
                $delay = min((int) (2 ** $retryCount), $maxDelay);

                Log::warning(sprintf('Incus event stream disconnected from host [%s] (%s): %s. Reconnecting in %ds...', $host->name, $host->endpoint_url, $e->getMessage(), $delay));

                if ($shouldStop !== null && $shouldStop()) {
                    break;
                }

                $this->sleepBeforeReconnect($delay, $shouldStop);
            }
        }
    }

    /**
     * Build a masked RFC 6455 PONG frame echoing the received PING payload.
     */
    public function buildMaskedPongFrame(string $payload): Frame
    {
        return (new Frame($payload, true, Frame::OP_PONG))->maskPayload();
    }

    /**
     * Build a masked RFC 6455 PING frame for client keepalive.
     */
    public function buildMaskedPingFrame(string $payload = ''): Frame
    {
        return (new Frame($payload, true, Frame::OP_PING))->maskPayload();
    }

    /**
     * Establish mTLS WebSocket connection and stream events.
     *
     * @param  callable(array<string, mixed>): void  $onEvent
     * @param  (callable(): bool)|null  $shouldStop
     */
    public function connectAndStream(Host $host, callable $onEvent, ?callable $shouldStop = null): void
    {
        $certService = $this->certService ?? app(PanelCertificateService::class);
        $clientCert = $certService->getActiveCertificate() ?? $certService->getRetiringCertificate();

        if ($clientCert === null || ! $clientCert->isUsable()) {
            throw new RuntimeException('No usable panel certificate available for mTLS WebSocket connection.');
        }

        // Parse host endpoint
        $endpoint = $host->endpoint_url;
        $parsed = parse_url($endpoint);
        $targetHost = $parsed['host'] ?? '127.0.0.1';
        $port = isset($parsed['port']) ? (int) $parsed['port'] : 8443;
        $isSsl = ($parsed['scheme'] ?? 'https') === 'https';

        // Write temp cert and key files with 0600 mode for stream context
        $certFile = tempnam(sys_get_temp_dir(), 'incus_ws_cert_');
        $keyFile = tempnam(sys_get_temp_dir(), 'incus_ws_key_');

        if ($certFile === false || $keyFile === false) {
            throw new RuntimeException('Failed to allocate temporary files for mTLS connection.');
        }

        try {
            file_put_contents($certFile, $clientCert->certificate);
            file_put_contents($keyFile, $clientCert->private_key);
            @chmod($certFile, 0600);
            @chmod($keyFile, 0600);

            $context = stream_context_create(['ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
                'capture_peer_cert' => true,
                'local_cert' => $certFile,
                'local_pk' => $keyFile,
            ]]);

            $remoteUri = $isSsl ? sprintf('ssl://%s:%d', $targetHost, $port) : sprintf('tcp://%s:%d', $targetHost, $port);
            $errno = 0;
            $errstr = '';

            $socket = @stream_socket_client($remoteUri, $errno, $errstr, 10.0, STREAM_CLIENT_CONNECT, $context);
            // TLS handshake is complete (or failed); remove temp cert/key files immediately.
            $this->removeTempFiles($certFile, $keyFile);

            if ($socket === false) {
                throw new RuntimeException(sprintf('Failed to connect to %s: %s', $remoteUri, $errstr ?: 'Connection refused'));
            }

            // Cryptographically verify peer certificate on the SAME connection
            if ($isSsl && $host->driver !== 'fake') {
                $peerCert = $this->capturePeerCertificate($socket);

                if (! ($peerCert instanceof OpenSSLCertificate)) {
                    @fclose($socket);
                    throw new RuntimeException(sprintf('Failed to capture peer certificate for host [%s].', $host->name));
                }

                $storedPin = $host->server_public_key_pin !== null ? trim($host->server_public_key_pin) : '';
                $storedFingerprint = $host->server_fingerprint !== null ? trim($host->server_fingerprint) : '';

                if ($storedPin === '' && $storedFingerprint === '') {
                    $host->status->transitionIfAllowed(NotTrusted::class);
                    @fclose($socket);

                    throw new MissingPinException(sprintf('Host [%s] requires a public key pin in operational mode.', $host->name));
                }

                $pem = '';
                openssl_x509_export($peerCert, $pem);
                /** @var string $pem */
                $pin = HypervisorGateway::computePinFromCertificate($pem);
                $fingerprint = strtolower((string) openssl_x509_fingerprint($pem, 'sha256'));

                $mismatch = false;
                if ($storedPin !== '') {
                    if ($pin !== $storedPin) {
                        $mismatch = true;
                    }
                } else {
                    if ($fingerprint !== strtolower($storedFingerprint)) {
                        $mismatch = true;
                    }
                }

                if ($mismatch) {
                    @fclose($socket);
                    $host->status->transitionIfAllowed(FingerprintMismatch::class);

                    throw new FingerprintMismatchException(
                        actualFingerprint: '',
                        expectedFingerprint: '',
                        message: 'Server certificate public key does not match pinned public key.'
                    );
                }
            }

            stream_set_timeout($socket, 5);

            // Send WebSocket upgrade request
            $wsKey = base64_encode(random_bytes(16));
            $hostHeader = $port === 80 || $port === 443 ? $targetHost : sprintf('%s:%d', $targetHost, $port);

            $headers = [
                'GET /1.0/events?type=lifecycle&all-projects=true HTTP/1.1',
                'Host: '.$hostHeader,
                'Upgrade: websocket',
                'Connection: Upgrade',
                'Sec-WebSocket-Key: '.$wsKey,
                'Sec-WebSocket-Version: 13',
            ];

            if ($host->token !== null && $host->token !== '') {
                $headers[] = 'Authorization: Bearer '.$host->token;
            }

            $request = implode("\r\n", $headers)."\r\n\r\n";
            @fwrite($socket, $request);

            // Read HTTP upgrade response
            $responseHeader = '';
            while (! feof($socket)) {
                $line = fgets($socket, 1024);
                if ($line === false || $line === "\r\n" || $line === "\n") {
                    break;
                }
                $responseHeader .= $line;
            }

            if (! str_contains($responseHeader, '101 Switching Protocols')) {
                @fclose($socket);
                throw new RuntimeException('Incus refused WebSocket upgrade: '.trim($responseHeader));
            }

            $this->streamFrames($socket, $host, $onEvent, $shouldStop);
        } finally {
            $this->removeTempFiles($certFile, $keyFile);
        }
    }

    /**
     * Process WebSocket frames, send periodic masked PINGs, and detect dead connections.
     *
     * @param  resource  $socket
     * @param  callable(array<string, mixed>): void  $onEvent
     * @param  (callable(): bool)|null  $shouldStop
     */
    protected function streamFrames($socket, Host $host, callable $onEvent, ?callable $shouldStop = null): void
    {
        $connectedAt = $this->now();
        $lastReceivedAt = $connectedAt;
        $lastPingSentAt = $connectedAt;
        $disconnectReason = 'stopped';
        Log::debug(sprintf('Incus event stream connected to host [%s] (%s).', $host->name, $host->endpoint_url));
        $buffer = $this->createMessageBuffer($socket, $host, $onEvent);

        try {
            while ($shouldStop === null || ! $shouldStop()) {
                $now = $this->now();
                if (($now - $lastReceivedAt) >= self::READ_TIMEOUT_SECONDS) {
                    $disconnectReason = 'read_timeout';
                    Log::warning(sprintf('Incus event stream dead for host [%s] (%s): no bytes received for %ds. Reconnecting...', $host->name, $host->endpoint_url, self::READ_TIMEOUT_SECONDS));
                    break;
                }

                if (($now - $lastPingSentAt) >= self::PING_INTERVAL_SECONDS) {
                    @fwrite($socket, $this->buildMaskedPingFrame()->getContents());
                    $lastPingSentAt = $now;
                }

                $chunk = $this->readSocketChunk($socket);
                if ($chunk === null) {
                    continue;
                }
                if ($chunk === false || $chunk === '') {
                    $disconnectReason = $chunk === false ? 'stream_select_error' : 'eof';
                    break;
                }

                $lastReceivedAt = $this->now();
                $buffer->onData($chunk);
            }
        } catch (\Throwable $e) {
            $disconnectReason = 'exception:'.$e::class;
            throw $e;
        } finally {
            Log::debug(sprintf('Incus event stream disconnected from host [%s] (%s) after %.3fs (reason: %s).', $host->name, $host->endpoint_url, $this->now() - $connectedAt, $disconnectReason));
            @fclose($socket);
        }
    }

    /**
     * Wait up to 1s for socket data: bytes, '' on EOF, null on timeout, or false on error.
     *
     * @param  resource  $socket
     */
    protected function readSocketChunk($socket): string|false|null
    {
        $read = [$socket];
        $write = null;
        $except = null;

        $numChanged = @stream_select($read, $write, $except, 1, 0);
        if ($numChanged === false) {
            return false;
        }
        if ($numChanged === 0) {
            return null;
        }

        $chunk = @fread($socket, 8192);

        return ($chunk === false || $chunk === '') ? (feof($socket) ? '' : null) : $chunk;
    }

    /**
     * @param  (callable(): bool)|null  $shouldStop
     */
    protected function sleepBeforeReconnect(int $seconds, ?callable $shouldStop = null): void
    {
        for ($elapsed = 0; $elapsed < $seconds; $elapsed++) {
            if ($shouldStop !== null && $shouldStop()) {
                return;
            }
            $this->sleepSeconds(1);
        }
    }

    protected function now(): float
    {
        return microtime(true);
    }

    protected function sleepSeconds(int $seconds): void
    {
        sleep($seconds);
    }

    /**
     * @param  resource  $socket
     * @param  callable(array<string, mixed>): void  $onEvent
     */
    private function createMessageBuffer($socket, Host $host, callable $onEvent): MessageBuffer
    {
        return new MessageBuffer(
            new CloseFrameChecker,
            function (MessageInterface $msg) use ($onEvent): void {
                /** @var array<string, mixed>|null $data */
                $data = json_decode($msg->getPayload(), true);
                if (is_array($data)) {
                    $onEvent($data);
                }
            },
            function (FrameInterface $frame) use ($socket, $host): void {
                if ($frame->getOpcode() === Frame::OP_PING) {
                    @fwrite($socket, $this->buildMaskedPongFrame($frame->getPayload())->getContents());
                }
                if ($frame->getOpcode() === Frame::OP_CLOSE) {
                    $this->logCloseFrame($host, $frame->getPayload());
                }
            },
            false // Server frames sent to client are not masked
        );
    }

    private function logCloseFrame(Host $host, string $closePayload): void
    {
        $closeCode = strlen($closePayload) >= 2 ? unpack('ncode', substr($closePayload, 0, 2)) : false;
        $codeValue = is_array($closeCode) && isset($closeCode['code']) && is_int($closeCode['code']) ? $closeCode['code'] : 0;
        $reasonText = strlen($closePayload) > 2 ? substr($closePayload, 2) : '';
        Log::debug(sprintf('Incus event stream received close frame from host [%s] (%s): code=%d reason=%s', $host->name, $host->endpoint_url, $codeValue, $reasonText));
    }

    private function removeTempFiles(string ...$paths): void
    {
        foreach ($paths as $path) {
            if (file_exists($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * Capture peer certificate from stream context options.
     *
     * @param  resource  $socket
     */
    protected function capturePeerCertificate($socket): ?OpenSSLCertificate
    {
        $params = stream_context_get_params($socket);
        $ssl = $params['options']['ssl'] ?? null;
        $peerCert = is_array($ssl) ? ($ssl['peer_certificate'] ?? null) : null;

        return $peerCert instanceof OpenSSLCertificate ? $peerCert : null;
    }
}
