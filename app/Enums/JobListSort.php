<?php

namespace App\Enums;

/**
 * How GET /api/jobs/{scope} orders the list for a signed-in user.
 */
enum JobListSort: string
{
    case CreatedAt = 'createdAt';
    case UpdatedAt = 'updatedAt';

    /**
     * Column on delivery_requests used for orderByDesc.
     */
    public function column(): string
    {
        return match ($this) {
            self::CreatedAt => 'created_at',
            self::UpdatedAt => 'updated_at',
        };
    }
}
