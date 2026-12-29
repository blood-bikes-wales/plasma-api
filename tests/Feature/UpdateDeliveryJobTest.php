<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Models\DeliveryJob;
use App\Models\DeliveryJobEdit;
use App\Models\DeliveryRequest;
use App\Models\JobContentType;
use App\Models\OperationalShift;
use App\Models\Place;
use App\Rules\UkPhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\SeedsServiceAreas;
use Tests\Concerns\SignsInVolunteers;
use Tests\TestCase;

class UpdateDeliveryJobTest extends TestCase
{
    use RefreshDatabase;
    use SeedsServiceAreas;
    use SignsInVolunteers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useThreeRingsConfig();
        $this->seedServiceAreas();

        JobContentType::query()->firstOrCreate(
            ['name' => 'Blood samples'],
            ['active' => true, 'sort_order' => 1],
        );
        JobContentType::query()->firstOrCreate(
            ['name' => 'Medical samples'],
            ['active' => true, 'sort_order' => 2],
        );
        JobContentType::query()->firstOrCreate(
            ['name' => 'Retired thing'],
            ['active' => false, 'sort_order' => 99],
        );
        JobContentType::query()->firstOrCreate(
            ['name' => 'Milk'],
            ['active' => true, 'sort_order' => 3],
        );
        JobContentType::query()->firstOrCreate(
            ['name' => 'Samples - Bloods'],
            ['active' => true, 'sort_order' => 4],
        );

