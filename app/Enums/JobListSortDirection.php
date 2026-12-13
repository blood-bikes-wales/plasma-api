<?php

namespace App\Enums;

/**
 * Whether GET /api/jobs/{scope} lists the chosen timestamp newest or oldest first.
 */
enum JobListSortDirection: string
{
    case Newest = 'newest';
    case Oldest = 'oldest';

    /**
     * SQL direction for orderBy on the sort column and the id tie-break.
     */
    public function sql(): string
    {
        return match ($this) {
            self::Newest => 'desc',
            self::Oldest => 'asc',
        };
    }
}
