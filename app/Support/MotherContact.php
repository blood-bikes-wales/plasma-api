<?php

namespace App\Support;

/**
 * A milk job's mother is optional: hospital-to-hospital and milk-bank transfers have none.
 */
final class MotherContact
{
    /**
     * An all-blank mother means "no mother", so a cleared form is not read as a partial contact.
     *
     * @param  array<string, mixed>  $mother
     * @return array<string, mixed>|null
     */
    public static function nullIfBlank(array $mother): ?array
    {
        foreach ($mother as $value) {
            if (is_string($value) && trim($value) !== '') {
                return $mother;
            }
        }

        return null;
    }
}
