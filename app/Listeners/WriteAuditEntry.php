<?php

namespace App\Listeners;

use App\Events\AuditEventRecorded;
use App\Services\Audit\AuditWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Queue('audit')]
#[Tries(10)]
#[Backoff([5, 30, 60, 300, 900])]
#[Timeout(15)]
class WriteAuditEntry implements ShouldQueue
{
    public function __construct(
        private readonly AuditWriter $writer,
    ) {}

    public function viaConnection(): string
    {
        return (string) config('audit.connection');
    }

    public function handle(AuditEventRecorded $event): void
    {
        $this->writer->write($event);
    }

    public function failed(AuditEventRecorded $event, Throwable $exception): void
    {
        Log::critical('Audit entry could not be written.', [
            'audit_event_id' => $event->id,
            'exception' => $exception->getMessage(),
        ]);
    }
}
