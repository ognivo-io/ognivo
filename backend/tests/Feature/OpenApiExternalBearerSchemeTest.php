<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

final class OpenApiExternalBearerSchemeTest extends TestCase
{
    public function test_external_openapi_spec_exposes_bearer_scheme_and_excludes_internal_spa_routes(): void
    {
        $tempPath = sys_get_temp_dir().'/openapi_external_bearer_'.uniqid('', true).'.json';

        try {
            Artisan::call('scramble:clear');
            $exitCode = Artisan::call('scramble:export', [
                '--api' => 'external',
                '--path' => $tempPath,
            ]);

            $this->assertSame(0, $exitCode);
            $this->assertFileExists($tempPath);

            $raw = file_get_contents($tempPath);
            $this->assertIsString($raw);

            /** @var array<string, mixed> $spec */
            $spec = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            /** @var array<string, array<string, mixed>> $schemes */
            $schemes = $spec['components']['securitySchemes'] ?? [];

            $this->assertArrayHasKey('service_token', $schemes);
            $this->assertSame('http', $schemes['service_token']['type'] ?? null);
            $this->assertSame('bearer', $schemes['service_token']['scheme'] ?? null);

            /** @var array<string, array<string, mixed>> $paths */
            $paths = $spec['paths'] ?? [];

            $this->assertArrayHasKey('/plans', $paths);
            $this->assertArrayHasKey('/users', $paths);
            $this->assertArrayHasKey('/vms', $paths);

            $this->assertArrayNotHasKey('/v1/login', $paths);
            $this->assertArrayNotHasKey('/v1/service-tokens', $paths);
            $this->assertArrayNotHasKey('/v1/webhooks', $paths);

            $plansOp = $paths['/plans']['get'] ?? [];
            $this->assertStringContainsString('plans:read', (string) ($plansOp['description'] ?? ''));
            $this->assertArrayHasKey('401', $plansOp['responses'] ?? []);
            $this->assertArrayHasKey('403', $plansOp['responses'] ?? []);
            $this->assertArrayHasKey('429', $plansOp['responses'] ?? []);
        } finally {
            if (file_exists($tempPath)) {
                @unlink($tempPath);
            }
        }
    }
}
