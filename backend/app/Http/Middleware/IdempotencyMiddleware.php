<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\IdempotencyKey;
use App\Models\ServiceToken;
use App\Models\User;
use App\Support\Cast;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Cache and replay responses for mutating API requests carrying an Idempotency-Key header.
 */
final class IdempotencyMiddleware
{
    /**
     * Request JSON keys excluded from request fingerprinting (password is included in the HMAC fingerprint).
     *
     * @var list<string>
     */
    private const array REDACTED_REQUEST_FIELDS = [
        'password_confirmation',
        'generated_password',
        'code',
        'recovery_code',
        'two_factor_code',
        'current_password',
        'totp_secret',
        'secret',
    ];

    /**
     * Credential-bearing response headers stripped prior to persistence and replay.
     *
     * @var list<string>
     */
    private const array SENSITIVE_HEADERS = [
        'set-cookie',
        'authorization',
        'www-authenticate',
        'proxy-authenticate',
    ];

    /**
     * Handle an incoming request and enforce idempotency guarantees when an Idempotency-Key header is present.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string ...$options): Response
    {
        $idempotencyKey = $request->header('Idempotency-Key');

        if (! is_string($idempotencyKey) || $idempotencyKey === '') {
            return $next($request);
        }

        $user = $request->user();
        $serviceToken = $request->attributes->get('service_token');

        if ($user instanceof User && $user->exists) {
            $ownerColumn = 'user_id';
            $ownerId = Cast::int($user->id);
        } elseif ($serviceToken instanceof ServiceToken && $serviceToken->exists) {
            $ownerColumn = 'service_token_id';
            $ownerId = Cast::int($serviceToken->id);
        } else {
            return $next($request);
        }

        $redactedFields = $this->parseRedactedFields($options);
        $checksum = $this->computeRequestChecksum($request);

        $acquired = $this->acquireOrResolveRecord($ownerColumn, $ownerId, $idempotencyKey, $checksum);
        if ($acquired instanceof Response) {
            return $acquired;
        }

        $record = $acquired;

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            if ($record->response_status === null) {
                $record->delete();
            }

            throw $e;
        }

        if ($response->getStatusCode() >= 500) {
            $record->delete();

            return $response;
        }

        $content = $response->getContent();
        $rawBody = ($content !== false && $content !== '') ? $content : null;
        [$storedBody, $secretsRedacted] = $this->redactResponseBody($rawBody, $redactedFields);
        $sanitizedHeaders = $this->sanitizeHeaders($response->headers->all());

        $record->update([
            'response_status' => $response->getStatusCode(),
            'response_headers' => $sanitizedHeaders,
            'response_body' => $storedBody,
            'secrets_redacted' => $secretsRedacted,
            'locked_at' => null,
        ]);

        return $response;
    }

    /**
     * Extract response fields configured for redaction via `redact=field1,field2` middleware options.
     *
     * @param  array<array-key, string>  $options
     * @return list<string>
     */
    private function parseRedactedFields(array $options): array
    {
        $fields = [];
        $collectingRedact = false;

        foreach ($options as $option) {
            $trimmed = trim($option);
            if ($trimmed === '') {
                continue;
            }

            if (str_starts_with($trimmed, 'redact=')) {
                $collectingRedact = true;
                $field = trim(substr($trimmed, 7));
                if ($field !== '') {
                    $fields[] = $field;
                }

                continue;
            }

            if (str_contains($trimmed, '=')) {
                $collectingRedact = false;

                continue;
            }

            if ($collectingRedact) {
                $fields[] = $trimmed;
            }
        }

        return array_values(array_unique($fields));
    }

    /**
     * Compute an HMAC-SHA256 request fingerprint keyed by app.key, excluding sensitive password fields.
     */
    private function computeRequestChecksum(Request $request): string
    {
        $normalizedContent = $this->normalizeRequestPayload($request->getContent());

        return hash_hmac(
            'sha256',
            $request->getMethod().'|'.$request->path().'|'.$normalizedContent,
            Cast::string(config('app.key'))
        );
    }

    /**
     * Normalize JSON request payloads by stripping sensitive keys and canonicalizing associative key order.
     */
    private function normalizeRequestPayload(string $rawContent): string
    {
        if ($rawContent === '') {
            return '';
        }

        $decoded = json_decode($rawContent, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            return $rawContent;
        }

        $normalized = $this->stripSensitiveKeysAndSort($decoded);
        $encoded = json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return is_string($encoded) ? $encoded : $rawContent;
    }

