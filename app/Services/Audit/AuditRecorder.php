<?php

namespace App\Services\Audit;

use App\Authorization\RequestRoles;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Events\AuditEventRecorded;
use App\Models\AuditLog;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * The only entry point services use to record an audit event.
 */
final class AuditRecorder
{
    public function __construct(
        private readonly AuditOperation $operation,
        private readonly AuditWriter $writer,
    ) {}

    /**
     * @param  array<string, mixed>  $details
     */
    public function record(
        User $actor,
        AuditAction $action,
        ?string $entityId,
        array $details = [],
        ?CarbonInterface $occurredAt = null,
    ): void {
        if (app('db.transactions')->callbackApplicableTransactions()->isEmpty()) {
            throw new LogicException('Audit entries must be recorded inside a database transaction.');
        }

        if (! Event::hasListeners(AuditEventRecorded::class)) {
            throw new LogicException('AuditEventRecorded has no listener.');
        }

        $unknown = array_diff(array_keys($details), $action->allowedDetailKeys());
        if ($unknown !== []) {
            throw new InvalidArgumentException('Audit details contain keys this action does not allow: '.implode(', ', $unknown));
        }

        $occurred = ($occurredAt ?? now())->utc()->format(AuditLog::DATE_FORMAT);

        $event = new AuditEventRecorded(
            id: (string) Str::uuid7(),
            occurredAt: $occurred,
            userId: $actor->id,
            roles: $this->rolesFor($actor),
            action: $action->value,
            entityType: $action->entityType(),
            entityId: $entityId,
            operationId: $this->operation->id(),
            details: $details,
        );

        event($event);

        $driver = config('queue.connections.'.config('audit.connection').'.driver');
        if ($driver === 'sync') {
            return;
        }

        DB::afterCommit(function () use ($event): void {
            try {
                $this->writer->write($event);
            } catch (Throwable $exception) {
                Log::error('Immediate audit write failed.', [
                    'audit_event_id' => $event->id,
                    'exception' => $exception->getMessage(),
                ]);
            }
        });
    }

    /**
     * @return list<string>
     */
    private function rolesFor(User $actor): array
    {
        $request = request();

        if ($request->user()?->id !== $actor->id) {
            return [];
        }

        return array_values(array_map(
            static fn (Role $role): string => $role->value,
            RequestRoles::assigned($request),
        ));
    }
}
