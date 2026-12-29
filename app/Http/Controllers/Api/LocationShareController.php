<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\LocationShareResource;
use App\Models\User;
use App\Services\LocationShares\LocationShareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class LocationShareController extends Controller
{
    public function __construct(
        private readonly LocationShareService $shares,
    ) {}

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $created = $this->shares->create($user);

        return response()->json([
            'id' => $created['share']->id,
            'token' => $created['token'],
            'expiresAt' => $created['share']->expires_at?->toIso8601String(),
        ], 201);
    }

    public function show(string $share): JsonResponse
    {
        $found = $this->shares->findForController($share);

        return (new LocationShareResource($found, $this->shares))->response();
    }

    public function destroy(string $share): Response
    {
        $found = $this->shares->findForController($share);
        $this->shares->revoke($found);

        return response()->noContent();
    }
}
