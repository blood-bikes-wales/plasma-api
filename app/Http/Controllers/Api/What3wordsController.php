<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\What3words\What3wordsClient;
use App\Services\What3words\What3wordsException;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class What3wordsController extends Controller
{
    private const string WORDS_PATTERN = '/^[\p{L}\p{M}]+\.[\p{L}\p{M}]+\.[\p{L}\p{M}]+$/u';

    public function __construct(
        private readonly What3wordsClient $client,
        private readonly RateLimiter $limiter,
    ) {}

    public function status(): JsonResponse
    {
        return response()->json([
            'enabled' => $this->client->isConfigured(),
        ]);
    }

    public function convertToThreeWordAddress(Request $request): JsonResponse
    {
        $this->limit($request);

        $validated = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        return response()->json($this->client->convertToThreeWordAddress(
            (float) $validated['lat'],
            (float) $validated['lng'],
        ));
    }

    public function convertToCoordinates(Request $request): JsonResponse
    {
        $this->limit($request);
        $this->normaliseWords($request, 'words');

        $validated = $request->validate([
            'words' => ['required', 'string', 'max:100', 'regex:'.self::WORDS_PATTERN],
        ]);

        return response()->json($this->client->convertToCoordinates($validated['words']));
    }

    public function autosuggest(Request $request): JsonResponse
    {
        $this->limit($request);
        $this->normaliseWords($request, 'input');

        $validated = $request->validate([
            'input' => ['required', 'string', 'max:100', 'regex:'.self::WORDS_PATTERN],
            'focus' => ['nullable', 'regex:/^-?\d+(\.\d+)?,-?\d+(\.\d+)?$/'],
        ]);

        $focus = $validated['focus'] ?? null;

        return response()->json([
            'suggestions' => $this->client->autosuggest(
                $validated['input'],
                is_string($focus) && $focus !== '' ? $focus : null,
            ),
        ]);
    }

    public function gridSection(Request $request): JsonResponse
    {
        $this->limit($request);

        $validated = $request->validate([
            'south' => ['required', 'numeric', 'between:-90,90'],
            'west' => ['required', 'numeric', 'between:-180,180'],
            'north' => ['required', 'numeric', 'between:-90,90', 'gt:south'],
            'east' => ['required', 'numeric', 'between:-180,180', 'gt:west'],
        ]);

        return response()->json([
            'lines' => $this->client->gridSection(
                (float) $validated['south'],
                (float) $validated['west'],
                (float) $validated['north'],
                (float) $validated['east'],
            ),
        ]);
    }

    private function limit(Request $request): void
    {
        /** @var User $user */
        $user = $request->user();
        $key = 'what3words:'.$user->id;
        $maxAttempts = (int) config('services.what3words.requests_per_minute');

        if ($this->limiter->tooManyAttempts($key, $maxAttempts)) {
            throw What3wordsException::rateLimited();
        }

        $this->limiter->hit($key, 60);
    }

    private function normaliseWords(Request $request, string $field): void
    {
        $value = $request->query($field);
        if (! is_string($value)) {
            return;
        }

        $request->merge([
            $field => mb_strtolower(ltrim($value, '/')),
        ]);
    }
}
