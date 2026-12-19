<?php

namespace App\Rules;

use App\Models\CancellationReason;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A cancellation reason name must be unique ignoring case.
 */
class UniqueCancellationReasonName implements ValidationRule
{
    public function __construct(private readonly ?string $ignoreId = null) {}

    /**
     * Trim and collapse inner whitespace.
     */
    public static function normalise(mixed $name): mixed
    {
        if (! is_string($name)) {
            return $name;
        }

        $name = preg_replace('/\s+/u', ' ', trim($name));

        return $name === '' || $name === null ? null : $name;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        $query = CancellationReason::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($value)]);

        if ($this->ignoreId !== null) {
            $query->where('id', '!=', $this->ignoreId);
        }

        if ($query->exists()) {
            $fail('There is already a cancellation reason with that name.');
        }
    }
}
