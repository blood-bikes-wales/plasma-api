<?php

namespace App\Support;

/**
 * The catalog entry named "Milk" is reserved for milk jobs and is not selectable on standard jobs.
 */
final class MilkContents
{
    public static function isMilkName(?string $name): bool
    {
        return $name !== null && mb_strtolower(trim($name)) === 'milk';
    }
}