        Carbon::setTestNow('2026-11-28 12:00:00');
    }

    public function test_unauthenticated_and_riders_cannot_edit(): void
    {
        $job = DeliveryJob::factory()->create();

        $this->patchJson("/api/jobs/{$job->id}", [])->assertUnauthorized();

        $this->signInAs('Rider');
        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$job->id}", [
                'revision' => 'x',
                'jobDetails' => ['contents' => 'Medical samples'],
            ])
            ->assertForbidden();
    }

    public function test_a_controller_can_partially_update_job_details(): void
    {
        $job = DeliveryJob::factory()->create([
            'sender_name' => 'Dr Patel',
            'sender_phone' => '029 2074 7747',
            'sender_organisation' => 'UHW',
            'contents' => 'Blood samples',
        ]);
        $revision = $this->revision($job->id);

        $this->signInAs('Controller');
        $response = $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$job->id}", [
                'revision' => $revision,
                'jobDetails' => [
                    'sender' => [
                        'name' => 'Taylor James',
                        'phone' => '01632 960101',
                        'organisation' => 'NHS switchboard',
                    ],
                    'contents' => 'Medical samples',
                    'serviceAreas' => ['NW'],
                ],
            ]);

        $response->assertOk()
            ->assertJsonPath('sender.name', 'Taylor James')
            ->assertJsonPath('sender.phone', '01632960101')
            ->assertJsonPath('sender.organisation', 'NHS switchboard')
            ->assertJsonPath('contents', 'Medical samples')
            ->assertJsonPath('serviceAreas', ['NW'])
            ->assertJsonPath('status', JobStatus::New->value);

        $this->assertNotSame($revision, $response->json('revision'));
        $this->assertSame(1, DeliveryJobEdit::query()->count());
        $edit = DeliveryJobEdit::query()->first();
        $this->assertNotNull($edit);
        $this->assertSame($job->request_id, $edit->delivery_request_id);
        $this->assertSame($job->id, $edit->delivery_leg_id);
        $fields = array_column($edit->changes, 'field');
        $this->assertContains('sender.name', $fields);
        $this->assertContains('contents', $fields);
        $this->assertContains('serviceAreas', $fields);
    }

    public function test_omitted_fields_and_optional_clearing_are_respected(): void
    {
        $job = DeliveryJob::factory()->create([
            'sender_organisation' => 'Keep me unless cleared',
            'collection_notes' => 'Ask at reception',
            'scheduled_collection_at' => '2026-11-28 15:00:00',
        ]);
        $beforePhone = $job->request->senderParty->phone;

        $this->signInAs('Controller');
        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$job->id}", [
                'revision' => $this->revision($job->id),
                'jobDetails' => [
                    'sender' => [
                        'name' => 'Dr Patel',
                        'phone' => $beforePhone,
                        'organisation' => null,
                    ],
                    'scheduledCollectionAt' => null,
                ],
                'collection' => [
                    'notes' => null,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('sender.organisation', null)
            ->assertJsonPath('scheduledCollectionAt', null)
            ->assertJsonPath('collection.notes', null)
            ->assertJsonPath('sender.phone', UkPhoneNumber::canonical($beforePhone))
            ->assertJsonPath('contents', 'Blood samples');
    }

    public function test_read_only_lifecycle_fields_are_ignored_and_status_allocation_preserved(): void
    {
        $shift = OperationalShift::factory()->create();
        $job = DeliveryJob::factory()->create([
            'status' => JobStatus::Allocated,
            'operational_shift_id' => $shift->id,
            'allocated_at' => '2026-11-28 10:00:00',
        ]);
        $shiftId = $job->operational_shift_id;
        $allocatedAt = $job->allocated_at?->toIso8601String();

        $this->signInAs('Controller');
        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$job->id}", [
                'revision' => $this->revision($job->id),
                'jobDetails' => [
                    'contents' => 'Medical samples',
                    'status' => JobStatus::Delivered->value,
                    'reference' => 'HACKED',
                ],
                'allocatedRider' => ['shiftId' => 'nope'],
            ])
            ->assertOk()
            ->assertJsonPath('status', JobStatus::Allocated->value)
            ->assertJsonPath('reference', $job->reference)
            ->assertJsonPath('allocatedRider.shiftId', $shiftId)
            ->assertJsonPath('allocatedRider.allocatedAt', $allocatedAt)
            ->assertJsonPath('contents', 'Medical samples');
    }

    public function test_noop_update_writes_no_history(): void
    {
        $job = DeliveryJob::factory()->create(['contents' => 'Blood samples']);
        $revision = $this->revision($job->id);

        $this->signInAs('Controller');
        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$job->id}", [
                'revision' => $revision,
                'jobDetails' => [
                    'contents' => 'Blood samples',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('revision', $revision);

        $this->assertSame(0, DeliveryJobEdit::query()->count());
    }

    public function test_milk_and_standard_validation_and_historical_preservation(): void
    {
        $milk = DeliveryJob::factory()->milk(2500)->create([
            'scheduled_collection_at' => '2026-11-20 09:00:00',
        ]);
        $standard = DeliveryJob::factory()->create();

        $this->signInAs('Controller');

        // Unchanged historical milk schedule must not be re-validated as "must be future".
        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$milk->id}", [
                'revision' => $this->revision($milk->id),
                'jobDetails' => [
                    'scheduledCollectionAt' => '2026-11-20T09:00:00+00:00',
                    'sender' => [
                        'name' => 'Updated Caller',
                        'phone' => '029 2074 7747',
                        'organisation' => null,
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('scheduledCollectionAt', '2026-11-20T09:00:00+00:00')
            ->assertJsonPath('milkMillilitres', 2500)
            ->assertJsonPath('mother.name', 'Megan Evans');

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$milk->id}", [
                'revision' => $this->revision($milk->id),
                'jobDetails' => [
                    'scheduledCollectionAt' => '2026-11-20T10:00:00+00:00',
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['scheduledCollectionAt']);

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$standard->id}", [
                'revision' => $this->revision($standard->id),
                'jobDetails' => [
                    'milkMillilitres' => 1500,
                    'isBereavement' => true,
                ],
            ])
            ->assertUnprocessable();

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$standard->id}", [
                'revision' => $this->revision($standard->id),
                'jobDetails' => [
                    'jobType' => 'milk',
                    'contents' => 'Milk',
                    'milkMillilitres' => 1250,
                    'isBereavement' => true,
                    'mother' => [
                        'name' => 'New Mother',
                        'phone' => '07700 900101',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('jobType', 'milk')
            ->assertJsonPath('milkMillilitres', 1250)
            ->assertJsonPath('isBereavement', true)
            ->assertJsonPath('mother.name', 'New Mother');
    }

    public function test_editing_rejects_milk_contents_on_standard_job_and_non_milk_on_milk_job(): void
    {
        $standard = DeliveryJob::factory()->create();
        $milk = DeliveryJob::factory()->milk(2500)->create(['contents' => 'Milk']);

        $this->signInAs('Controller');

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$standard->id}", [
                'revision' => $this->revision($standard->id),
                'jobDetails' => [
                    'contents' => 'Milk',
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'jobDetails.contents' => 'Milk transfers must be booked as milk jobs.',
            ]);

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$standard->id}", [
                'revision' => $this->revision($standard->id),
                'jobDetails' => [
                    'contents' => 'Milk',
                    'milkMillilitres' => 1500,
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['jobDetails.milkMillilitres']);

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$milk->id}", [
                'revision' => $this->revision($milk->id),
                'jobDetails' => [
                    'contents' => 'Samples - Bloods',
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['jobDetails.contents']);
    }

    public function test_editing_can_remove_the_mother_from_a_milk_job(): void
    {
        $milk = DeliveryJob::factory()->bereavement()->create(['contents' => 'Milk']);

        $this->signInAs('Controller');

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$milk->id}", [
                'revision' => $this->revision($milk->id),
                'jobDetails' => [
                    'mother' => ['name' => 'Partial Only', 'phone' => ''],
                ],
            ])
            ->assertUnprocessable();

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$milk->id}", [
                'revision' => $this->revision($milk->id),
                'jobDetails' => [
                    'mother' => null,
                    'isBereavement' => true,
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['jobDetails.isBereavement']);

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$milk->id}", [
                'revision' => $this->revision($milk->id),
                'jobDetails' => [
                    'mother' => null,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('jobType', 'milk')
            ->assertJsonPath('milkMillilitres', 2500)
            ->assertJsonPath('isBereavement', false)
            ->assertJsonPath('mother', null)
            ->assertJsonPath('needsMotherContact', false);

        $this->assertDatabaseHas('milk_job_details', [
            'delivery_request_id' => $milk->request->id,
            'mother_party_id' => null,
        ]);
    }

    public function test_retired_contents_snapshot_can_remain_unchanged(): void
    {
        $job = DeliveryJob::factory()->create(['contents' => 'Retired thing']);

        $this->signInAs('Controller');
        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$job->id}", [
                'revision' => $this->revision($job->id),
                'jobDetails' => [
                    'contents' => 'Retired thing',
                    'sender' => [
                        'name' => 'Still Valid',
                        'phone' => '029 2074 7747',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('contents', 'Retired thing');

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$job->id}", [
                'revision' => $this->revision($job->id),
                'jobDetails' => [
                    'contents' => 'Retired thing',
                ],
            ])
            ->assertOk();

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$job->id}", [
                'revision' => $this->revision($job->id),
                'jobDetails' => [
                    'contents' => 'Not on the list',
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['jobDetails.contents']);
    }

    public function test_collection_and_delivery_edits_and_place_isolation(): void
    {
        $sharedPlace = Place::factory()->create([
            'external_id' => 'ChIJShared',
            'address' => 'Shared Hospital',
            'postcode' => 'SA1 1AA',
            'latitude' => 51.6,
            'longitude' => -3.9,
        ]);
        $other = DeliveryJob::factory()->create([
            'collection_place_id' => $sharedPlace->id,
        ]);
        $job = DeliveryJob::factory()->create([
            'collection_place_id' => $sharedPlace->id,
            'collection_notes' => 'Old notes',
            'estimated_collection_at' => '2026-11-28 18:00:00',
            'estimated_delivery_at' => '2026-11-28 19:00:00',
        ]);

        $this->signInAs('Controller');
        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$job->id}", [
                'revision' => $this->revision($job->id),
                'collection' => [
                    'placeId' => 'ChIJShared',
                    'address' => 'Shared Hospital — wing B',
                    'postcode' => 'SA1 1AA',
                    'latitude' => 51.6,
                    'longitude' => -3.9,
                    'notes' => 'Pathology reception',
                    'estimatedCollectionAt' => '2026-11-28T18:30:00Z',
                ],
                'delivery' => [
                    'notes' => 'Ring the bell',
                    'estimatedDeliveryAt' => '2026-11-28T19:30:00Z',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('collection.address', 'Shared Hospital — wing B')
            ->assertJsonPath('collection.notes', 'Pathology reception')
            ->assertJsonPath('delivery.notes', 'Ring the bell');

        $other->refresh()->load('collectionPlace');
        $this->assertSame('Shared Hospital', $other->collectionPlace->address);
        $this->assertSame($sharedPlace->id, $other->collection_place_id);
    }

    public function test_recorded_corrections_require_a_reason_and_preserve_cancellation(): void
    {
        $job = DeliveryJob::factory()->create([
            'status' => JobStatus::Delivered,
            'contents_confirmed' => true,
            'receipt_number' => 'RCP-1',
            'collected_at' => '2026-11-28 09:00:00',
            'recipient' => 'Dr Patel',
            'no_recipient' => false,
            'delivered_at' => '2026-11-28 10:00:00',
            'cancellation_reason_snapshot' => null,
            'cancelled_at' => null,
        ]);

        $this->signInAs('Controller');
        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$job->id}", [
                'revision' => $this->revision($job->id),
                'collection' => [
                    'collectionRecord' => [
                        'contentsConfirmed' => false,
                        'receiptNumber' => 'RCP-2',
                        'collectedAt' => '2026-11-28T09:05:00Z',
                    ],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['correctionReason']);

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$job->id}", [
                'revision' => $this->revision($job->id),
                'correctionReason' => 'Typo on the paper job sheet',
                'collection' => [
                    'collectionRecord' => [
                        'contentsConfirmed' => false,
                        'receiptNumber' => 'RCP-2',
                        'collectedAt' => '2026-11-28T09:05:00Z',
                    ],
                ],
                'delivery' => [
                    'deliveryRecord' => [
                        'noRecipient' => true,
                        'recipient' => 'ignored',
                        'deliveredAt' => '2026-11-28T10:05:00Z',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('status', JobStatus::Delivered->value)
            ->assertJsonPath('collectionRecord.receiptNumber', 'RCP-2')
            ->assertJsonPath('collectionRecord.contentsConfirmed', false)
            ->assertJsonPath('deliveryRecord.noRecipient', true)
            ->assertJsonPath('deliveryRecord.recipient', null)
            ->assertJsonPath('cancellation', null);

        $edit = DeliveryJobEdit::query()->first();
        $this->assertSame('Typo on the paper job sheet', $edit?->correction_reason);

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$job->id}", [
                'revision' => $this->revision($job->id),
                'collection' => [
                    'collectionRecord' => [
                        'contentsConfirmed' => true,
                        'receiptNumber' => 'NEW',
                        'collectedAt' => '2026-11-28T09:05:00Z',
                    ],
                ],
            ])
            ->assertUnprocessable();
    }

    public function test_cannot_create_missing_collection_or_delivery_records_via_edit(): void
    {
        $job = DeliveryJob::factory()->create(['status' => JobStatus::Allocated]);

        $this->signInAs('Controller');
        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$job->id}", [
                'revision' => $this->revision($job->id),
                'correctionReason' => 'Should not matter',
                'collection' => [
                    'collectionRecord' => [
                        'contentsConfirmed' => true,
                        'receiptNumber' => 'RCP',
                        'collectedAt' => '2026-11-28T09:00:00Z',
                    ],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['collection.collectionRecord']);
    }

    public function test_milk_collection_record_edit_requires_and_updates_tag_number(): void
    {
        $job = DeliveryJob::factory()->milk()->collected()->create([
            'contents_confirmed' => true,
            'receipt_number' => 'RCP-MILK',
            'collected_at' => '2026-11-28 09:00:00',
        ]);
        $job->request?->milkDetail?->update(['tag_number' => 'TAG-OLD']);

        $this->signInAs('Controller');
        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$job->id}", [
                'revision' => $this->revision($job->id),
                'correctionReason' => 'Wrong tag on the sheet',
                'collection' => [
                    'collectionRecord' => [
                        'contentsConfirmed' => true,
                        'receiptNumber' => 'RCP-MILK',
                        'collectedAt' => '2026-11-28T09:00:00Z',
                    ],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['collection.collectionRecord.tagNumber']);

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$job->id}", [
                'revision' => $this->revision($job->id),
                'correctionReason' => 'Wrong tag on the sheet',
                'collection' => [
                    'collectionRecord' => [
                        'contentsConfirmed' => true,
                        'receiptNumber' => 'RCP-MILK',
                        'collectedAt' => '2026-11-28T09:00:00Z',
                        'tagNumber' => 'TAG-NEW',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('tagNumber', 'TAG-NEW')
            ->assertJsonPath('collectionRecord.tagNumber', 'TAG-NEW');

        $this->assertDatabaseHas('milk_job_details', [
            'delivery_request_id' => $job->request_id,
            'tag_number' => 'TAG-NEW',
        ]);
    }

    public function test_stale_revision_and_concurrent_lifecycle_conflict(): void
    {
        $job = DeliveryJob::factory()->create();
        $stale = $this->revision($job->id);

        $this->signInAs('Controller');
        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$job->id}", [
                'revision' => $stale,
                'jobDetails' => ['contents' => 'Medical samples'],
            ])
            ->assertOk();

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$job->id}", [
                'revision' => $stale,
                'jobDetails' => ['contents' => 'Blood samples'],
            ])
            ->assertStatus(409);

        $shift = OperationalShift::factory()->create();
        $allocated = DeliveryJob::factory()->create();
        $beforeAllocate = $this->revision($allocated->id);

        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$allocated->id}/actions/allocate", ['shiftId' => $shift->id])
            ->assertOk();

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$allocated->id}", [
                'revision' => $beforeAllocate,
                'jobDetails' => ['contents' => 'Medical samples'],
            ])
            ->assertStatus(409);

        $this->assertSame(1, DeliveryJobEdit::query()->count());
    }

    public function test_audit_rolls_back_with_the_transaction(): void
    {
        $job = DeliveryJob::factory()->milk()->create();
        $revision = $this->revision($job->id);

        DeliveryJobEdit::creating(function (): void {
            throw new \RuntimeException('audit failed');
        });

        $this->signInAs('Controller');
        $this->withoutExceptionHandling();

        try {
            $this->withToken('valid-token')
                ->patchJson("/api/jobs/{$job->id}", [
                    'revision' => $revision,
                    'jobDetails' => [
                        'milkMillilitres' => 3000,
                    ],
                ]);
            $this->fail('Expected the forced audit failure.');
        } catch (\RuntimeException $e) {
            $this->assertSame('audit failed', $e->getMessage());
        }

        $this->assertSame(2500, $job->fresh()->request->milkDetail->milk_millilitres);
        $this->assertSame(0, DeliveryJobEdit::query()->count());
    }

    public function test_relay_parent_and_leg_ids_share_request_edits_and_align_handovers(): void
    {
        $seed = DeliveryJob::factory()->create([
            'reference' => 'JB-0400',
            'contents' => 'Blood samples',
        ]);
        $requestId = $seed->request_id;

        $leg1 = DeliveryJob::factory()->forRequest($seed, 1)->create([
            'collection_place_id' => Place::factory()->create([
                'external_id' => 'ChIJStart',
                'address' => 'Start',
                'latitude' => 51.5,
                'longitude' => -3.1,
            ]),
            'delivery_place_id' => Place::factory()->create([
                'external_id' => 'ChIJMid',
                'address' => 'Mid',
                'latitude' => 51.55,
                'longitude' => -3.2,
            ]),
        ]);
        $leg2 = DeliveryJob::factory()->forRequest($seed, 2)->create([
            'collection_place_id' => $leg1->delivery_place_id,
            'delivery_place_id' => Place::factory()->create([
                'external_id' => 'ChIJEnd',
                'address' => 'End',
                'latitude' => 51.6,
                'longitude' => -3.3,
            ]),
        ]);

        DeliveryRequest::query()->whereKey($requestId)->update(['status' => JobStatus::New->value]);

        $this->signInAs('Controller');
        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$requestId}", [
                'revision' => $this->revision($requestId),
                'jobDetails' => [
                    'contents' => 'Medical samples',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('contents', 'Medical samples')
            ->assertJsonPath('isRelay', true);

        $this->withToken('valid-token')
            ->getJson("/api/jobs/{$leg1->id}")
            ->assertOk()
            ->assertJsonPath('contents', 'Medical samples')
            ->assertJsonPath('parentJobId', $requestId);

        $handover = [
            'placeId' => 'ChIJNewMid',
            'address' => 'New Midpoint',
            'postcode' => 'SA1 2BB',
            'latitude' => 51.56,
            'longitude' => -3.25,
        ];

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$leg1->id}", [
                'revision' => $this->revision($leg1->id),
                'delivery' => $handover,
            ])
            ->assertOk()
            ->assertJsonPath('delivery.placeId', 'ChIJNewMid');

        $leg2->refresh()->load('collectionPlace');
        $this->assertSame('ChIJNewMid', $leg2->collectionPlace->external_id);
        $this->assertSame('New Midpoint', $leg2->collectionPlace->address);
    }

    public function test_completed_job_edit_does_not_revive_old_completed_visibility(): void
    {
        $old = DeliveryJob::factory()->create([
            'status' => JobStatus::Delivered,
            'reference' => 'JB-OLD',
            'updated_at' => now()->subHours(48),
            'contents_confirmed' => true,
            'receipt_number' => 'RCP-OLD',
            'collected_at' => now()->subHours(49),
            'recipient' => 'Dr Patel',
            'delivered_at' => now()->subHours(48),
        ]);

        // Pin request updated_at as well (factory may sync status without matching age).
        DeliveryRequest::withoutTimestamps(function () use ($old): void {
            DeliveryRequest::query()->whereKey($old->request_id)->update([
                'status' => JobStatus::Delivered->value,
                'updated_at' => now()->subHours(48),
            ]);
        });

        $this->signInAs('Controller');
        $this->withToken('valid-token')
            ->getJson('/api/jobs/completed')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$old->id}", [
                'revision' => $this->revision($old->id),
                'correctionReason' => 'Spelling on receipt',
                'collection' => [
                    'collectionRecord' => [
                        'contentsConfirmed' => true,
                        'receiptNumber' => 'RCP-FIXED',
                        'collectedAt' => $old->collected_at?->toIso8601String(),
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('collectionRecord.receiptNumber', 'RCP-FIXED')
            ->assertJsonPath('status', JobStatus::Delivered->value);

        $old->refresh();
        $updatedAt = Carbon::parse($old->updated_at);
        $this->assertTrue($updatedAt->lte(now()->subHours(24)));

        $this->withToken('valid-token')
            ->getJson('/api/jobs/completed')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_edit_history_is_readable_and_redacts_mother_for_riders(): void
    {
        $job = DeliveryJob::factory()->milk()->create();

        // Both identities in one directory payload so switching tokens does not fight the cache.
        $this->fakeDirectory([
            $this->volunteer('Controller', 'controller@bloodbikes.wales', 100001),
            $this->volunteer('Rider', 'rider-only@bloodbikes.wales', 100002),
        ]);
        $this->mockVerifiedClaims('controller@bloodbikes.wales', 'google-sub-controller');

        $revision = $this->withToken('valid-token')
            ->getJson("/api/jobs/{$job->id}")
            ->assertOk()
            ->json('revision');

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/{$job->id}", [
                'revision' => $revision,
                'jobDetails' => [
                    'mother' => [
                        'name' => 'Updated Mother',
                        'phone' => '07700 900202',
                        'secondaryPhone' => null,
                    ],
                ],
            ])
            ->assertOk();

        $this->withToken('valid-token')
            ->getJson("/api/jobs/{$job->id}/edits")
            ->assertOk()
            ->assertJsonPath('data.0.changes.0.field', 'mother.name')
            ->assertJsonPath('data.0.actor.email', 'controller@bloodbikes.wales');

        $this->mockVerifiedClaims('rider-only@bloodbikes.wales', 'google-sub-rider');

        $this->withToken('valid-token')
            ->getJson("/api/jobs/{$job->id}")
            ->assertOk()
            ->assertJsonMissingPath('mother');

        $response = $this->withToken('valid-token')
            ->getJson("/api/jobs/{$job->id}/edits")
            ->assertOk();

        $fields = array_column($response->json('data.0.changes') ?? [], 'field');
        $this->assertNotContains('mother.name', $fields);
        $this->assertNotContains('mother.phone', $fields);
    }

    private function signInAs(string $role): void
    {
        $this->fakeDirectory([$this->volunteer($role)]);
        $this->mockVerifiedClaims();
    }

    private function revision(string $jobId): string
    {
        $this->signInAs('Controller');

        return $this->withToken('valid-token')
            ->getJson("/api/jobs/{$jobId}")
            ->assertOk()
            ->json('revision');
    }
}
