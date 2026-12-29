<?php

namespace Tests\Feature;

use App\Models\LocationShare;
use App\Models\LocationSharePin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SignsInVolunteers;
use Tests\TestCase;

class LocationShareTest extends TestCase
{
    use RefreshDatabase;
    use SignsInVolunteers;

    private const string UNAVAILABLE_MESSAGE = 'This link is no longer available.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->useThreeRingsConfig();
    }

    public function test_unauthenticated_controller_routes_are_denied(): void
    {
        $this->postJson('/api/location-shares')->assertUnauthorized();
        $this->getJson('/api/location-shares/'.fake()->uuid())->assertUnauthorized();
        $this->deleteJson('/api/location-shares/'.fake()->uuid())->assertUnauthorized();
    }

    #[DataProvider('rolesWithoutCreateJob')]
    public function test_roles_without_create_job_cannot_mint_poll_or_revoke(string $role): void
    {
        $this->signInAs($role);

        $this->withToken('valid-token')->postJson('/api/location-shares')->assertForbidden();
        $this->withToken('valid-token')
            ->getJson('/api/location-shares/'.fake()->uuid())
            ->assertForbidden();
        $this->withToken('valid-token')
            ->deleteJson('/api/location-shares/'.fake()->uuid())
            ->assertForbidden();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rolesWithoutCreateJob(): array
    {
        return [
            'rider' => ['Rider'],
            'driver' => ['Driver'],
            'trustee' => ['Trustee'],
        ];
    }

    public function test_a_controller_can_mint_a_share_and_only_the_hash_is_stored(): void
    {
        $this->signInAs('Controller');

        $response = $this->withToken('valid-token')
            ->postJson('/api/location-shares')
            ->assertCreated()
            ->assertJsonStructure(['id', 'token', 'expiresAt']);

        $token = $response->json('token');
        $this->assertIsString($token);
        $this->assertGreaterThanOrEqual(40, strlen($token));

        $share = LocationShare::query()->findOrFail($response->json('id'));
        $this->assertSame(hash('sha256', $token), $share->token_hash);
        $this->assertDatabaseMissing('location_shares', ['token_hash' => $token]);
        $this->assertStringNotContainsString($token, json_encode($share->getAttributes()) ?: '');
    }

    public function test_a_public_get_with_the_token_header_and_no_bearer_is_ok(): void
    {
        $token = $this->mintToken();

        $this->publicGet($token)
            ->assertOk()
            ->assertJsonStructure(['expiresAt'])
            ->assertJsonMissingPath('id')
            ->assertJsonMissingPath('token');
    }

    public function test_unusable_public_tokens_share_one_404_and_never_401(): void
    {
        $live = $this->mintToken();
        $this->publicPin($live, 51.5, -3.2)->assertNoContent();

        $expired = $this->mintToken();
        $this->travel(121)->minutes();

        $revokedId = $this->mintShare();
        $revokedToken = $revokedId['token'];
        $this->withToken('valid-token')
            ->deleteJson('/api/location-shares/'.$revokedId['id'])
            ->assertNoContent();

        $bodies = [
            $this->publicGet(null),
            $this->publicGet('wrong-token'),
            $this->publicGet($live),
            $this->publicGet($expired),
            $this->publicGet($revokedToken),
            $this->withHeaders([
                'X-Location-Share-Token' => 'wrong-token',
                'Authorization' => 'Bearer x',
            ])->getJson('/api/public/location-share'),
        ];

        foreach ($bodies as $response) {
            $response->assertNotFound()
                ->assertExactJson([
                    'message' => self::UNAVAILABLE_MESSAGE,
                    'code' => 'location_share_unavailable',
                ]);
        }
    }

    public function test_a_public_pin_is_stored_once(): void
    {
        $minted = $this->mintShare();

        $this->publicPin($minted['token'], 51.52085, -3.19552)->assertNoContent();

        $this->assertDatabaseHas('location_share_pins', [
            'location_share_id' => $minted['id'],
        ]);

        $this->publicPin($minted['token'], 51.53, -3.2)
            ->assertNotFound()
            ->assertJsonPath('code', 'location_share_unavailable');
    }

    public function test_a_pin_outside_the_uk_is_rejected_and_the_link_stays_usable(): void
    {
        $token = $this->mintToken();

        $this->publicPin($token, 40.7, -74.0)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['latitude', 'longitude']);

        $this->publicGet($token)->assertOk();
        $this->assertSame(0, LocationSharePin::query()->count());
    }

    public function test_a_bad_token_is_404_even_when_the_pin_body_is_invalid(): void
    {
        $this->withHeaders(['X-Location-Share-Token' => 'nope'])
            ->postJson('/api/public/location-share/pin', [])
            ->assertNotFound()
            ->assertJsonPath('code', 'location_share_unavailable');
    }

    public function test_poll_reports_pending_submitted_expired_and_revoked(): void
    {
        $pending = $this->mintShare();
        $this->poll($pending['id'])
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('pin', null);

        $this->publicPin($pending['token'], 51.5, -3.2)->assertNoContent();
        $this->poll($pending['id'])
            ->assertOk()
            ->assertJsonPath('status', 'submitted')
            ->assertJsonPath('pin.latitude', 51.5)
            ->assertJsonPath('pin.longitude', -3.2);

        $expired = $this->mintShare();
        $this->travel(121)->minutes();
        $this->poll($expired['id'])
            ->assertOk()
            ->assertJsonPath('status', 'expired');

        $this->travelBack();
        $revoked = $this->mintShare();
        $this->withToken('valid-token')
            ->deleteJson('/api/location-shares/'.$revoked['id'])
            ->assertNoContent();
        $this->poll($revoked['id'])
            ->assertOk()
            ->assertJsonPath('status', 'revoked');
    }

    public function test_revoking_a_pending_share_blocks_the_public_link(): void
    {
        $minted = $this->mintShare();

        $this->withToken('valid-token')
            ->deleteJson('/api/location-shares/'.$minted['id'])
            ->assertNoContent();

        $this->publicGet($minted['token'])->assertNotFound();
    }

    public function test_revoking_a_submitted_share_leaves_the_pin_readable(): void
    {
        $minted = $this->mintShare();
        $this->publicPin($minted['token'], 51.5, -3.2)->assertNoContent();

        $this->withToken('valid-token')
            ->deleteJson('/api/location-shares/'.$minted['id'])
            ->assertNoContent();

        $this->poll($minted['id'])
            ->assertOk()
            ->assertJsonPath('status', 'submitted')
            ->assertJsonPath('pin.latitude', 51.5);
    }

    public function test_minting_deletes_shares_that_expired_more_than_a_day_ago(): void
    {
        $old = $this->mintShare();
        $this->publicPin($old['token'], 51.5, -3.2)->assertNoContent();

        LocationShare::query()->whereKey($old['id'])->update([
            'expires_at' => now()->subHours(25),
        ]);

        $this->withToken('valid-token')->postJson('/api/location-shares')->assertCreated();

        $this->assertDatabaseMissing('location_shares', ['id' => $old['id']]);
        $this->assertDatabaseMissing('location_share_pins', ['location_share_id' => $old['id']]);
    }

    public function test_a_malformed_share_id_is_not_found(): void
    {
        $this->signInAs('Controller');

        $this->withToken('valid-token')
            ->getJson('/api/location-shares/not-a-uuid')
            ->assertNotFound();
    }

    public function test_mint_pin_and_poll_do_not_call_what3words(): void
    {
        $minted = $this->mintShare();
        $this->publicGet($minted['token'])->assertOk();
        $this->publicPin($minted['token'], 51.5, -3.2)->assertNoContent();
        $this->poll($minted['id'])->assertOk();

        $what3wordsCalls = collect(Http::recorded())
            ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'api.what3words.com'))
            ->count();

        $this->assertSame(0, $what3wordsCalls);
    }

    /**
     * @return array{id: string, token: string}
     */
    private function mintShare(): array
    {
        $this->signInAs('Controller');

        $response = $this->withToken('valid-token')
            ->postJson('/api/location-shares')
            ->assertCreated();

        return [
            'id' => $response->json('id'),
            'token' => $response->json('token'),
        ];
    }

    private function mintToken(): string
    {
        return $this->mintShare()['token'];
    }

    private function poll(string $id): TestResponse
    {
        return $this->withToken('valid-token')->getJson('/api/location-shares/'.$id);
    }

    private function publicGet(?string $token): TestResponse
    {
        $headers = [];
        if ($token !== null) {
            $headers['X-Location-Share-Token'] = $token;
        }

        return $this->withHeaders($headers)->getJson('/api/public/location-share');
    }

    private function publicPin(string $token, float $latitude, float $longitude): TestResponse
    {
        return $this->withHeaders(['X-Location-Share-Token' => $token])
            ->postJson('/api/public/location-share/pin', [
                'latitude' => $latitude,
                'longitude' => $longitude,
            ]);
    }

    private function signInAs(string $role): void
    {
        $this->fakeDirectory([$this->volunteer($role)]);
        $this->mockVerifiedClaims();
    }
}
