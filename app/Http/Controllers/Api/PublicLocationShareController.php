<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreLocationSharePinRequest;
use App\Services\LocationShares\LocationShareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PublicLocationShareController extends Controller
{
    private const string TOKEN_HEADER = 'X-Location-Share-Token';

    public function __construct(
        private readonly LocationShareService $shares,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $share = $this->shares->resolveUsable($this->tokenFrom($request));

        return response()->json([
            'expiresAt' => $share->expires_at?->toIso8601String(),
        ]);
    }

    public function pin(Request $request): Response
    {
        $share = $this->shares->resolveUsable($this->tokenFrom($request));

        $formRequest = StoreLocationSharePinRequest::createFrom($request);
        $formRequest->setContainer(app());
        $formRequest->setRedirector(app('redirect'));
        $formRequest->setRouteResolver(fn () => $request->route());
        $formRequest->validateResolved();

        $validated = $formRequest->validated();

        $this->shares->recordPin(
            $share,
            (float) $validated['latitude'],
            (float) $validated['longitude'],
        );

        return response()->noContent();
    }

    private function tokenFrom(Request $request): ?string
    {
        $token = $request->header(self::TOKEN_HEADER);

        return is_string($token) ? $token : null;
    }
}
