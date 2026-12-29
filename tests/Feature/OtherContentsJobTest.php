<?php

namespace Tests\Feature;

use App\Contracts\GoogleIdTokenVerifier;
use App\Models\DeliveryRequest;
use App\Models\JobContentType;
use Database\Seeders\JobContentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SeedsServiceAreas;
use Tests\TestCase;

class OtherContentsJobTest extends TestCase
{
    use RefreshDatabase;
    use SeedsServiceAreas;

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
        $this->seedServiceAreas();
        $this->seed(JobContentTypeSeeder::class);
        $this->fakeDirectory();
        $this->mockVerifiedClaims();
    }

    public function test_the_starter_list_matches_the_confirmed_contents_names(): void
    {
        $this->assertSame([
            'Samples - Bloods',
            'Samples - Sepsis',
            'Samples - Other',
            'Medication - Prescriptions',
            'Medication - Others',
            'Notes',
            'Medical Equipment - Reagents',
            'Whole Blood',
            'Medical Equipment - Other',
            'Milk',
            'Other',
        ], JobContentTypeSeeder::CONTENTS);

        $this->assertSame(
            JobContentTypeSeeder::CONTENTS,
            JobContentType::query()->orderBy('sort_order')->pluck('name')->all(),
        );
    }

    public function test_other_requires_a_description_and_similar_names_do_not(): void
    {
        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->payload('Other'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['otherContents']);

        $created = $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->payload('Other', 'Platelets from the clinic'))
            ->assertCreated()
            ->assertJsonPath('contents', 'Other')
            ->assertJsonPath('otherContents', 'Platelets from the clinic');

        $this->assertSame(
            'Platelets from the clinic',
            DeliveryRequest::query()->findOrFail($created->json('id'))->other_contents,
        );

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->payload('Samples - Other', 'Should not be sent'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['otherContents']);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->payload('Samples - Other'))
            ->assertCreated()
            ->assertJsonPath('contents', 'Samples - Other')
            ->assertJsonPath('otherContents', null);
    }

    public function test_edit_can_set_and_clear_the_other_description(): void
    {
        $created = $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->payload('Samples - Bloods'))
            ->assertCreated();

        $this->withToken('valid-token')
            ->patchJson('/api/jobs/'.$created->json('id'), [
                'revision' => $created->json('revision'),
                'jobDetails' => [
                    'contents' => 'Other',
                    'otherContents' => 'Unlabelled box',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('contents', 'Other')
            ->assertJsonPath('otherContents', 'Unlabelled box');

        $reloaded = $this->withToken('valid-token')
            ->getJson('/api/jobs/'.$created->json('id'))
            ->assertOk();

        $this->withToken('valid-token')
            ->patchJson('/api/jobs/'.$created->json('id'), [
                'revision' => $reloaded->json('revision'),
                'jobDetails' => ['contents' => 'Notes'],
            ])
            ->assertOk()
            ->assertJsonPath('contents', 'Notes')
            ->assertJsonPath('otherContents', null);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $contents, ?string $otherContents = null): array
    {
        $payload = [
            'sender' => [
                'name' => 'Dr Patel',
                'phone' => '029 2074 7747',
            ],
            'collection' => [
                'placeId' => 'ChIJCollectionPlaceId0001',
                'address' => 'University Hospital of Wales, Cardiff CF14 4XW',
                'latitude' => 51.5068,
                'longitude' => -3.19,
            ],
            'delivery' => [
                'placeId' => 'ChIJDeliveryPlaceId0001',
                'address' => 'Royal Glamorgan Hospital, Llantrisant CF72 8XR',
                'latitude' => 51.547,
                'longitude' => -3.391,
            ],
            'contents' => $contents,
            'serviceAreas' => ['E'],
        ];

        if ($otherContents !== null) {
            $payload['otherContents'] = $otherContents;
        }

        return $payload;
    }

    private function fakeDirectory(): void
    {
        Http::fake([
            'www.3r.org.uk/directory.json*' => Http::response(['volunteers' => [[
                'id' => 100001,
                'name' => 'Alex Morgan',
                'roles' => [
                    ['role' => ['id' => 5001, 'name' => 'Controller']],
                ],
                'volunteer_properties' => [
                    ['volunteer_property' => ['name' => 'Email', 'value' => 'rider@bloodbikes.wales']],
                ],
            ]]]),
        ]);
    }

    private function mockVerifiedClaims(): void
    {
        $this->mock(GoogleIdTokenVerifier::class, function ($mock): void {
            $mock->shouldReceive('verify')
                ->with('valid-token')
                ->andReturn([
                    'sub' => 'google-sub-123',
                    'email' => 'rider@bloodbikes.wales',
                    'email_verified' => true,
                    'hd' => 'bloodbikes.wales',
                    'name' => 'Test User',
                ]);
        });
    }
}
