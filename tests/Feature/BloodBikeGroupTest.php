<?php

namespace Tests\Feature;

use App\Contracts\GoogleIdTokenVerifier;
use App\Models\BloodBikeGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BloodBikeGroupTest extends TestCase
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
        $entry = BloodBikeGroup::factory()->create();

        $this->getJson('/api/blood-bike-groups')->assertUnauthorized();
        $this->postJson('/api/blood-bike-groups', [])->assertUnauthorized();
        $this->patchJson("/api/blood-bike-groups/{$entry->id}", [])->assertUnauthorized();
    }

    #[DataProvider('rolesThatCannotUseTheList')]
    public function test_riders_and_drivers_are_forbidden_on_every_endpoint(string $role): void
    {
        $entry = BloodBikeGroup::factory()->create();

        $this->fakeDirectory($this->volunteer($role));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')->getJson('/api/blood-bike-groups')->assertForbidden();
        $this->withToken('valid-token')
            ->postJson('/api/blood-bike-groups', ['name' => 'Freewheelers'])
            ->assertForbidden();
        $this->withToken('valid-token')
            ->patchJson("/api/blood-bike-groups/{$entry->id}", ['active' => false])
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

    public function test_controllers_see_active_groups_only(): void
    {
        BloodBikeGroup::factory()->create(['name' => 'Freewheelers', 'sort_order' => 1]);
        BloodBikeGroup::factory()->inactive()->create(['name' => 'Retired Group', 'sort_order' => 2]);

        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->getJson('/api/blood-bike-groups')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Freewheelers')
            ->assertJsonMissingPath('data.0.active');
    }

    public function test_trustees_can_create_list_and_retire_groups(): void
    {
        $this->fakeDirectory($this->volunteer('Trustee'));
        $this->mockVerifiedClaims();

        $created = $this->withToken('valid-token')
            ->postJson('/api/blood-bike-groups', ['name' => '  Freewheelers  '])
            ->assertCreated()
            ->json();

        $this->assertSame('Freewheelers', $created['name']);
        $this->assertTrue($created['active']);

        $id = $created['id'];

        $this->withToken('valid-token')
            ->patchJson("/api/blood-bike-groups/{$id}", ['active' => false])
            ->assertOk()
            ->assertJsonPath('active', false);

        $this->withToken('valid-token')
            ->getJson('/api/blood-bike-groups')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.active', false);
    }

    public function test_duplicate_names_are_rejected_ignoring_case(): void
    {
        BloodBikeGroup::factory()->create(['name' => 'Freewheelers']);

        $this->fakeDirectory($this->volunteer('Trustee'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/blood-bike-groups', ['name' => 'freewheelers'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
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

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function mockVerifiedClaims(array $overrides = []): void
    {
        $claims = array_filter(array_merge([
            'sub' => 'google-sub-123',
            'email' => 'rider@bloodbikes.wales',
            'email_verified' => true,
            'hd' => 'bloodbikes.wales',
            'name' => 'Test User',
        ], $overrides), fn ($value) => $value !== null);

        $this->mock(GoogleIdTokenVerifier::class, function ($mock) use ($claims) {
            $mock->shouldReceive('verify')
                ->with('valid-token')
                ->andReturn($claims);
        });
    }
}
