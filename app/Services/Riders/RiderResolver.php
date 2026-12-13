<?php

namespace App\Services\Riders;

use App\Models\Rider;
use App\Services\ThreeRings\Data\Volunteer;
use App\Services\ThreeRings\Exceptions\ThreeRingsException;
use App\Services\ThreeRings\ThreeRingsClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Turns a Three Rings volunteer id into the local riders row, the same way shift logon does.
 */
final class RiderResolver
{
    public function __construct(private readonly ThreeRingsClient $threeRings) {}

    public function fromExternalId(int $externalId): Rider
    {
        if ($externalId <= 0) {
            throw ValidationException::withMessages([
                'plannedRiderId' => ['Choose a rider from the directory.'],
            ]);
        }

        $volunteer = $this->volunteer($externalId);

        $rider = Rider::query()->where('external_id', $volunteer->id)->first();

        if ($rider === null) {
            return Rider::query()->create([
                'external_id' => $volunteer->id,
                'name' => $volunteer->name,
            ]);
        }

        if ($rider->name !== $volunteer->name) {
            $rider->name = $volunteer->name;
            $rider->save();
        }

        return $rider;
    }

    private function volunteer(int $externalId): Volunteer
    {
        try {
            $volunteer = $this->threeRings->volunteers()->first(
                static fn (Volunteer $candidate): bool => $candidate->id === $externalId,
            );
        } catch (Throwable $exception) {
            $this->throwDirectoryUnavailable($externalId, $exception);
        }

        if ($volunteer === null) {
            throw ValidationException::withMessages([
                'plannedRiderId' => ['Choose a rider from the directory.'],
            ]);
        }

        return $volunteer;
    }

    private function throwDirectoryUnavailable(int $externalId, Throwable $exception): never
    {
        if ($exception instanceof ThreeRingsException) {
            Log::warning('Three Rings directory unavailable while resolving a planned rider.', [
                'external_id' => $externalId,
                'exception' => $exception,
            ]);

            throw new HttpException(503, 'Volunteer directory is unavailable.');
        }

        Log::error('Unexpected failure resolving a planned rider.', [
            'external_id' => $externalId,
            'exception' => $exception,
        ]);

        throw new HttpException(503, 'Volunteer directory is unavailable.');
    }
}
