<?php

namespace Database\Seeders;

use App\Models\BloodBikeGroup;
use Illuminate\Database\Seeder;

/**
 * Starter list of neighbouring blood bike groups from PLM-99 (provided by
 * June Jones, trustee, on 13 December 2026).
 * Idempotent: an existing entry (any case) is left alone, so trustee edits survive.
 */
class BloodBikeGroupSeeder extends Seeder
{
    /**
     * @var list<string>
     */
    public const array GROUPS = [
        'Shropshire, Staffordshire and Cheshire Blood Bikes',
        'Bristol Freewheelers EVS',
        'Midland Freewheelers Blood Bikes',
        'Greater Manchester Blood Bikes',
        'Severn Freewheelers EVS',
        'SERV Surrey and South London',
    ];

    public function run(): void
    {
        foreach (self::GROUPS as $position => $name) {
            $exists = BloodBikeGroup::query()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->exists();

            if ($exists) {
                continue;
            }

            BloodBikeGroup::query()->create([
                'name' => $name,
                'active' => true,
                'sort_order' => $position + 1,
            ]);
        }
    }
}
