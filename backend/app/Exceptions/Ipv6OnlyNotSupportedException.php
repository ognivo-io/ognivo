<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Support\Cast;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Exception thrown when IPv6-only provisioning is requested (only IPv4 or dual-stack is supported).
 */
final class Ipv6OnlyNotSupportedException extends Exception
{
    public function __construct(string $message = '')
    {
        $msg = $message !== ''
            ? $message
            : Cast::string(
                __('messages.ip.ipv6_only_not_supported'),
                'IPv6-only virtual machines are not supported. Request [4] or [4, 6] instead.'
            );

        parent::__construct($msg, 422);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'IPV6_ONLY_NOT_SUPPORTED',
            'errors' => [
                'ip_families' => [$this->getMessage()],
            ],
        ], 422);
    }
}
