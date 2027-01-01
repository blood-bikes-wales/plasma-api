<?php

namespace Tests\Feature\Audit;

use App\Models\AuditLog;
use App\Models\Bike;
use App\Models\CancellationReason;
use App\Models\OperationalShift;
use App\Models\Rider;

class AuditJobsTest extends AuditTestCase
{
    public function test_creating_a_job_records_job_created_without_personal_data(): void
    {
        $id = $this->createJob();

        $entry = AuditLog::query()->where('action', 'job.created')->first();
        $this->assertNotNull($entry);
        $this->assertSame($id, $entry->entity_id);
        $this->assertSame('job', $entry->entity_type);
        $this->assertArrayHasKey('reference', $entry->details);
        $this->assertArrayHasKey('deliveryRequestId', $entry->details);
        $this->assertDetailsHidePersonalData();
    }

    public function test_lifecycle_actions_are_recorded_and_a_repeat_allocation_is_not(): void
    {
        $id = $this->createJob();
        $bike = Bike::factory()->create(['registration' => 'CF12 ABC']);
        $rider = Rider::factory()->create(['external_id' => 100001, 'name' => 'Alex Morgan']);
        $shift = OperationalShift::factory()->create([
            'rider_id' => $rider->id,
            'bike_id' => $bike->id,
        ]);

        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$id}/actions/allocate", ['shiftId' => $shift->id])
            ->assertOk();
        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$id}/actions/allocate", ['shiftId' => $shift->id])
            ->assertOk();
        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$id}/actions/collect", [
                'contentsConfirmed' => true,
                'receiptNumber' => 'RCP-1',
            ])
            ->assertOk();
        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$id}/actions/deliver", ['recipient' => 'Ward clerk'])
            ->assertOk();

        $this->assertSame(
            ['job.created', 'job.allocated', 'job.collected', 'job.delivered'],
            $this->actions(),
        );
        $this->assertDetailsHidePersonalData();
    }

    public function test_cancelling_records_the_reason_and_not_the_note(): void
    {
        $id = $this->createJob();
        $reason = CancellationReason::factory()->create(['name' => 'Duplicate booking']);

        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$id}/cancel", [
                'reasonId' => $reason->id,
                'note' => 'Caller asked us to drop it',
            ])
            ->assertOk();

        $entry = AuditLog::query()->where('action', 'job.cancelled')->first();
        $this->assertNotNull($entry);
        $this->assertSame($reason->id, $entry->details['reasonId']);
        $this->assertSame('Duplicate booking', $entry->details['reason']);
        $this->assertStringNotContainsString('Caller asked', json_encode($entry->details));
    }

    public function test_scheduling_the_same_time_twice_records_one_entry(): void
    {
        $id = $this->createJob();

        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$id}/schedule", ['scheduledCollectionAt' => '2027-01-02T10:00:00Z'])
            ->assertOk();
        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$id}/schedule", ['scheduledCollectionAt' => '2027-01-02T10:00:00Z'])
            ->assertOk();

        $this->assertSame(1, AuditLog::query()->where('action', 'job.scheduled')->count());
    }

    public function test_a_failed_create_records_nothing(): void
    {
        $this->signInAs('Controller');

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [])
            ->assertUnprocessable();

        $this->assertSame(0, AuditLog::query()->count());
    }
}
