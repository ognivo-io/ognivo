<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Logging\SensitiveContextTap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use ReflectionProperty;
use Throwable;

/**
 * Reusable test harness that captures live Monolog output with SensitiveContextTap active
 * and scans logs, audit records, failed jobs, idempotency records, queues, and Redis
 * for accidental secret leaks across raw and encoded representations.
 */
final class SecretLeakHarness
{
    private const int FILE_SCAN_CHUNK_BYTES = 4_194_304;

    private bool $started = false;

    private ?string $spyLogPath = null;

    private ?string $spyAuditLogPath = null;

    private mixed $previousLoggingDefault = null;

    private mixed $previousSingleChannel = null;

    private mixed $previousAuditFileChannel = null;

    public function __destruct()
    {
        $this->cleanup();
    }

    /**
     * Instantiate and immediately start log capture.
     */
    public static function capture(): self
    {
        return (new self)->start();
    }

    /**
     * Configure an isolated temporary log sink with SensitiveContextTap active.
     */
    public function start(): self
    {
        if ($this->started) {
            return $this;
        }

        $token = bin2hex(random_bytes(8));
        $this->spyLogPath = sys_get_temp_dir().'/ognivo_leak_spy_'.$token.'.log';
        $this->spyAuditLogPath = sys_get_temp_dir().'/ognivo_leak_audit_spy_'.$token.'.log';

        $this->previousLoggingDefault = config('logging.default');
        $this->previousSingleChannel = config('logging.channels.single');
        $this->previousAuditFileChannel = config('logging.channels.audit_file');

        config([
            'logging.default' => 'single',
            'logging.channels.single.driver' => 'single',
            'logging.channels.single.path' => $this->spyLogPath,
            'logging.channels.single.level' => 'debug',
            'logging.channels.single.tap' => [SensitiveContextTap::class],
            'logging.channels.audit_file.driver' => 'single',
            'logging.channels.audit_file.path' => $this->spyAuditLogPath,
            'logging.channels.audit_file.level' => 'info',
            'logging.channels.audit_file.tap' => [SensitiveContextTap::class],
        ]);

        $this->forgetChannels();
        $this->started = true;

        return $this;
    }

    /**
     * Alias for cleanup() for test tearDown symmetry.
     */
    public function tearDown(): void
    {
        $this->cleanup();
    }

    /**
     * Remove temporary spy log files and restore the previous logging configuration.
     */
    public function cleanup(): void
    {
        if ($this->started) {
            try {
                config([
                    'logging.default' => $this->previousLoggingDefault,
                    'logging.channels.single' => $this->previousSingleChannel,
                    'logging.channels.audit_file' => $this->previousAuditFileChannel,
                ]);
                $this->forgetChannels();
            } catch (Throwable) {
                // Ignore if application container has already been torn down during __destruct().
            }
            $this->started = false;
        }

        foreach ([$this->spyLogPath, $this->spyAuditLogPath] as $path) {
            if (is_string($path) && is_file($path)) {
                @unlink($path);
            }
        }

        $this->spyLogPath = null;
        $this->spyAuditLogPath = null;
    }

    /**
     * Assert that none of the given secrets (nor their common encodings) appear in any sink.
     *
     * @param  list<string>  $secrets
     */
    public function assertNoSecretLeaks(array $secrets): void
    {
        $needles = $this->buildNeedles($secrets);
        if ($needles === []) {
            return;
        }

        $hits = [];

        $this->scanSpyLogs($needles, $hits);
        $this->scanStorageLogs($needles, $hits);
        $this->scanAuditLogs($needles, $hits);
        $this->scanFailedJobs($needles, $hits);
        $this->scanIdempotencyKeys($needles, $hits);
        $this->scanQueuesAndRedis($needles, $hits);

        Assert::assertSame(
            [],
            $hits,
            'Secret leak detected in sinks: '.implode(', ', $hits)
        );
    }

    /**
     * Validate secrets and expand each into raw, JSON-escaped, URL-encoded, and Base64 needles.
     *
     * @param  list<string>  $secrets
     * @return array<string, string> Map of needle => opaque label (never contains the secret itself)
     */
    private function buildNeedles(array $secrets): array
    {
        $needles = [];

        foreach ($secrets as $index => $secret) {
            if ($secret === '' || strlen($secret) < 4) {
                throw new InvalidArgumentException('Forbidden secret strings must be non-empty and at least 4 bytes long.');
            }

            $candidates = [
                'raw' => $secret,
                'json' => trim((string) json_encode($secret), '"'),
                'json_unescaped' => trim((string) json_encode($secret, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), '"'),
                'urlencode' => urlencode($secret),
                'rawurlencode' => rawurlencode($secret),
                'base64' => base64_encode($secret),
            ];

            foreach ($candidates as $encoding => $needle) {
                if ($needle === '' || isset($needles[$needle])) {
                    continue;
                }

                $needles[$needle] = sprintf('secret#%d(%s)', $index, $encoding);
            }
        }

        return $needles;
    }