    /**
     * Recursively remove sensitive request keys and canonicalize associative key order.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function stripSensitiveKeysAndSort(array $data): array
    {
        $isList = array_is_list($data);
        $normalized = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::REDACTED_REQUEST_FIELDS, true)) {
                continue;
            }

            if (is_array($value)) {
                $value = $this->stripSensitiveKeysAndSort($value);
            }

            if ($isList) {
                $normalized[] = $value;
            } else {
                $normalized[$key] = $value;
            }
        }

        if (! $isList) {
            ksort($normalized, SORT_STRING);
        }

        return $normalized;
    }

    /**
     * Atomically acquire an idempotency record for execution or resolve an existing conflict/mismatch/replay response.
     */
    private function acquireOrResolveRecord(
        string $ownerColumn,
        int $ownerId,
        string $idempotencyKey,
        string $checksum
    ): IdempotencyKey|Response {
        IdempotencyKey::query()
            ->where($ownerColumn, $ownerId)
            ->where(['key' => $idempotencyKey])
            ->where('expires_at', '<=', now())
            ->delete();

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $attributes = [
                    'user_id' => $ownerColumn === 'user_id' ? $ownerId : null,
                    'service_token_id' => $ownerColumn === 'service_token_id' ? $ownerId : null,
                    'key' => $idempotencyKey,
                    'request_hash' => $checksum,
                    'secrets_redacted' => false,
                    'locked_at' => now(),
                    'expires_at' => now()->addHours(24),
                ];

                return IdempotencyKey::query()->create($attributes);
            } catch (UniqueConstraintViolationException|QueryException $e) {
                if (! $this->isDuplicateKeyException($e)) {
                    throw $e;
                }

                $existing = IdempotencyKey::query()
                    ->where($ownerColumn, $ownerId)
                    ->where(['key' => $idempotencyKey])
                    ->first();

                if ($existing === null) {
                    continue;
                }

                if ($existing->isExpired()) {
                    $existing->delete();

                    continue;
                }

                if (! $existing->matchesChecksum($checksum)) {
                    return response()->json([
                        'message' => 'Idempotency key payload mismatch',
                    ], 422);
                }

                if ($existing->isLocked()) {
                    return response()->json([
                        'message' => 'A request with this idempotency key is currently being processed.',
                    ], 409);
                }

                if ($existing->isCompleted()) {
                    return $this->buildReplayResponse($existing);
                }

                // Atomic stale lock takeover when prior in-flight request never completed within 30s.
                $updated = IdempotencyKey::query()
                    ->where('id', $existing->id)
                    ->whereNull('response_status')
                    ->where(static function (Builder $query): void {
                        $query->whereNull('locked_at')
                            ->orWhere('locked_at', '<=', now()->subSeconds(30));
                    })
                    ->update([
                        'locked_at' => now(),
                        'expires_at' => now()->addHours(24),
                    ]);

                if ($updated === 0) {
                    return response()->json([
                        'message' => 'A request with this idempotency key is currently being processed.',
                    ], 409);
                }

                $existing->refresh();

                return $existing;
            }
        }

        return response()->json([
            'message' => 'A request with this idempotency key is currently being processed.',
        ], 409);
    }

    /**
     * Determine whether a database exception represents a unique constraint violation.
     */
    private function isDuplicateKeyException(UniqueConstraintViolationException|QueryException $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }

        $sqlState = $exception->errorInfo[0] ?? $exception->getCode();

        return $sqlState === '23000';
    }

    /**
     * Redact configured one-time secret fields from a JSON response body prior to storage.
     *
     * @param  list<string>  $redactedFields
     * @return array{0: ?string, 1: bool}
     */
    private function redactResponseBody(?string $storedBody, array $redactedFields): array
    {
        if ($storedBody === null || $redactedFields === []) {
            return [$storedBody, false];
        }

        $decoded = json_decode($storedBody, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded) || array_is_list($decoded)) {
            return [$storedBody, false];
        }

        $secretsRedacted = false;
        foreach ($redactedFields as $field) {
            if (Arr::has($decoded, $field) && Arr::get($decoded, $field) !== null) {
                Arr::set($decoded, $field, null);
                $secretsRedacted = true;
            }
        }

        if (! $secretsRedacted) {
            return [$storedBody, false];
        }

        $encoded = json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [is_string($encoded) ? $encoded : $storedBody, true];
    }

    /**
     * Strip credential-bearing headers (and optionally Content-Length) case-insensitively.
     *
     * @param  array<array-key, mixed>  $headers
     * @return array<string, mixed>
     */
    private function sanitizeHeaders(array $headers, bool $stripContentLength = false): array
    {
        $sanitized = [];

        foreach ($headers as $name => $value) {
            $headerName = (string) $name;
            $lowerName = strtolower($headerName);

            if (in_array($lowerName, self::SENSITIVE_HEADERS, true)) {
                continue;
            }

            if ($stripContentLength && $lowerName === 'content-length') {
                continue;
            }

            $sanitized[$headerName] = $value;
        }

        return $sanitized;
    }

    /**
     * Build the cached replay HTTP response, adding password_already_revealed when secrets were redacted.
     */
    private function buildReplayResponse(IdempotencyKey $record): Response
    {
        $replayBody = $record->response_body ?? '';
        $bodyModified = false;

        if ($record->secrets_redacted && $replayBody !== '') {
            $decoded = json_decode($replayBody, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded) && ! array_is_list($decoded)) {
                $decoded['password_already_revealed'] = true;
                $encoded = json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if (is_string($encoded)) {
                    $replayBody = $encoded;
                    $bodyModified = true;
                }
            }
        }

        $rawHeaders = is_array($record->response_headers) ? $record->response_headers : [];
        $headers = $this->sanitizeHeaders($rawHeaders, $bodyModified);
        $headers['X-Idempotent-Replay'] = 'true';

        return response(
            $replayBody,
            Cast::int($record->response_status, 200),
            $headers
        );
    }
}
