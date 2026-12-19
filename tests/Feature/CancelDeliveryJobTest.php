<?php

namespace Tests\Feature;

use App\Contracts\GoogleIdTokenVerifier;
use App\Enums\JobStatus;
use App\Models\CancellationReason;
use App\Models\DeliveryJob;
use App\Models\DeliveryLeg;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CancelDeliveryJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.three_rings', [
            'base_url' => 'https://www.3r.org.uk',
            'key' => 'test-key',
            'contact_email' => 'dev@bloodbikes.wales',
            'rate_limit' => ['max_attempts' => 15, 'decay_seconds' => 60],
            'cache' => [
                'volunteers' => ['fresh' => 3600, 'stale' => 86400],
                'roles' => ['fresh' => 21600, 'stale' => 172800],
                'shifts' => ['fresh' => 300, 'stale' => 3600],
            ],
        ]);

        Http::preventStrayRequests();

        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();
    }

    public function test_a_reason_is_required(): void
    {
        $job = DeliveryJob::factory()->create();

        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$job->id}/cancel", ['note' => 'Just because'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reasonId']);

        $this->assertSame(JobStatus::New, $job->refresh()->status);
    }

    public function test_a_retired_or_unknown_reason_is_rejected(): void
    {
        $job = DeliveryJob::factory()->create();
        $retired = CancellationReason::factory()->inactive()->create();

        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$job->id}/cancel", ['reasonId' => $retired->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reasonId']);

        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$job->id}/cancel", ['reasonId' => 'not-a-uuid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reasonId']);
    }

    public function test_other_needs_a_note_and_a_blank_note_does_not_count(): void
    {
        $job = DeliveryJob::factory()->create();
        $other = CancellationReason::factory()->other()->create();

        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$job->id}/cancel", ['reasonId' => $other->id, 'note' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['note']);

        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$job->id}/cancel", ['reasonId' => $other->id, 'note' => '  Hospital closed the ward  '])
            ->assertOk()
            ->assertJsonPath('cancellation.reason', 'Other')
            ->assertJsonPath('cancellation.note', 'Hospital closed the ward');
    }

    public function test_the_note_is_optional_for_other_reasons(): void
    {
        $job = DeliveryJob::factory()->create();
        $reason = CancellationReason::factory()->create(['name' => 'Area closed']);

        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$job->id}/cancel", ['reasonId' => $reason->id])
            ->assertOk()
            ->assertJsonPath('status', JobStatus::Cancelled->value)
            ->assertJsonPath('cancellation.reason', 'Area closed')
            ->assertJsonPath('cancellation.note', null);
    }

    public function test_renaming_or_retiring_a_reason_keeps_the_name_on_cancelled_jobs(): void
    {
        $job = DeliveryJob::factory()->create();
        $reason = CancellationReason::factory()->create(['name' => 'Area closed']);

        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$job->id}/cancel", ['reasonId' => $reason->id])
            ->assertOk();

        $reason->update(['name' => 'Service area closed', 'active' => false]);

        $this->withToken('valid-token')
            ->getJson("/api/jobs/{$job->id}")
            ->assertOk()
            ->assertJsonPath('cancellation.reasonId', $reason->id)
            ->assertJsonPath('cancellation.reason', 'Area closed');
    }

    public function test_cancelling_a_relay_records_the_reason_on_every_open_leg(): void
    {
        $seed = DeliveryJob::factory()->create(['reference' => 'JB-0900']);
        $requestId = $seed->request_id;
        DeliveryJob::factory()->create([
            'request_id' => $requestId,
            'leg_number' => 1,
            'reference' => 'JB-0900-L1',
        ]);
        DeliveryJob::factory()->allocated()->create([
            'request_id' => $requestId,
            'leg_number' => 2,
            'reference' => 'JB-0900-L2',
        ]);
        $reason = CancellationReason::factory()->create(['name' => 'Job declined because of no available rider']);

        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$requestId}/cancel", ['reasonId' => $reason->id, 'note' => 'Nobody free tonight'])
            ->assertOk()
            ->assertJsonPath('status', JobStatus::Cancelled->value);

        $legs = DeliveryLeg::query()->where('request_id', $requestId)->get();
        $this->assertCount(2, $legs);
        $legs->each(function (DeliveryLeg $leg) use ($reason): void {
            $this->assertSame(JobStatus::Cancelled, $leg->status);
            $this->assertSame($reason->id, $leg->cancellation_reason_id);
            $this->assertSame('Job declined because of no available rider', $leg->cancellation_reason_snapshot);
            $this->assertSame('Nobody free tonight', $leg->cancellation_note);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function volunteer(string $roleName): array
    {
        return [
            'id' => 100001,
            'name' => 'Alex Morgan',
            'roles' => [
                ['role' => ['id' => 5001, 'name' => $roleName]],
            ],
            'volunteer_properties' => [
                ['volunteer_property' => ['name' => 'Email', 'value' => 'rider@bloodbikes.wales']],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $volunteer
     */
    private function fakeDirectory(array $volunteer): void
    {
        Http::fake([
            'www.3r.org.uk/directory.json*' => Http::response(['volunteers' => [$volunteer]]),
        ]);
    }

    private function mockVerifiedClaims(): void
    {
        $claims = [
            'sub' => 'google-sub-123',
            'email' => 'rider@bloodbikes.wales',
            'email_verified' => true,
            'hd' => 'bloodbikes.wales',
            'name' => 'Test User',
        ];

        $this->mock(GoogleIdTokenVerifier::class, function ($mock) use ($claims) {
            $mock->shouldReceive('verify')
                ->with('valid-token')
                ->andReturn($claims);
        });
    }
}
