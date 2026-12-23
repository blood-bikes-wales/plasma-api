<?php

namespace App\Services\What3words;

use App\Models\Place;
use Illuminate\Validation\ValidationException;

final class MapLocationResolver
{
    private const string CONFIRM_FAILED = "Couldn't confirm the what3words address for this location. Try again, or choose it with the place search.";

    public function __construct(
        private readonly What3wordsClient $client,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $paths
     * @return array<string, mixed>
     */
    public function resolveMany(array $data, array $paths): array
    {
        foreach ($paths as $path) {
            if (str_contains($path, '{i}')) {
                $prefix = strstr($path, '.{i}', true);
                if ($prefix === false) {
                    continue;
                }

                $items = data_get($data, $prefix);
                if (! is_array($items)) {
                    continue;
                }

                foreach (array_keys($items) as $index) {
                    $data = $this->resolvePath($data, str_replace('{i}', (string) $index, $path));
                }

                continue;
            }

            $data = $this->resolvePath($data, $path);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function resolvePath(array $data, string $path): array
    {
        $location = data_get($data, $path);
        if (! is_array($location)) {
            return $data;
        }

        data_set($data, $path, $this->resolve($location, $path));

        return $data;
    }

    /**
     * @param  array<string, mixed>  $location
     * @return array<string, mixed>
     */
    private function resolve(array $location, string $path): array
    {
        if (! array_key_exists('placeId', $location)) {
            return $location;
        }

        $placeId = (string) $location['placeId'];

        if (! str_starts_with($placeId, 'w3w:')) {
            $location['what3words'] = null;

            return $location;
        }

        $latitude = (float) $location['latitude'];
        $longitude = (float) $location['longitude'];
        $existing = $this->existingMapPlace($placeId, $latitude, $longitude);

        if ($existing !== null) {
            $words = (string) $existing->what3words;
        } else {
            try {
                $words = $this->client->convertToThreeWordAddress($latitude, $longitude)['words'];
            } catch (What3wordsException) {
                throw ValidationException::withMessages([
                    "{$path}.placeId" => self::CONFIRM_FAILED,
                ]);
            }
        }

        $location['placeId'] = "w3w:{$words}";
        $location['what3words'] = $words;

        return $location;
    }

    private function existingMapPlace(string $placeId, float $latitude, float $longitude): ?Place
    {
        return Place::query()
            ->where('external_id', $placeId)
            ->whereNotNull('what3words')
            ->get()
            ->first(function (Place $place) use ($latitude, $longitude): bool {
                return abs($place->latitude - $latitude) <= 0.000001
                    && abs($place->longitude - $longitude) <= 0.000001;
            });
    }
}
