<?php

namespace App\Enums;

/**
 * How the Jobs board is presented for a signed-in user (SPA layout preference).
 */
enum JobListLayout: string
{
    case List = 'list';
    case Cards = 'cards';
}
