<?php

namespace App\Services\ScheduledJobs;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * The users row that automatic work (the nightly scheduled run) is recorded
 * against. It has no Google id and a reserved .invalid address, so it can
 * never sign in, and Three Rings has no roles for it.
 */
final class SystemUser
{
    public function resolve(): User
    {
        $email = (string) config('scheduled_jobs.system_user_email');

        try {
            return User::query()->firstOrCreate(
                ['email' => $email],
                ['name' => (string) config('scheduled_jobs.system_user_name'), 'is_admin' => false],
            );
        } catch (UniqueConstraintViolationException) {
            return User::query()->where('email', $email)->firstOrFail();
        }
    }
}
