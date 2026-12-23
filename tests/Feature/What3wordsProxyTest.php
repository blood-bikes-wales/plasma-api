<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SignsInVolunteers;
use Tests\TestCase;

class What3wordsProxyTest extends TestCase
{
    use RefreshDatabase;
    use SignsInVolunteers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useThreeRingsConfig();
        $this->configureWhat3words();
    }

    public function test_unauthenticated_requests_are_denied(): void
    {
        $this->getJson('/api/what3words/status')->assertUnauthorized();
        $this->getJson('/api/what3words/convert-to-3wa?lat=51.5&lng=-3.2')->assertUnauthorized();
    }

    #[DataProvider('rolesWithoutCreateJob')]
    public function test_roles_without_create_job_are_forbidden(string $role): void
    {
        $this->signInAs($role);

        $this->withToken('valid-token')->getJson('/api/what3words/status')->assertForbidden();
        $this->withToken('valid-token')
            ->getJson('/api/what3words/convert-to-3wa?lat=51.5&lng=-3.2')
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

    public function test_status_reports_that_the_key_is_configured(): void
    {
        $this->signInAs('Controller');

        $this->withToken('valid-token')
            ->getJson('/api/what3words/status')
            ->assertOk()
            ->assertJson(['enabled' => true]);
    }

    public function test_status_reports_that_the_key_is_missing(): void
    {
        config()->set('services.what3words.key', '');
        $this->signInAs('Controller');

        $this->withToken('valid-token')
            ->getJson('/api/what3words/status')
            ->assertOk()
            ->assertJson(['enabled' => false]);
    }

    public function test_convert_to_3wa_returns_the_square_and_sends_the_api_key_header(): void
    {
        $this->signInAs('Controller');
        $this->fakeWhat3words();

        $this->withToken('valid-token')
            ->getJson('/api/what3words/convert-to-3wa?lat=51.520847&lng=-3.195521')
            ->assertOk()
            ->assertJsonPath('words', 'filled.count.soap')
            ->assertJsonPath('nearestPlace', 'Bayswater, London')
            ->assertJsonPath('square.southwest.lat', 51.520833)
            ->assertJsonPath('coordinates.lng', -3.19552);

        Http::assertSent(function (Request $request): bool {
            return str_contains($request->url(), 'convert-to-3wa')
                && $request->hasHeader('X-Api-Key', 'test-w3w-key');
        });
    }

    public function test_invalid_coordinates_are_rejected_without_calling_what3words(): void
    {
        $this->signInAs('Controller');
        $this->fakeWhat3words();

        $this->withToken('valid-token')
            ->getJson('/api/what3words/convert-to-3wa?lat=200&lng=-3.2')
            ->assertUnprocessable();

        $this->assertSame(0, $this->what3wordsCallCount());
    }

    public function test_convert_to_3wa_is_cached_for_the_point_and_the_square_centre(): void
    {
        $this->signInAs('Controller');
        $this->fakeWhat3words();

        $this->withToken('valid-token')
            ->getJson('/api/what3words/convert-to-3wa?lat=51.520847&lng=-3.195521')
            ->assertOk();

        $this->withToken('valid-token')
            ->getJson('/api/what3words/convert-to-3wa?lat=51.520847&lng=-3.195521')
            ->assertOk();

        $this->withToken('valid-token')
            ->getJson('/api/what3words/convert-to-3wa?lat=51.520850&lng=-3.195520')
            ->assertOk();

        $this->assertSame(1, $this->what3wordsCallCount());
    }

    public function test_missing_key_returns_503(): void
    {
        config()->set('services.what3words.key', null);
        $this->signInAs('Controller');
        $this->fakeWhat3words();

        $this->withToken('valid-token')
            ->getJson('/api/what3words/convert-to-3wa?lat=51.5&lng=-3.2')
            ->assertStatus(503)
            ->assertJsonPath('code', 'what3words_not_configured');

        $this->assertSame(0, $this->what3wordsCallCount());
    }

    #[DataProvider('upstreamFailures')]
    public function test_upstream_errors_are_mapped(mixed $upstream, int $status, string $code): void
    {
        $this->signInAs('Controller');
        Http::fake([
            'www.3r.org.uk/directory.json*' => Http::response(['volunteers' => [$this->volunteer('Controller')]]),
            'api.what3words.com/*' => $upstream instanceof ConnectionException
                ? fn () => throw $upstream
                : Http::response(['error' => ['code' => 'Upstream']], $upstream),
        ]);

        $this->withToken('valid-token')
            ->getJson('/api/what3words/convert-to-3wa?lat=51.5&lng=-3.2')
            ->assertStatus($status)
            ->assertJsonPath('code', $code);
    }

    /**
     * @return array<string, array{mixed, int, string}>
     */
    public static function upstreamFailures(): array
    {
        return [
            'plan required' => [402, 402, 'what3words_plan_required'],
            'key rejected' => [401, 502, 'what3words_key_rejected'],
            'rate limited' => [429, 429, 'what3words_rate_limited'],
            'server error' => [500, 503, 'what3words_unavailable'],
            'connection error' => [new ConnectionException('timed out'), 503, 'what3words_unavailable'],
            'bad request' => [400, 422, 'what3words_invalid_input'],
        ];
    }

    public function test_autosuggest_clips_to_great_britain_and_forwards_focus(): void
    {
        $this->signInAs('Controller');
        Http::fake([
            'www.3r.org.uk/directory.json*' => Http::response(['volunteers' => [$this->volunteer('Controller')]]),
            'api.what3words.com/*' => Http::response([
                'suggestions' => [[
                    'words' => 'filled.count.soap',
                    'nearestPlace' => 'Cardiff',
                    'country' => 'GB',
                    'rank' => 1,
                    'distanceToFocusKm' => 2.5,
                ]],
            ]),
        ]);

        $this->withToken('valid-token')
            ->getJson('/api/what3words/autosuggest?input=filled.count.soap&focus=51.5,-3.2')
            ->assertOk()
            ->assertJsonPath('suggestions.0.words', 'filled.count.soap')
            ->assertJsonPath('suggestions.0.distanceToFocusKm', 2.5);

        Http::assertSent(function (Request $request): bool {
            return str_contains($request->url(), 'autosuggest')
                && $request['clip-to-country'] === 'GB'
                && $request['focus'] === '51.5,-3.2';
        });
    }

    public function test_incomplete_input_is_rejected(): void
    {
        $this->signInAs('Controller');
        $this->fakeWhat3words();

        $this->withToken('valid-token')
            ->getJson('/api/what3words/autosuggest?input=filled.count')
            ->assertUnprocessable();

        $this->assertSame(0, $this->what3wordsCallCount());
    }

    public function test_convert_to_coordinates_accepts_leading_slashes(): void
    {
        $this->signInAs('Controller');
        Http::fake([
            'www.3r.org.uk/directory.json*' => Http::response(['volunteers' => [$this->volunteer('Controller')]]),
            'api.what3words.com/*' => Http::response($this->squareBody()),
        ]);

        $this->withToken('valid-token')
            ->getJson('/api/what3words/convert-to-coordinates?words='.urlencode('///Filled.Count.Soap'))
            ->assertOk()
            ->assertJsonPath('words', 'filled.count.soap');

        Http::assertSent(function (Request $request): bool {
            return str_contains($request->url(), 'convert-to-coordinates')
                && $request['words'] === 'filled.count.soap';
        });
    }

    public function test_lookups_are_rate_limited_per_user(): void
    {
        config()->set('services.what3words.requests_per_minute', 1);
        $this->signInAs('Controller');
        $this->fakeWhat3words();

        $this->withToken('valid-token')
            ->getJson('/api/what3words/convert-to-3wa?lat=51.5&lng=-3.2')
            ->assertOk();

        $this->withToken('valid-token')
            ->getJson('/api/what3words/convert-to-3wa?lat=51.6&lng=-3.3')
            ->assertStatus(429)
            ->assertJsonPath('code', 'what3words_rate_limited');
    }

    public function test_grid_section_returns_lines_and_caches_by_bounding_box(): void
    {
        $this->signInAs('Controller');
        Http::fake([
            'www.3r.org.uk/directory.json*' => Http::response(['volunteers' => [$this->volunteer('Controller')]]),
            'api.what3words.com/v3/grid-section*' => Http::response([
                'lines' => [
                    [
                        'start' => ['lat' => 51.520833, 'lng' => -3.195543],
                        'end' => ['lat' => 51.520860, 'lng' => -3.195543],
                    ],
                ],
            ]),
        ]);

        $url = '/api/what3words/grid-section?south=51.520&west=-3.196&north=51.521&east=-3.195';

        $this->withToken('valid-token')
            ->getJson($url)
            ->assertOk()
            ->assertJsonPath('lines.0.start.lat', 51.520833)
            ->assertJsonPath('lines.0.end.lng', -3.195543);

        $this->withToken('valid-token')
            ->getJson($url)
            ->assertOk();

        $this->assertSame(1, $this->what3wordsCallCount());
        Http::assertSent(function (Request $request): bool {
            return str_contains($request->url(), 'grid-section')
                && $request->hasHeader('X-Api-Key', 'test-w3w-key');
        });
    }

    public function test_grid_section_rejects_inverted_bounds(): void
    {
        $this->signInAs('Controller');
        $this->fakeWhat3words();

        $this->withToken('valid-token')
            ->getJson('/api/what3words/grid-section?south=51.521&west=-3.196&north=51.520&east=-3.195')
            ->assertUnprocessable();

        $this->assertSame(0, $this->what3wordsCallCount());
    }

    private function configureWhat3words(): void
    {
        config()->set('services.what3words', [
            'key' => 'test-w3w-key',
            'base_url' => 'https://api.what3words.com/v3',
            'timeout_seconds' => 8,
            'requests_per_minute' => 120,
        ]);
    }

    private function fakeWhat3words(): void
    {
        Http::fake([
            'www.3r.org.uk/directory.json*' => Http::response(['volunteers' => [$this->volunteer('Controller')]]),
            'api.what3words.com/*' => Http::response($this->squareBody()),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function squareBody(): array
    {
        return [
            'country' => 'GB',
            'square' => [
                'southwest' => ['lat' => 51.520833, 'lng' => -3.195543],
                'northeast' => ['lat' => 51.520860, 'lng' => -3.195499],
            ],
            'nearestPlace' => 'Bayswater, London',
            'coordinates' => ['lat' => 51.520850, 'lng' => -3.195520],
            'words' => 'filled.count.soap',
            'language' => 'en',
        ];
    }

    private function what3wordsCallCount(): int
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'api.what3words.com'))
            ->count();
    }

    private function signInAs(string $role): void
    {
        $this->fakeDirectory([$this->volunteer($role)]);
        $this->mockVerifiedClaims();
    }
}
