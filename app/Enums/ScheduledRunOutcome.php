<?php

namespace App\Enums;

/**
 * What happened when a schedule was handled for a date. Only Instantiated
 * created live jobs; every other outcome left the date for the desk (PLM-48).
 */
enum ScheduledRunOutcome: string
{
    case Instantiated = 'instantiated';
    case SkippedNoRotaTitle = 'skipped_no_rota_title';
    case SkippedNoRider = 'skipped_no_rider';
    case SkippedMultipleRiders = 'skipped_multiple_riders';
    case Failed = 'failed';
}
