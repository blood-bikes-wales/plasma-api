<?php

namespace App\Events;

/**
 * Plain payload queued with the change. No Eloquent models, so a later deploy
 * can still read a job that was queued before it.
 */
final readonly class AuditEventRecorded
{
    /**
     * @param  list<string>  $roles
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public string $id,
        public string $occurredAt,
        public string $userId,
        public array $roles,
        public string $action,
        public ?string $entityType,
        public ?string $entityId,
        public string $operationId,
        public array $details,
    ) {}
}
