<?php

namespace App\Services\BloodBikeGroups;

use App\Models\BloodBikeGroup;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

final class BloodBikeGroupService
{
    /**
     * @return Collection<int, BloodBikeGroup>
     */
    public function list(bool $includeInactive): Collection
    {
        $query = BloodBikeGroup::query()
            ->orderBy('sort_order')
            ->orderByRaw('LOWER(name)')
            ->orderBy('id');

        if (! $includeInactive) {
            $query->active();
        }

        return $query->get();
    }

    /**
     * @param  array{name: string, sortOrder?: int|null, active?: bool}  $payload
     */
    public function create(User $actor, array $payload): BloodBikeGroup
    {
        try {
            $entry = BloodBikeGroup::query()->create([
                'name' => $payload['name'],
                'active' => $payload['active'] ?? true,
                'sort_order' => $payload['sortOrder'] ?? $this->nextSortOrder(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicateName();
        }

        Log::info('Blood bike group created.', [
            'blood_bike_group_id' => $entry->id,
            'name' => $entry->name,
            'user_id' => $actor->id,
        ]);

        return $entry;
    }

    /**
     * @param  array{name?: string, active?: bool, sortOrder?: int}  $payload
     */
    public function update(User $actor, BloodBikeGroup $entry, array $payload): BloodBikeGroup
    {
        if (array_key_exists('name', $payload)) {
            $entry->name = $payload['name'];
        }

        if (array_key_exists('active', $payload)) {
            $entry->active = $payload['active'];
        }

        if (array_key_exists('sortOrder', $payload)) {
            $entry->sort_order = $payload['sortOrder'];
        }

        try {
            $entry->save();
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicateName();
        }

        Log::info('Blood bike group updated.', [
            'blood_bike_group_id' => $entry->id,
            'name' => $entry->name,
            'active' => $entry->active,
            'user_id' => $actor->id,
        ]);

        return $entry;
    }

    private function nextSortOrder(): int
    {
        return ((int) BloodBikeGroup::query()->max('sort_order')) + 1;
    }

    private function duplicateName(): ValidationException
    {
        return ValidationException::withMessages([
            'name' => ['There is already a blood bike group with that name.'],
        ]);
    }
}
