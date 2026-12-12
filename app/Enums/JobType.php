<?php

namespace App\Enums;

/**
 * What kind of job a controller is dispatching. Standard is the default courier job;
 * Milk is a breast milk run, which also records how much milk is being moved (millilitres).
 */
enum JobType: string
{
    case Standard = 'standard';
    case Milk = 'milk';

    /**
     * Upper limit for milk_millilitres on a single job (100 L).
     */
    public const MAX_MILK_MILLILITRES = 100_000;
}
