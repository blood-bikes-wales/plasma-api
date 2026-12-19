<?php

namespace App\Services\ScheduledJobs;

use App\Services\Shifts\ShiftTypeResolver;
use App\Services\ThreeRings\Data\Shift;
use App\Services\ThreeRings\ThreeRingsClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Who Three Rings has rostered on a rota for a London calendar date. A shift
 * belongs to the date its start falls on in Europe/London, so last night's
 * night shift is not today's.
 */
final class RotaRosterLookup
{
    public function __construct(
        private readonly ThreeRingsClient $threeRings,
        private readonly ShiftTypeResolver $shiftTypes,
    ) {}

    /**
     * Three Rings failures propagate: the caller decides how to record them.
     *
     * @return Collection<int, Shift>
     */
    public function shiftsStartingOn(CarbonImmutable $londonDate): Collection
    {
        $zone = (string) config('scheduled_jobs.timezone', 'Europe/London');
        $day = $londonDate->setTimezone($zone)->startOfDay();
        $date = $day->toDateString();

        return $this->threeRings->shifts($day, $day->addDay())
            ->filter(static fn (Shift $shift): bool => $shift->startsAt->setTimezone($zone)->toDateString() === $date)
            ->values();
    }

    /**
     * Distinct Three Rings volunteer ids on shifts whose label matches the
     * rota title, ignoring case and extra whitespace.
     *
     * @param  Collection<int, Shift>  $shifts
     * @return list<int>
     */
    public function volunteerIdsOnRota(Collection $shifts, string $rotaTitle): array
    {
        $wanted = self::normalise($rotaTitle);
        if ($wanted === '') {
            return [];
        }

        $ids = $shifts
            ->filter(fn (Shift $shift): bool => self::normalise((string) $this->shiftTypes->labelFor($shift)) === $wanted)
            ->flatMap(static fn (Shift $shift): array => $shift->volunteerIds)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();

        return array_values($ids);
    }

    /**
     * The shift label as Three Rings wrote it, for the run record.
     *
     * @param  Collection<int, Shift>  $shifts
     */
    public function matchedLabel(Collection $shifts, string $rotaTitle): ?string
    {
        $wanted = self::normalise($rotaTitle);

        foreach ($shifts as $shift) {
            $label = $this->shiftTypes->labelFor($shift);
            if ($label !== null && self::normalise($label) === $wanted) {
                return $label;
            }
        }

        return null;
    }

    public static function normalise(string $label): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $label)));
    }
}
