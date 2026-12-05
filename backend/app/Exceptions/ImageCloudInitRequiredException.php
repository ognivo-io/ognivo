<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Exception thrown when cloud-init configuration is required for provisioning but the image profile does not support it.
 */
final class ImageCloudInitRequiredException extends DomainException
{
    public function __construct(string $message = 'Selected OS image does not support cloud-init for the requested instance type.')
    {
        parent::__construct($message, 422);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'IMAGE_CLOUD_INIT_REQUIRED',
            'errors' => [
                'os_image' => [$this->getMessage()],
            ],
        ], 422);
    }
}
