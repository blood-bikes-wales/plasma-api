<?php

namespace App\Services\LocationShares;

use App\Models\LocationShare;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class LocationShareService
{
    public const string STATUS_PENDING = 'pending';

    public const string STATUS_SUBMITTED = 'submitted';

    public const string STATUS_EXPIRED = 'expired';

    public const string STATUS_REVOKED = 'revoked';

    /**
     * @return array{share: LocationShare, token: string}
     */
    public function create(User $actor): array
    {
        $this->purgeExpired();

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $share = LocationShare::query()->create([
            'created_by_user_id' => $actor->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addMinutes((int) config('location_share.ttl_minutes')),
        ]);

        return [
            'share' => $share,
            'token' => $token,
        ];
    }

    public function resolveUsable(?string $token): LocationShare
    {
        if (! is_string($token) || $token === '' || strlen($token) > 128) {
            throw new LocationShareUnavailableException;
        }

        $share = LocationShare::query()
            ->with('pin')
            ->where('token_hash', hash('sha256', $token))
            ->first();

        if ($share === null || $this->statusFor($share) !== self::STATUS_PENDING) {
            throw new LocationShareUnavailableException;
        }

        return $share;
    }

    public function recordPin(LocationShare $share, float $latitude, float $longitude): void
    {
        DB::transaction(function () use ($share, $latitude, $longitude): void {
            $locked = LocationShare::query()
                ->whereKey($share->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw new LocationShareUnavailableException;
            }

            $locked->load('pin');

            if ($this->statusFor($locked) !== self::STATUS_PENDING) {
                throw new LocationShareUnavailableException;
            }

            try {
                $locked->pin()->create([
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new LocationShareUnavailableException;
            }
        });
    }

    public function statusFor(LocationShare $share): string
    {
        if ($share->pin !== null) {
            return self::STATUS_SUBMITTED;
        }

        if ($share->revoked_at !== null) {
            return self::STATUS_REVOKED;
        }

        if (! $share->expires_at->isFuture()) {
            return self::STATUS_EXPIRED;
        }

        return self::STATUS_PENDING;
    }

    public function revoke(LocationShare $share): void
    {
        $share->loadMissing('pin');

        if ($this->statusFor($share) !== self::STATUS_PENDING) {
            return;
        }

        $share->revoked_at = now();
        $share->save();
    }

    public function findForController(string $id): LocationShare
    {
        return LocationShare::query()->with('pin')->findOrFail($id);
    }

    private function purgeExpired(): void
    {
        $cutoff = now()->subHours((int) config('location_share.retention_hours_after_expiry'));

        LocationShare::query()
            ->where('expires_at', '<', $cutoff)
            ->delete();
    }
}
