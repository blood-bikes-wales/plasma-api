<?php

namespace Tests\Feature\Audit;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class AuditEndpointTest extends AuditTestCase
{
    public function test_unauthenticated_requests_are_denied(): void
    {
        $this->getJson('/api/audit')->assertUnauthorized();
    }

    public function test_controllers_and_riders_cannot_read_the_trail(): void
    {
        $this->signInAs('Controller');
        $this->withToken('valid-token')->getJson('/api/audit')->assertForbidden();

        $this->signInAs('Rider');
        $this->withToken('valid-token')->getJson('/api/audit')->assertForbidden();
    }

    public function test_a_trustee_reads_newest_entries_first(): void
    {
        $this->createJob();

        $this->signInAs('Trustee');
        $this->withToken('valid-token')
            ->getJson('/api/audit')
            ->assertOk()
            ->assertJsonPath('data.0.action', 'job.created')
            ->assertJsonPath('data.0.user.roles.0', 'controller')
            ->assertJsonPath('meta.nextCursor', null);
    }

    public function test_an_admin_can_read_the_trail(): void
    {
        User::factory()->admin()->create(['email' => 'rider@bloodbikes.wales', 'google_id' => null]);
        Http::fake(['www.3r.org.uk/directory.json*' => Http::response(['volunteers' => []])]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')->getJson('/api/audit')->assertOk();
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $this->signInAs('Trustee');

        $this->withToken('valid-token')
            ->getJson('/api/audit?action=not-an-action&limit=0')
            ->assertUnprocessable();

        $this->withToken('valid-token')
            ->getJson('/api/audit?cursor=not-a-cursor')
            ->assertUnprocessable();
    }

    public function test_pagination_does_not_lose_or_repeat_entries_in_the_same_second(): void
    {
        $user = User::factory()->create();
        $occurred = '2027-01-01 12:00:00.123456';

        foreach (range(1, 3) as $index) {
            AuditLog::query()->insert([
                'id' => sprintf('01900000-0000-7000-8000-%012d', $index),
                'occurred_at' => $occurred,
                'recorded_at' => $occurred,
                'user_id' => $user->id,
                'roles' => json_encode(['trustee']),
                'action' => 'job.created',
                'entity_type' => 'job',
                'entity_id' => (string) Str::uuid(),
                'operation_id' => (string) Str::uuid(),
                'details' => json_encode(['reference' => 'JB-000'.$index]),
            ]);
        }

        $this->signInAs('Trustee');

        $first = $this->withToken('valid-token')
            ->getJson('/api/audit?limit=2')
            ->assertOk();

        $ids = collect($first->json('data'))->pluck('id');
        $cursor = $first->json('meta.nextCursor');
        $this->assertNotNull($cursor);

        $second = $this->withToken('valid-token')
            ->getJson('/api/audit?limit=2&cursor='.$cursor)
            ->assertOk();

        $ids = $ids->merge(collect($second->json('data'))->pluck('id'));
        $this->assertCount(3, $ids->unique());
        $this->assertNull($second->json('meta.nextCursor'));
    }
}
