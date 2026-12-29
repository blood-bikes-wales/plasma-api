<?php

namespace App\Services\LocationShares;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class LocationShareUnavailableException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This link is no longer available.');
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'location_share_unavailable',
        ], 404);
    }

    public function report(): void
    {
        // Expected for an unknown, expired, used, or revoked link. Do not log the token.
    }
}
