<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Support\Cast;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Exception thrown when dual-stack provisioning cannot find a compatible IPv4 and IPv6 pool pair.
 */
final class Ipv6PoolUnavailableException extends Exception
{
    public function __construct(string $message = '')
    {
        $msg = $message !== ''
            ? $message
            : Cast::string(
                __('messages.ip.ipv6_pool_unavailable'),
                'No compatible IPv4 and IPv6 pool pair with available addresses is available on the selected compute node.'
            );

        parent::__construct($msg, 422);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'IPV6_POOL_UNAVAILABLE',
            'errors' => [
                'ip_families' => [$this->getMessage()],
            ],
        ], 422);
    }
}
