<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Support\Cast;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Exception thrown when attempting to enumerate or list free addresses in an IPv6 pool.
 */
final class FreeListingNotSupportedForIpv6Exception extends Exception
{
    public function __construct(string $message = '')
    {
        $msg = $message !== ''
            ? $message
            : Cast::string(
                __('messages.ip.free_listing_not_supported_for_ipv6'),
                'Listing free addresses is not supported for IPv6 pools. Search for a specific IPv6 address instead.'
            );

        parent::__construct($msg, 422);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'FREE_LISTING_NOT_SUPPORTED_FOR_IPV6',
            'errors' => [
                'state' => [$this->getMessage()],
            ],
        ], 422);
    }
}
