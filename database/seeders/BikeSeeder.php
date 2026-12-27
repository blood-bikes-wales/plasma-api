<?php

namespace Database\Seeders;

use App\Models\Bike;
use App\Models\ServiceArea;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * In-service fleet from PLM-132. Idempotent: an existing registration is left
 * alone, including a compact or differently spaced form of the same plate, so
 * portal edits survive.
 */
class BikeSeeder extends Seeder
{
    /**
     * @var list<array{registration: string, area: string, initial_mileage: int}>
     */
    public const array BIKES = [
        ['registration' => 'BC26 EGF', 'area' => 'A', 'initial_mileage' => 6728],
        ['registration' => 'CX26 OXT', 'area' => 'A', 'initial_mileage' => 18081],
        ['registration' => 'BW26 VDP', 'area' => 'E', 'initial_mileage' => 9932],
        ['registration' => 'CA24 NDU', 'area' => 'E', 'initial_mileage' => 40397],
        ['registration' => 'LF73 BBR', 'area' => 'E', 'initial_mileage' => 21538],
        ['registration' => 'KO23 FYF', 'area' => 'M', 'initial_mileage' => 48691],
        ['registration' => 'KV76 BTY', 'area' => 'M', 'initial_mileage' => 1963],
        ['registration' => 'CE26 BWZ', 'area' => 'M', 'initial_mileage' => 13350],
        ['registration' => 'BW26 UEJ', 'area' => 'M', 'initial_mileage' => 9218],
        ['registration' => 'BW75 OEC', 'area' => 'NW', 'initial_mileage' => 19718],
        ['registration' => 'BC26 HXN', 'area' => 'NW', 'initial_mileage' => 8113],
        ['registration' => 'KV25 DZO', 'area' => 'NW', 'initial_mileage' => 32399],
        ['registration' => 'KW25 YMZ', 'area' => 'NW', 'initial_mileage' => 14681],
        ['registration' => 'DU26 ZSW', 'area' => 'PE', 'initial_mileage' => 6997],
        ['registration' => 'CK24 WUP', 'area' => 'PE', 'initial_mileage' => 22429],
        ['registration' => 'DL74 AFK', 'area' => 'PO', 'initial_mileage' => 38843],
        ['registration' => 'DN75 KHL', 'area' => 'PO', 'initial_mileage' => 20742],
        ['registration' => 'DN75 CWU', 'area' => 'S', 'initial_mileage' => 11819],
        ['registration' => 'DU26 ZSR', 'area' => 'S', 'initial_mileage' => 13236],
        ['registration' => 'LF73 BBP', 'area' => 'S', 'initial_mileage' => 29941],
        ['registration' => 'CK24 KCZ', 'area' => 'S', 'initial_mileage' => 53696],
        ['registration' => 'DS74 NHN', 'area' => 'W', 'initial_mileage' => 33798],
        ['registration' => 'DS74 NHB', 'area' => 'W', 'initial_mileage' => 35232],
        ['registration' => 'KV26 APF', 'area' => 'W', 'initial_mileage' => 15779],
    ];

    /**
     * Service-area codes that must exist before the fleet can be seeded.
     * Carms (`C`) currently has no bikes, but a missing Carms area still fails.
     *
     * @var list<string>
     */
    public const array REQUIRED_AREA_CODES = ['A', 'C', 'E', 'M', 'NW', 'PE', 'PO', 'S', 'W'];

    public function run(): void
    {
        $areas = $this->areasByCode();

        foreach (self::BIKES as $bike) {
            if ($this->matchingBikes($bike['registration'])->isNotEmpty()) {
                continue;
            }

            Bike::query()->create([
                'registration' => $bike['registration'],
                'service_area_id' => $areas[$bike['area']],
                'initial_mileage' => $bike['initial_mileage'],
                'purchased_at' => null,
                'retired_at' => null,
            ]);
        }
    }

    /**
     * @return array<string, string>
     */
    private function areasByCode(): array
    {
        $areas = ServiceArea::query()
            ->whereIn('code', self::REQUIRED_AREA_CODES)
            ->pluck('id', 'code');

        $missing = array_values(array_diff(self::REQUIRED_AREA_CODES, $areas->keys()->all()));

        if ($missing !== []) {
            throw new RuntimeException(
                'Cannot seed bikes: missing service area'.(count($missing) === 1 ? '' : 's').' '.implode(', ', $missing).'.',
            );
        }

        return $areas->all();
    }

    /**
     * @return Collection<int, Bike>
     */
    private function matchingBikes(string $registration): Collection
    {
        $matches = Bike::query()
            ->whereRaw("REPLACE(UPPER(TRIM(registration)), ' ', '') = ?", [$this->compactRegistration($registration)])
            ->get();

        if ($matches->count() > 1) {
            throw new RuntimeException(
                'Cannot seed bikes: more than one existing row matches registration '.$registration.'.',
            );
        }

        return $matches;
    }

    private function compactRegistration(string $registration): string
    {
        return str_replace(' ', '', strtoupper(trim($registration)));
    }
}
