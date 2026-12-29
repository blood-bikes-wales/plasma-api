<?php

namespace Database\Seeders;

use App\Models\JobContentType;
use Illuminate\Database\Seeder;

/**
 * Starter "contents" list for New Job. Run after migrate; the table itself is
 * created empty. Idempotent: an existing entry (any case) is left alone, so
 * trustee edits survive.
 *
 * Confirmed starter list from PLM-58. "Other" is the only entry that
 * requires a free-text description on the job.
 */
class JobContentTypeSeeder extends Seeder
{
    /**
     * @var list<string>
     */
    public const array CONTENTS = [
        'Samples - Bloods',
        'Samples - Sepsis',
        'Samples - Other',
        'Medication - Prescriptions',
        'Medication - Others',
        'Notes',
        'Medical Equipment - Reagents',
        'Whole Blood',
        'Medical Equipment - Other',
        'Milk',
        'Other',
    ];

    public function run(): void
    {
        foreach (self::CONTENTS as $position => $name) {
            $exists = JobContentType::query()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->exists();

            if ($exists) {
                continue;
            }

            JobContentType::query()->create([
                'name' => $name,
                'active' => true,
                'sort_order' => $position + 1,
            ]);
        }
    }
}
