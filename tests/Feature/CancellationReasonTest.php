<?php

namespace Tests\Feature;

use App\Contracts\GoogleIdTokenVerifier;
use App\Models\CancellationReason;
use Database\Seeders\CancellationReasonSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CancellationReasonTest extends TestCase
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
    }

    public function test_unauthenticated_requests_are_denied(): void
    {
        $entry = CancellationReason::factory()->create();

        $this->getJson('/api/cancellation-reasons')->assertUnauthorized();
        $this->postJson('/api/cancellation-reasons', [])->assertUnauthorized();
        $this->patchJson("/api/cancellation-reasons/{$entry->id}", [])->assertUnauthorized();
    }

    #[DataProvider('rolesThatCannotUseTheList')]
    public function test_riders_and_drivers_are_forbidden_on_every_endpoint(string $role): void
    {
        $entry = CancellationReason::factory()->create();

        $this->fakeDirectory($this->volunteer($role));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')->getJson('/api/cancellation-reasons')->assertForbidden();
        $this->withToken('valid-token')
            ->postJson('/api/cancellation-reasons', ['name' => 'Area closed'])
            ->assertForbidden();
        $this->withToken('valid-token')
            ->patchJson("/api/cancellation-reasons/{$entry->id}", ['active' => false])
            ->assertForbidden();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rolesThatCannotUseTheList(): array
    {
        return [
            'rider' => ['Rider'],
            'driver' => ['Driver'],
        ];
    }

    public function test_controllers_see_active_reasons_only_and_cannot_change_them(): void
    {
        $entry = CancellationReason::factory()->create(['name' => 'Caller cancelled', 'sort_order' => 1]);
        CancellationReason::factory()->inactive()->create(['name' => 'Retired reason', 'sort_order' => 2]);

        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->getJson('/api/cancellation-reasons')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Caller cancelled')
            ->assertJsonMissingPath('data.0.active');

        $this->withToken('valid-token')
            ->postJson('/api/cancellation-reasons', ['name' => 'Area closed'])
            ->assertForbidden();
        $this->withToken('valid-token')
            ->patchJson("/api/cancellation-reasons/{$entry->id}", ['active' => false])
            ->assertForbidden();
    }

    public function test_trustees_can_create_rename_reorder_and_retire_reasons(): void
    {
        $this->fakeDirectory($this->volunteer('Trustee'));
        $this->mockVerifiedClaims();

        $created = $this->withToken('valid-token')
            ->postJson('/api/cancellation-reasons', ['name' => '  Area   closed  '])
            ->assertCreated()
            ->json();

        $this->assertSame('Area closed', $created['name']);
        $this->assertTrue($created['active']);

        $id = $created['id'];

        $this->withToken('valid-token')
            ->patchJson("/api/cancellation-reasons/{$id}", ['name' => 'Area closed today', 'sortOrder' => 7])
            ->assertOk()
            ->assertJsonPath('name', 'Area closed today')
            ->assertJsonPath('sortOrder', 7);

        $this->withToken('valid-token')
            ->patchJson("/api/cancellation-reasons/{$id}", ['active' => false])
            ->assertOk()
            ->assertJsonPath('active', false);

        $this->withToken('valid-token')
            ->getJson('/api/cancellation-reasons')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.active', false);
    }

    public function test_duplicate_names_are_rejected_ignoring_case(): void
    {
        CancellationReason::factory()->create(['name' => 'Area closed']);

        $this->fakeDirectory($this->volunteer('Trustee'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/cancellation-reasons', ['name' => 'AREA CLOSED'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
    }

    public function test_the_seeder_adds_the_starter_list_in_order_and_keeps_existing_entries(): void
    {
        CancellationReason::factory()->inactive()->create(['name' => 'area closed', 'sort_order' => 99]);

        $this->seed(CancellationReasonSeeder::class);
        $this->seed(CancellationReasonSeeder::class);

        $this->assertSame(count(CancellationReasonSeeder::REASONS), CancellationReason::query()->count());
        $this->assertSame(
            'Caller cancelled',
            CancellationReason::query()->orderBy('sort_order')->value('name'),
        );

        $kept = CancellationReason::query()->whereRaw('LOWER(name) = ?', ['area closed'])->sole();
        $this->assertSame('area closed', $kept->name);
        $this->assertFalse($kept->active);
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
