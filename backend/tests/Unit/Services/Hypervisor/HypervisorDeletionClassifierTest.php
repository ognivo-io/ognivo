<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Hypervisor;

use App\Exceptions\DriverUnavailableException;
use App\Exceptions\FingerprintMismatchException;
use App\Exceptions\NoHypervisorAvailableException;
use App\Services\Hypervisor\HypervisorDeletionClassifier;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class HypervisorDeletionClassifierTest extends TestCase
{
    private HypervisorDeletionClassifier $classifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classifier = new HypervisorDeletionClassifier;
    }

    public function test_accepts_incus_json_404_error_responses(): void
    {
        $byType = $this->makeResponse(404, json_encode(['type' => 'error'], JSON_THROW_ON_ERROR));
        $byCode = $this->makeResponse(404, json_encode(['error_code' => 404], JSON_THROW_ON_ERROR));
        $byMessage = $this->makeResponse(404, json_encode(['error' => 'Instance not found'], JSON_THROW_ON_ERROR));

        $this->assertTrue($this->classifier->isNotFoundResponse($byType));
        $this->assertTrue($this->classifier->isNotFoundResponse($byCode));
        $this->assertTrue($this->classifier->isNotFoundResponse($byMessage));
        $this->assertTrue($this->classifier->isConfirmedNotFound(new RequestException($byMessage)));
    }

    public function test_rejects_html_and_plain_text_404_responses(): void
    {
        $html = $this->makeResponse(404, '<html><body>404 Not Found</body></html>', 'text/html');
        $plain = $this->makeResponse(404, 'Not found', 'text/plain');
        $empty = $this->makeResponse(404, '');
        $nonErrorJson = $this->makeResponse(404, json_encode(['status' => 'missing'], JSON_THROW_ON_ERROR));

        $this->assertFalse($this->classifier->isNotFoundResponse($html));
        $this->assertFalse($this->classifier->isNotFoundResponse($plain));
        $this->assertFalse($this->classifier->isNotFoundResponse($empty));
        $this->assertFalse($this->classifier->isNotFoundResponse($nonErrorJson));
        $this->assertFalse($this->classifier->isConfirmedNotFound(new RequestException($html)));
    }

    public function test_rejects_http_5xx_and_other_4xx_responses(): void
    {
        $serverError = $this->makeResponse(500, json_encode(['type' => 'error', 'error_code' => 500, 'error' => 'Internal error'], JSON_THROW_ON_ERROR));
        $badRequest = $this->makeResponse(400, json_encode(['type' => 'error', 'error' => 'Instance is running'], JSON_THROW_ON_ERROR));
        $conflict = $this->makeResponse(409, json_encode(['type' => 'error', 'error' => 'not found'], JSON_THROW_ON_ERROR));

        $this->assertFalse($this->classifier->isNotFoundResponse($serverError));
        $this->assertFalse($this->classifier->isNotFoundResponse($badRequest));
        $this->assertFalse($this->classifier->isNotFoundResponse($conflict));
        $this->assertFalse($this->classifier->isConfirmedNotFound(new RequestException($serverError)));
    }

    public function test_rejects_transport_and_unavailability_exceptions_even_with_404_code_or_message(): void
    {
        $this->assertFalse($this->classifier->isConfirmedNotFound(new ConnectionException('cURL error 28: 404 not found', 404)));
        $this->assertFalse($this->classifier->isConfirmedNotFound(new DriverUnavailableException('Host unreachable: 404 not found', 404)));
        $this->assertFalse($this->classifier->isConfirmedNotFound(new NoHypervisorAvailableException('No host available: not found', 404)));
        $this->assertFalse($this->classifier->isConfirmedNotFound(new FingerprintMismatchException('aa:bb', 'cc:dd', 'Fingerprint mismatch: 404', 404)));
    }

    public function test_rejects_substring_only_404_or_not_found_messages(): void
    {
        $this->assertFalse($this->classifier->isConfirmedNotFound(new RuntimeException('Upstream returned 404 while proxying')));
        $this->assertFalse($this->classifier->isConfirmedNotFound(new RuntimeException('Certificate not found in store')));
    }

    public function test_accepts_explicit_404_status_code_methods_and_codes(): void
    {
        $withStatusCode = new class('missing') extends RuntimeException
        {
            public function getStatusCode(): int
            {
                return 404;
            }
        };

        $withCode404 = new RuntimeException('missing', 404);

        $this->assertTrue($this->classifier->isConfirmedNotFound($withStatusCode));
        $this->assertTrue($this->classifier->isConfirmedNotFound($withCode404));
        $this->assertSame(404, $this->classifier->extractHttpStatus($withStatusCode));
    }

    public function test_handles_psr_response_exceptions_and_extracts_http_status(): void
    {
        $incus404 = new class('not found') extends RuntimeException
        {
            public function getResponse(): PsrResponse
            {
                return new PsrResponse(404, ['Content-Type' => 'application/json'], '{"type":"error","error":"Instance not found"}');
            }
        };

        $html404 = new class('not found') extends RuntimeException
        {
            public function getResponse(): PsrResponse
            {
                return new PsrResponse(404, ['Content-Type' => 'text/html'], '<h1>404</h1>');
            }
        };

        $this->assertTrue($this->classifier->isConfirmedNotFound($incus404));
        $this->assertFalse($this->classifier->isConfirmedNotFound($html404));
        $this->assertSame(404, $this->classifier->extractHttpStatus($incus404));
        $this->assertSame(500, $this->classifier->extractHttpStatus(new RequestException($this->makeResponse(500, '{}'))));
        $this->assertNull($this->classifier->extractHttpStatus(new RuntimeException('boom')));
    }

    private function makeResponse(int $status, string $body, string $contentType = 'application/json'): Response
    {
        return new Response(new PsrResponse($status, ['Content-Type' => $contentType], $body));
    }
}