    /**
     * @param  array<string, string>  $needles
     * @param  list<string>  $hits
     */
    private function scanSpyLogs(array $needles, array &$hits): void
    {
        foreach ([$this->spyLogPath, $this->spyAuditLogPath] as $path) {
            if (! is_string($path) || ! is_file($path)) {
                continue;
            }

            $this->scanFile($path, 'spy_log:'.basename($path), $needles, $hits);
        }
    }

    /**
     * @param  array<string, string>  $needles
     * @param  list<string>  $hits
     */
    private function scanStorageLogs(array $needles, array &$hits): void
    {
        $logDir = storage_path('logs');
        if (! is_dir($logDir)) {
            return;
        }

        $files = glob(rtrim($logDir, '/').'/*.log');
        if (! is_array($files)) {
            return;
        }

        foreach ($files as $file) {
            if (! is_file($file) || ! is_readable($file)) {
                continue;
            }

            $this->scanFile($file, 'storage_log:'.basename($file), $needles, $hits);
        }
    }

    /**
     * @param  array<string, string>  $needles
     * @param  list<string>  $hits
     */
    private function scanAuditLogs(array $needles, array &$hits): void
    {
        $defaultConnection = (string) config('database.default', 'sqlite');

        if (Schema::hasTable('audit_logs')) {
            $rows = DB::table('audit_logs')->get();
            foreach ($rows as $row) {
                $rowId = property_exists($row, 'id') ? (string) $row->id : '?';
                $encoded = (string) json_encode(
                    $row,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
                );
                $this->scanString($encoded, "audit_logs#{$rowId}", $needles, $hits);
            }
        }

        if ($defaultConnection !== 'sqlite' && $defaultConnection !== 'audit' && config('database.connections.audit') !== null) {
            try {
                if (Schema::connection('audit')->hasTable('audit_logs')) {
                    $rows = DB::connection('audit')->table('audit_logs')->get();
                    foreach ($rows as $row) {
                        $rowId = property_exists($row, 'id') ? (string) $row->id : '?';
                        $encoded = (string) json_encode(
                            $row,
                            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
                        );
                        $this->scanString($encoded, "audit_conn.audit_logs#{$rowId}", $needles, $hits);
                    }
                }
            } catch (Throwable) {
                // Ignore if dedicated audit connection is unreachable or not configured for the test DB.
            }
        }
    }

    /**
     * @param  array<string, string>  $needles
     * @param  list<string>  $hits
     */
    private function scanFailedJobs(array $needles, array &$hits): void
    {
        if (! Schema::hasTable('failed_jobs')) {
            return;
        }

        $rows = DB::table('failed_jobs')->select(['id', 'payload', 'exception'])->get();
        foreach ($rows as $row) {
            $rowId = property_exists($row, 'id') ? (string) $row->id : '?';
            $payload = property_exists($row, 'payload') ? (string) $row->payload : '';
            $exception = property_exists($row, 'exception') ? (string) $row->exception : '';

            $this->scanString($payload, "failed_jobs#{$rowId}:payload", $needles, $hits);
            $this->scanString($exception, "failed_jobs#{$rowId}:exception", $needles, $hits);
        }
    }

    /**
     * @param  array<string, string>  $needles
     * @param  list<string>  $hits
     */
    private function scanIdempotencyKeys(array $needles, array &$hits): void
    {
        if (! Schema::hasTable('idempotency_keys')) {
            return;
        }

        $rows = DB::table('idempotency_keys')
            ->select(['id', 'key', 'request_hash', 'response_headers', 'response_body'])
            ->get();

        foreach ($rows as $row) {
            $rowId = property_exists($row, 'id') ? (string) $row->id : '?';

            foreach (['key', 'request_hash', 'response_headers', 'response_body'] as $column) {
                $value = property_exists($row, $column) ? $row->{$column} : null;
                if ($value === null) {
                    continue;
                }

                $text = is_string($value)
                    ? $value
                    : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                $this->scanString($text, "idempotency_keys#{$rowId}:{$column}", $needles, $hits);
            }
        }
    }

    /**
     * @param  array<string, string>  $needles
     * @param  list<string>  $hits
     */
    private function scanQueuesAndRedis(array $needles, array &$hits): void
    {
        if (Schema::hasTable('jobs')) {
            $rows = DB::table('jobs')->select(['id', 'payload'])->get();
            foreach ($rows as $row) {
                $rowId = property_exists($row, 'id') ? (string) $row->id : '?';
                $payload = property_exists($row, 'payload') ? (string) $row->payload : '';
                $this->scanString($payload, "jobs#{$rowId}:payload", $needles, $hits);
            }
        }

        $shouldCheckRedis = config('queue.default') === 'redis'
            || config('cache.default') === 'redis'
            || app()->bound('redis');

        if (! $shouldCheckRedis) {
            return;
        }

        try {
            $root = Redis::getFacadeRoot();
            if ($root instanceof FakeRedis) {
                $this->scanFakeRedis($root, $needles, $hits);

                return;
            }

            $connection = Redis::connection();

            if ($connection instanceof FakeRedis) {
                $this->scanFakeRedis($connection, $needles, $hits);

                return;
            }

            /** @var mixed $keys */
            $keys = $connection->keys('*');
            if (! is_array($keys)) {
                return;
            }

            foreach ($keys as $rawKey) {
                $key = (string) $rawKey;
                $this->scanString($key, "redis_key:{$key}", $needles, $hits);

                $lookupKey = $this->stripRedisPrefix($key);
                $value = $this->readRedisValue($connection, $lookupKey);
                if ($value !== null) {
                    $encoded = is_string($value)
                        ? $value
                        : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                    $this->scanString($encoded, "redis:{$key}", $needles, $hits);
                }
            }
        } catch (Throwable) {
            // Gracefully skip when Redis is configured but no Redis server is running (e.g., SQLite tests).
        }
    }

