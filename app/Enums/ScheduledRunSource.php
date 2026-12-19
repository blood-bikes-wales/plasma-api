<?php

namespace App\Enums;

/**
 * Who handled a scheduled run: the nightly command (PLM-47) or a controller
 * from the desk (PLM-48).
 */
enum ScheduledRunSource: string
{
    case System = 'system';
    case Controller = 'controller';
}
