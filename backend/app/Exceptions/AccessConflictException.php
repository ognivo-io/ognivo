<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Exception thrown when tenant cloud-init configuration conflicts with managed guest access settings.
 */
final class AccessConflictException extends DomainException
{
    /**
     * @param string $message
     * @param 'password'|'cloud_init' $field
     */
    public function __construct(
        string $message,
        public readonly string $field = 'password',
    ) {
        parent::__construct($message, 422);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'ACCESS_CONFLICT',
            'errors' => [
                $this->field => [$this->getMessage()],
            ],
        ], 422);
    }
}
