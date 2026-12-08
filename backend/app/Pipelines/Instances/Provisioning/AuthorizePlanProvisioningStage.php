<?php

declare(strict_types=1);

namespace App\Pipelines\Instances\Provisioning;

use App\Contracts\Data\VpsAuthorizationInitiator;
use App\Contracts\Data\VpsProvisioningAuthorizationRequest;
use App\Contracts\Data\VpsProvisioningAuthorizationResult;
use App\Contracts\VpsProvisioningAuthorizerInterface;
use App\Enums\Vps\VpsAuthorizationStatus;
use App\Models\VpsPlanVersion;
use App\Support\Cast;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Calls the external VPS provisioning authorizer outside any lock or DB transaction
 * when provisioning from a VPS plan version.
 */
final readonly class AuthorizePlanProvisioningStage
{
    public function __construct(
        private VpsProvisioningAuthorizerInterface $authorizer,
    ) {}

    /**
     * @param  Closure(ProvisioningContext): mixed  $next
     */
    public function handle(ProvisioningContext $context, Closure $next): mixed
    {
        $version = $context->vpsPlanVersion;
        if ($version === null) {
            return $next($context);
        }

        $authRequest = $this->buildAuthorizationRequest($context, $version);
        $authResult = $this->authorizeProvisioning($authRequest);

        if ($authResult->status !== VpsAuthorizationStatus::Allowed) {
            throw $this->buildDeniedException($authResult);
        }

        return $next($context);
    }

    private function buildAuthorizationRequest(
        ProvisioningContext $context,
        VpsPlanVersion $version,
    ): VpsProvisioningAuthorizationRequest {
        return new VpsProvisioningAuthorizationRequest(
            requestId: strtolower((string) Str::ulid()),
            userId: $context->user->id,
            toVersionId: (int) $version->id,
            initiator: new VpsAuthorizationInitiator(
                id: $context->user->id,
                isAdmin: $context->user->hasRole('admin'),
            ),
            virtualMachineId: null,
            fromVersionId: null,
            oldResources: [],
            newResources: [
                'cpu_cores' => $context->cpuCores,
                'ram_mb' => $context->ramMb,
                'disk_gb' => $context->diskGb,
                'net_download_mbps' => $context->netDownloadMbps,
                'net_upload_mbps' => $context->netUploadMbps,
            ],
        );
    }

    private function buildDeniedException(VpsProvisioningAuthorizationResult $authResult): ValidationException
    {
        $fallback = $authResult->status === VpsAuthorizationStatus::Pending
            ? 'Pending authorization is not supported for synchronous VPS provisioning.'
            : 'Provisioning request was denied by the authorization provider.';

        $message = ($authResult->safeMessage !== null && trim($authResult->safeMessage) !== '')
            ? trim($authResult->safeMessage)
            : $fallback;

        $exception = ValidationException::withMessages(['vps_plan_id' => [$message]]);
        $exception->response = response()->json([
            'message' => $message,
            'code' => 'EXTENSION_AUTHORIZATION_DENIED',
            'errors' => $exception->errors(),
        ], 422);

        return $exception;
    }

    private function authorizeProvisioning(VpsProvisioningAuthorizationRequest $authRequest): VpsProvisioningAuthorizationResult
    {
        $timeoutSeconds = max(1, Cast::int(config('vps.authorizer_timeout_seconds', 3), 3));
        $startedAtNs = hrtime(true);
        $hasPcntl = function_exists('pcntl_alarm')
            && function_exists('pcntl_signal')
            && function_exists('pcntl_async_signals')
            && function_exists('pcntl_signal_get_handler');

        $previousAsync = false;
        $previousHandler = SIG_DFL;

        if ($hasPcntl) {
            $previousAsync = pcntl_async_signals(true);
            $previousHandler = pcntl_signal_get_handler(SIGALRM);
            pcntl_signal(SIGALRM, static function (): never {
                throw new RuntimeException('Provisioning authorizer timed out.');
            });
            pcntl_alarm($timeoutSeconds);
        }

        try {
            $result = $this->authorizer->authorize($authRequest);
            $elapsedSeconds = (hrtime(true) - $startedAtNs) / 1_000_000_000;
            if ($elapsedSeconds > (float) $timeoutSeconds) {
                throw new RuntimeException('Provisioning authorizer exceeded configured timeout.');
            }

            return $result;
        } catch (Throwable $e) {
            throw new class('External authorization service is currently unavailable. (EXTENSION_AUTHORIZATION_UNAVAILABLE)', $e) extends HttpException
            {
                public function __construct(string $message, ?Throwable $previous = null)
                {
                    parent::__construct(503, $message, $previous);
                }

                public function render(): JsonResponse
                {
                    return response()->json([
                        'message' => $this->getMessage(),
                        'code' => 'EXTENSION_AUTHORIZATION_UNAVAILABLE',
                    ], 503);
                }
            };
        } finally {
            if ($hasPcntl) {
                $this->restoreSignalHandler($previousHandler, $previousAsync);
            }
        }
    }

    private function restoreSignalHandler(mixed $previousHandler, bool $previousAsync): void
    {
        pcntl_alarm(0);

        if ($previousHandler === SIG_IGN) {
            pcntl_signal(SIGALRM, SIG_IGN);
            pcntl_async_signals($previousAsync);

            return;
        }

        if (is_callable($previousHandler)) {
            /** @var callable(): void $callableHandler */
            $callableHandler = $previousHandler;
            pcntl_signal(SIGALRM, $callableHandler);
            pcntl_async_signals($previousAsync);

            return;
        }

        pcntl_signal(SIGALRM, SIG_DFL);
        pcntl_async_signals($previousAsync);
    }
}
