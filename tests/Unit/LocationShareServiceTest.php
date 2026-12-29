<?php

namespace Tests\Unit;

use App\Models\LocationShare;
use App\Models\User;
use App\Services\LocationShares\LocationShareService;
use App\Services\LocationShares\LocationShareUnavailableException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocationShareServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_prefers_submitted_then_revoked_then_expired(): void
    {
        $shares = app(LocationShareService::class);
        $user = User::factory()->create();
        $created = $shares->create($user);
        $share = $created['share']->fresh(['pin']);

        $this->assertSame(LocationShareService::STATUS_PENDING, $shares->statusFor($share));

        $shares->recordPin($share, 51.5, -3.2);
        $this->assertSame(
            LocationShareService::STATUS_SUBMITTED,
            $shares->statusFor($share->fresh(['pin'])),
        );

        $other = $shares->create($user)['share'];
        $shares->revoke($other);
        $this->assertSame(
            LocationShareService::STATUS_REVOKED,
            $shares->statusFor($other->fresh(['pin'])),
        );

        $expired = $shares->create($user)['share'];
        $expired->expires_at = now()->subMinute();
        $expired->save();
        $this->assertSame(
            LocationShareService::STATUS_EXPIRED,
            $shares->statusFor($expired->fresh(['pin'])),
        );
    }

    public function test_an_unusable_token_is_rejected(): void
    {
        $shares = app(LocationShareService::class);

        $this->expectException(LocationShareUnavailableException::class);
        $shares->resolveUsable('not-a-real-token');
    }

    public function test_a_second_pin_is_rejected(): void
    {
        $shares = app(LocationShareService::class);
        $share = $shares->create(User::factory()->create())['share'];
        $shares->recordPin($share, 51.5, -3.2);

        $this->expectException(LocationShareUnavailableException::class);
        $shares->recordPin($share->fresh(['pin']), 51.51, -3.21);
    }

    public function test_create_deletes_shares_past_retention_and_their_pins(): void
    {
        $shares = app(LocationShareService::class);
        $user = User::factory()->create();
        $old = $shares->create($user)['share'];
        $shares->recordPin($old, 51.5, -3.2);
        $old->expires_at = now()->subHours(25);
        $old->save();

        $shares->create($user);

        $this->assertDatabaseMissing('location_shares', ['id' => $old->id]);
        $this->assertDatabaseMissing('location_share_pins', ['location_share_id' => $old->id]);
        $this->assertSame(1, LocationShare::query()->count());
    }
}
