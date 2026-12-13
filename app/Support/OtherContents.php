<?php

namespace App\Support;

/**
 * The catalog entry named "Other" is the only contents choice that carries a free-text description.
 */
final class OtherContents
{
    public static function isOtherName(?string $name): bool
    {
        return $name !== null && mb_strtolower(trim($name)) === 'other';
    }

    public static function normalise(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
