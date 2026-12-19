<?php

namespace Database\Seeders;

use App\Models\CancellationReason;
use Illuminate\Database\Seeder;

/**
 * Starter cancellation reasons from PLM-59: the trustee list (June Jones,
 * 13 December 2026) merged with the reasons on the original ticket.
 * Idempotent: an existing entry (any case) is left alone, so trustee edits survive.
 *
 * "Other" is the only entry that requires a note on the cancellation.
 */
class CancellationReasonSeeder extends Seeder
{
    /**
     * @var list<string>
     */
    public const array REASONS = [
        'Caller cancelled',
        'Job declined because of weather/service pulled',
        'Job declined because of no available rider',
        'Job declined as times were not able to be met',
        'Job declined as it clashed with routine',
        'Area closed',
        'Contents unsupported',
        'Other',
    ];

    public function run(): void
    {
        foreach (self::REASONS as $position => $name) {
            $exists = CancellationReason::query()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->exists();

            if ($exists) {
                continue;
            }

            CancellationReason::query()->create([
                'name' => $name,
                'active' => true,
                'sort_order' => $position + 1,
            ]);
        }
    }
}
