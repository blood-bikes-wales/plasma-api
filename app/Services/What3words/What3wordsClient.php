<?php

namespace App\Services\What3words;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Psr\Log\LoggerInterface;

final class What3wordsClient
{
    public function __construct(
        private readonly HttpFactory $http,
        private readonly CacheRepository $cache,
        private readonly LoggerInterface $logger,
        private readonly ?string $apiKey,
        private readonly string $baseUrl,
        private readonly int $timeoutSeconds,
    ) {}

    public function isConfigured(): bool
    {
        return is_string($this->apiKey) && trim($this->apiKey) !== '';
    }

    /**
     * @return array{
     *     words: string,
     *     square: array{southwest: array{lat: float, lng: float}, northeast: array{lat: float, lng: float}},
     *     coordinates: array{lat: float, lng: float},
     *     nearestPlace: ?string,
     *     country: ?string,
     *     language: ?string
     * }
     */
    public function convertToThreeWordAddress(float $lat, float $lng): array
    {
        $coords = sprintf('%.6F,%.6F', $lat, $lng);
        $cacheKey = 'what3words:3wa:'.$coords;
        $cached = $this->cache->get($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        $square = $this->squareFromResponse($this->get('/convert-to-3wa', [
            'coordinates' => $coords,
        ]));

        $this->cache->put($cacheKey, $square, 3600);

        $centre = sprintf(
            '%.6F,%.6F',
            $square['coordinates']['lat'],
            $square['coordinates']['lng'],
        );
        $this->cache->put('what3words:3wa:'.$centre, $square, 3600);

        return $square;
    }

    /**
     * @return array{
     *     words: string,
     *     square: array{southwest: array{lat: float, lng: float}, northeast: array{lat: float, lng: float}},
     *     coordinates: array{lat: float, lng: float},
     *     nearestPlace: ?string,
     *     country: ?string,
     *     language: ?string
     * }
     */
    public function convertToCoordinates(string $words): array
    {
        return $this->squareFromResponse($this->get('/convert-to-coordinates', [
            'words' => $words,
        ]));
    }

    /**
     * @return list<array{words: string, nearestPlace: ?string, country: ?string, rank: int, distanceToFocusKm: ?float}>
     */
    public function autosuggest(string $input, ?string $focus): array
    {
        $query = [
            'input' => $input,
            'clip-to-country' => 'GB',
        ];

        if ($focus !== null && $focus !== '') {
            $query['focus'] = $focus;
        }

        $body = $this->get('/autosuggest', $query);
        $suggestions = $body['suggestions'] ?? null;

        if (! is_array($suggestions)) {
            throw What3wordsException::unavailable();
        }

        $mapped = [];
        foreach ($suggestions as $suggestion) {
            if (! is_array($suggestion) || ! is_string($suggestion['words'] ?? null)) {
                throw What3wordsException::unavailable();
            }

            $distance = $suggestion['distanceToFocusKm'] ?? null;

            $mapped[] = [
                'words' => $suggestion['words'],
                'nearestPlace' => is_string($suggestion['nearestPlace'] ?? null) ? $suggestion['nearestPlace'] : null,
                'country' => is_string($suggestion['country'] ?? null) ? $suggestion['country'] : null,
                'rank' => (int) ($suggestion['rank'] ?? 0),
                'distanceToFocusKm' => is_numeric($distance) ? (float) $distance : null,
            ];
        }

        return $mapped;
    }

    /**
     * @return list<array{start: array{lat: float, lng: float}, end: array{lat: float, lng: float}}>
     */
    public function gridSection(float $south, float $west, float $north, float $east): array
    {
        $boundingBox = sprintf('%.6F,%.6F,%.6F,%.6F', $south, $west, $north, $east);
        $cacheKey = 'what3words:grid:'.$boundingBox;
        $cached = $this->cache->get($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        $body = $this->get('/grid-section', [
            'bounding-box' => $boundingBox,
        ]);

        $lines = $body['lines'] ?? null;
        if (! is_array($lines)) {
            throw What3wordsException::unavailable();
        }

        $mapped = [];
        foreach ($lines as $line) {
            if (! is_array($line)) {
                throw What3wordsException::unavailable();
            }

            $start = $this->point($line['start'] ?? null);
            $end = $this->point($line['end'] ?? null);

            if ($start === null || $end === null) {
                throw What3wordsException::unavailable();
            }

            $mapped[] = [
                'start' => $start,
                'end' => $end,
            ];
        }

        $this->cache->put($cacheKey, $mapped, 3600);

        return $mapped;
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query): array
    {
        if (! $this->isConfigured()) {
            throw What3wordsException::notConfigured();
        }

        try {
            $response = $this->http
                ->baseUrl($this->baseUrl)
                ->withHeaders(['X-Api-Key' => $this->apiKey])
                ->acceptJson()
                ->connectTimeout(3)
                ->timeout($this->timeoutSeconds)
                ->get($path, $query);
        } catch (ConnectionException) {
            $this->logger->warning('what3words request failed.', [
                'path' => $path,
                'status' => null,
            ]);

            throw What3wordsException::unavailable();
        }

        if (! $response->successful()) {
            $this->throwForStatus($path, $response);
        }

        $body = $response->json();
        if (! is_array($body)) {
            throw What3wordsException::unavailable();
        }

        return $body;
    }

    private function throwForStatus(string $path, Response $response): never
    {
        $status = $response->status();
        $errorCode = $response->json('error.code');

        $this->logger->warning('what3words request rejected.', [
            'path' => $path,
            'status' => $status,
            'error_code' => is_string($errorCode) ? $errorCode : null,
        ]);

        throw match (true) {
            $status === 402 => What3wordsException::planRequired(),
            $status === 400 => What3wordsException::invalidInput(),
            $status === 401, $status === 403 => What3wordsException::keyRejected(),
            $status === 429 => What3wordsException::rateLimited(),
            default => What3wordsException::unavailable(),
        };
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{
     *     words: string,
     *     square: array{southwest: array{lat: float, lng: float}, northeast: array{lat: float, lng: float}},
     *     coordinates: array{lat: float, lng: float},
     *     nearestPlace: ?string,
     *     country: ?string,
     *     language: ?string
     * }
     */
    private function squareFromResponse(array $body): array
    {
        $words = $body['words'] ?? null;
        $square = $body['square'] ?? null;
        $coordinates = $body['coordinates'] ?? null;

        if (! is_string($words) || $words === '' || ! is_array($square) || ! is_array($coordinates)) {
            throw What3wordsException::unavailable();
        }

        $southwest = $this->point($square['southwest'] ?? null);
        $northeast = $this->point($square['northeast'] ?? null);
        $centre = $this->point($coordinates);

        if ($southwest === null || $northeast === null || $centre === null) {
            throw What3wordsException::unavailable();
        }

        return [
            'words' => $words,
            'square' => [
                'southwest' => $southwest,
                'northeast' => $northeast,
            ],
            'coordinates' => $centre,
            'nearestPlace' => is_string($body['nearestPlace'] ?? null) ? $body['nearestPlace'] : null,
            'country' => is_string($body['country'] ?? null) ? $body['country'] : null,
            'language' => is_string($body['language'] ?? null) ? $body['language'] : null,
        ];
    }

    /**
     * @return array{lat: float, lng: float}|null
     */
    private function point(mixed $value): ?array
    {
        if (! is_array($value) || ! is_numeric($value['lat'] ?? null) || ! is_numeric($value['lng'] ?? null)) {
            return null;
        }

        return [
            'lat' => (float) $value['lat'],
            'lng' => (float) $value['lng'],
        ];
    }
}
