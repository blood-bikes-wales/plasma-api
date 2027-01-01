<?php

namespace App\Services\Audit;

use App\Events\AuditEventRecorded;
use App\Models\AuditLog;
use Illuminate\Support\Facades\DB;

/**
 * The only code that inserts into audit_logs.
 */
final class AuditWriter
{
    public function write(AuditEventRecorded $event): bool
    {
        $details = $event->details === [] ? new \stdClass : $event->details;

        $inserted = DB::table('audit_logs')->insertOrIgnoreReturning([
            'id' => $event->id,
            'occurred_at' => $event->occurredAt,
            'recorded_at' => now()->utc()->format(AuditLog::DATE_FORMAT),
            'user_id' => $event->userId,
            'roles' => json_encode($event->roles, JSON_THROW_ON_ERROR),
            'action' => $event->action,
            'entity_type' => $event->entityType,
            'entity_id' => $event->entityId,
            'operation_id' => $event->operationId,
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
        ], ['id'], 'id');

        return $inserted->isNotEmpty();
    }
}
