<?php

namespace App\Enums;

/**
 * ISO-8601 weekday (1 = Monday … 7 = Sunday). Used by recurring run templates
 * so PLM-47 can match Carbon::dayOfWeekIso against stored day rows.
 */
enum Weekday: int
{
    case Monday = 1;
    case Tuesday = 2;
    case Wednesday = 3;
    case Thursday = 4;
    case Friday = 5;
    case Saturday = 6;
    case Sunday = 7;

    public function slug(): string
    {
        return match ($this) {
            self::Monday => 'monday',
            self::Tuesday => 'tuesday',
            self::Wednesday => 'wednesday',
            self::Thursday => 'thursday',
            self::Friday => 'friday',
            self::Saturday => 'saturday',
            self::Sunday => 'sunday',
        };
    }

    public static function tryFromSlug(string $slug): ?self
    {
        $normalised = strtolower(trim($slug));

        return match ($normalised) {
            'monday' => self::Monday,
            'tuesday' => self::Tuesday,
            'wednesday' => self::Wednesday,
            'thursday' => self::Thursday,
            'friday' => self::Friday,
            'saturday' => self::Saturday,
            'sunday' => self::Sunday,
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    public static function slugs(): array
    {
        return array_map(
            static fn (self $day): string => $day->slug(),
            self::cases(),
        );
    }
}
