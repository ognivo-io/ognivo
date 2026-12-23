<?php

declare(strict_types=1);

namespace App\Services\Hypervisor;

use App\Exceptions\DriverUnavailableException;
use App\Exceptions\NoHypervisorAvailableException;
use App\Support\Cast;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Classifies hypervisor delete responses and exceptions to strictly distinguish
 * confirmed Incus/LXD 404 absence from transport, proxy, or server failures.
 */
final readonly class HypervisorDeletionClassifier
{
    /**
     * Determine whether an HTTP client response is a verified Incus/LXD JSON 404 error.
     *
     * Rejects plain-text and HTML 404 pages (e.g., from a misconfigured reverse proxy).
     */
    public function isNotFoundResponse(Response $response): bool
    {
        if ($response->status() !== 404) {
            return false;
        }

        $decoded = $response->json();

        return is_array($decoded) && $this->isIncusErrorPayload($decoded);
    }

    /**
     * Determine whether a thrown exception represents a confirmed Incus/LXD 404 absence.
     *
     * Never performs substring matching against exception messages.
     */
    public function isConfirmedNotFound(Throwable $e): bool
    {
        if ($this->isTransportOrUnavailabilityException($e)) {
            return false;
        }

        if ($e instanceof RequestException) {
            return $this->isNotFoundResponse($e->response);
        }

        if (method_exists($e, 'getResponse')) {
            $response = $e->getResponse();
            if ($response instanceof Response) {
                return $this->isNotFoundResponse($response);
            }
            if ($response instanceof ResponseInterface) {
                return $this->isNotFoundPsrResponse($response);
            }
        }

        if (method_exists($e, 'getStatusCode')) {
            return $e->getStatusCode() === 404;
        }

        return $e->getCode() === 404;
    }

    /**
     * Extract an HTTP status code from a hypervisor exception when available.
     */
    public function extractHttpStatus(Throwable $e): ?int
    {
        if ($e instanceof RequestException) {
            return $e->response->status();
        }

        if (method_exists($e, 'getStatusCode')) {
            $status = $e->getStatusCode();

            return is_int($status) ? $status : null;
        }

        if (method_exists($e, 'getResponse')) {
            $response = $e->getResponse();
            if ($response instanceof Response) {
                return $response->status();
            }
            if ($response instanceof ResponseInterface) {
                return $response->getStatusCode();
            }
        }

        return null;
    }

    private function isTransportOrUnavailabilityException(Throwable $e): bool
    {
        // ConnectionException also covers App\Exceptions\FingerprintMismatchException.
        return $e instanceof ConnectionException
            || $e instanceof DriverUnavailableException
            || $e instanceof NoHypervisorAvailableException;
    }

    private function isNotFoundPsrResponse(ResponseInterface $response): bool
    {
        if ($response->getStatusCode() !== 404) {
            return false;
        }

        $body = $response->getBody();
        if (! $body->isReadable()) {
            return true;
        }

        $contents = (string) $body;
        if ($contents === '') {
            return false;
        }

        $decoded = json_decode($contents, true);

        return is_array($decoded) && $this->isIncusErrorPayload($decoded);
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function isIncusErrorPayload(array $payload): bool
    {
        if (($payload['type'] ?? null) === 'error') {
            return true;
        }

        if (Cast::int($payload['error_code'] ?? 0) === 404) {
            return true;
        }

        return isset($payload['error']) && is_string($payload['error']) && $payload['error'] !== '';
    }
}
