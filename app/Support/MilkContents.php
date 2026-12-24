<?php

namespace App\Support;

/**
 * The catalog entry named "Milk" is reserved for milk jobs and is not selectable on standard jobs.
 */
final class MilkContents
{
    public const string STANDARD_JOB_MESSAGE = 'Milk transfers must be booked as milk jobs.';

    public static function isMilkName(?string $name): bool
    {
        return $name !== null && mb_strtolower(trim($name)) === 'milk';
    }
}
