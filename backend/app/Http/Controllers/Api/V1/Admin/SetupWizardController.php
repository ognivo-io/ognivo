<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\SetupWizardService;
use Illuminate\Http\JsonResponse;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

/**
 * Controller exposing the admin-only first-run GUI setup wizard status and lifecycle endpoints.
 */
#[Prefix('admin/setup')]
#[Middleware(['auth:sanctum', 'active', 'admin'])]
final class SetupWizardController extends Controller
{
    public function __construct(
        private readonly SetupWizardService $setupWizardService,
    ) {}

    /**
     * Return derived completion state for the first-run setup wizard.
     */
    #[Get('', name: 'admin.setup.status')]
    public function status(): JsonResponse
    {
        return response()->json($this->setupWizardService->getStatus());
    }

    /**
     * Mark the first-run setup wizard as completed.
     */
    #[Post('complete', name: 'admin.setup.complete')]
    public function complete(): JsonResponse
    {
        return response()->json($this->setupWizardService->complete());
    }

    /**
     * Dismiss the first-run setup wizard so normal admin navigation resumes.
     */
    #[Post('dismiss', name: 'admin.setup.dismiss')]
    public function dismiss(): JsonResponse
    {
        return response()->json($this->setupWizardService->dismiss());
    }
}
