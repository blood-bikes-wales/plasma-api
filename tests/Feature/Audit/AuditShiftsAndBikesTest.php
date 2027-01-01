<?php

namespace Tests\Feature\Audit;

use App\Models\AuditLog;
use App\Models\Bike;
use App\Models\ServiceArea;

class AuditShiftsAndBikesTest extends AuditTestCase
{
    public function test_logon_and_logoff_record_shift_and_mileage_entries(): void
    {
        $bike = Bike::factory()->create([
            'registration' => 'CF12 ABC',
            'initial_mileage' => 1000,
            'service_area_id' => ServiceArea::query()->where('code', 'E')->value('id'),
        ]);

        $this->fakeDirectory([
            $this->volunteer('Controller', 'rider@bloodbikes.wales', 100010),
            $this->volunteer('Rider - East', 'alex@bloodbikes.wales', 100001),
        ]);
        $this->mockVerifiedClaims();

        $shiftId = $this->withToken('valid-token')
            ->postJson('/api/shifts/logon', [
                'riderId' => '100001',
                'bikeId' => $bike->id,
                'startMileage' => 1000,
            ])
            ->assertCreated()
            ->json('id');

        $this->withToken('valid-token')
            ->postJson("/api/shifts/{$shiftId}/logoff", ['endMileage' => 1010])
            ->assertOk();

        $this->assertSame(
            ['shift.logged_on', 'mileage.recorded', 'shift.logged_off', 'mileage.recorded'],
            $this->actions(),
        );

        $operationIds = AuditLog::query()->pluck('operation_id')->unique();
        $this->assertCount(2, $operationIds);
    }

    public function test_bike_create_update_and_retire_are_recorded_and_an_unchanged_update_is_not(): void
    {
        $this->signInAs('Controller');

        $id = $this->withToken('valid-token')
            ->postJson('/api/bikes', [
                'registration' => 'CF12 ABC',
                'area' => 'E',
                'lastRecordedMileage' => 12000,
                'purchasedAt' => '2024-03-15',
            ])
            ->assertCreated()
            ->json('id');

        $this->withToken('valid-token')
            ->patchJson("/api/bikes/{$id}", [
                'registration' => 'CF12 ABC',
                'area' => 'E',
                'purchasedAt' => '2024-03-15',
            ])
            ->assertOk();

        $this->withToken('valid-token')
            ->patchJson("/api/bikes/{$id}", [
                'registration' => 'CF99 XYZ',
                'area' => 'E',
                'purchasedAt' => '2024-03-15',
            ])
            ->assertOk();

        $this->withToken('valid-token')
            ->postJson("/api/bikes/{$id}/retire")
            ->assertOk();

        $this->assertSame(['bike.created', 'bike.updated', 'bike.retired'], $this->actions());
    }
}
