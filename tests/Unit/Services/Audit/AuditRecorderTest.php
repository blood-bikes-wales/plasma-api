<?php

namespace Tests\Unit\Services\Audit;

use App\Enums\AuditAction;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

class AuditRecorderTest extends TestCase
{
    public function test_recording_outside_a_transaction_is_rejected(): void
    {
        $this->expectException(LogicException::class);

        app(AuditRecorder::class)->record(
            new User(['name' => 'Alex']),
            AuditAction::BikeCreated,
            '01900000-0000-7000-8000-000000000001',
            ['registration' => 'CF12 ABC'],
        );
    }

    public function test_unknown_detail_keys_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function (): void {
            app(AuditRecorder::class)->record(
                new User(['name' => 'Alex']),
                AuditAction::BikeCreated,
                '01900000-0000-7000-8000-000000000001',
                ['registration' => 'CF12 ABC', 'notes' => 'secret'],
            );
        });
    }
}