    /**
     * Inspect in-memory FakeRedis storage across strings and hashes.
     *
     * @param  array<string, string>  $needles
     * @param  list<string>  $hits
     */
    private function scanFakeRedis(FakeRedis $fakeRedis, array $needles, array &$hits): void
    {
        $prop = new ReflectionProperty(FakeRedis::class, 'storage');
        /** @var mixed $storage */
        $storage = $prop->getValue($fakeRedis);
        if (! is_array($storage)) {
            return;
        }

        foreach ($storage as $key => $value) {
            $keyStr = (string) $key;
            $this->scanString($keyStr, "fake_redis_key:{$keyStr}", $needles, $hits);

            $encoded = is_string($value)
                ? $value
                : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $this->scanString($encoded, "fake_redis:{$keyStr}", $needles, $hits);
        }
    }

    private function stripRedisPrefix(string $key): string
    {
        $prefix = (string) config('database.redis.options.prefix', '');
        if ($prefix !== '' && str_starts_with($key, $prefix)) {
            return substr($key, strlen($prefix));
        }

        return $key;
    }

    private function readRedisValue(mixed $connection, string $key): mixed
    {
        if (! is_object($connection) || ! method_exists($connection, 'type')) {
            return null;
        }

        try {
            /** @var mixed $rawType */
            $rawType = $connection->type($key);
            $type = $this->normalizeRedisType($rawType);

            return match ($type) {
                'string' => method_exists($connection, 'get') ? $connection->get($key) : null,
                'list' => method_exists($connection, 'lrange') ? $connection->lrange($key, 0, -1) : null,
                'hash' => method_exists($connection, 'hgetall') ? $connection->hgetall($key) : null,
                'set' => method_exists($connection, 'smembers') ? $connection->smembers($key) : null,
                'zset' => method_exists($connection, 'zrange') ? $connection->zrange($key, 0, -1) : null,
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }

    private function normalizeRedisType(mixed $rawType): string
    {
        if (is_int($rawType)) {
            return match ($rawType) {
                1 => 'string',
                2 => 'set',
                3 => 'list',
                4 => 'zset',
                5 => 'hash',
                default => 'none',
            };
        }

        if (is_string($rawType) || (is_object($rawType) && method_exists($rawType, '__toString'))) {
            return strtolower((string) $rawType);
        }

        return 'none';
    }

    /**
     * Scan a file cleanly using chunked reads with needle-length overlap for large log files.
     *
     * @param  array<string, string>  $needles
     * @param  list<string>  $hits
     */
    private function scanFile(string $path, string $sinkLabel, array $needles, array &$hits): void
    {
        $size = filesize($path);
        if ($size === false || $size === 0) {
            return;
        }

        if ($size <= self::FILE_SCAN_CHUNK_BYTES) {
            $contents = file_get_contents($path);
            if (is_string($contents) && $contents !== '') {
                $this->scanString($contents, $sinkLabel, $needles, $hits);
            }

            return;
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return;
        }

        $maxNeedleLen = 1;
        foreach ($needles as $needle => $_label) {
            $maxNeedleLen = max($maxNeedleLen, strlen($needle));
        }
        $overlapSize = max(0, $maxNeedleLen - 1);
        $tail = '';

        try {
            while (! feof($handle)) {
                $chunk = fread($handle, self::FILE_SCAN_CHUNK_BYTES);
                if (! is_string($chunk) || $chunk === '') {
                    break;
                }

                $window = $tail.$chunk;
                $this->scanString($window, $sinkLabel, $needles, $hits);

                $tail = $overlapSize > 0 && strlen($window) >= $overlapSize
                    ? substr($window, -$overlapSize)
                    : $window;
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  array<string, string>  $needles
     * @param  list<string>  $hits
     */
    private function scanString(string $haystack, string $sinkLabel, array $needles, array &$hits): void
    {
        if ($haystack === '') {
            return;
        }

        foreach ($needles as $needle => $secretLabel) {
            if (str_contains($haystack, $needle)) {
                $hit = "{$sinkLabel}[{$secretLabel}]";
                if (! in_array($hit, $hits, true)) {
                    $hits[] = $hit;
                }
            }
        }
    }

    private function forgetChannels(): void
    {
        foreach (['single', 'stack', 'audit', 'audit_file'] as $channel) {
            Log::forgetChannel($channel);
        }
    }
}
