<?php

namespace App\Services\Shifts;

use Carbon\CarbonImmutable;

/**
 * The Three Rings rostered shift chosen at logon (current window, or next upcoming).
 */
final readonly class ResolvedRosterShift
{
    public function __construct(
        public string $label,
        public CarbonImmutable $startsAt,
        public ?CarbonImmutable $endsAt,
    ) {}
}
