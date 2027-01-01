<?php

namespace Tests\Feature\Audit;

use App\Enums\AuditAction;
use App\Events\AuditEventRecorded;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use App\Services\Audit\AuditWriter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use RuntimeException;

class AuditQueueAndRetentionTest extends AuditTestCase
{
    public function test_the_listener_is_registered(): void
    {
        $this->assertTrue(Event::hasListeners(AuditEventRecorded::class));
    }

    public function test_a_database_queue_job_is_written_by_the_drain(): void
    {
        config(['audit.connection' => 'audit']);

        $this->createJob();

        // The request writes the row after commit when it can. The queued job
        // is the retry, and writing the same event id again must not duplicate it.
        $this->assertSame(1, DB::table('jobs')->where('queue', 'audit')->count());

        $this->artisan('audit:drain')->assertSuccessful();

        $this->assertSame(1, AuditLog::query()->where('action', 'job.created')->count());
        $this->assertSame(0, DB::table('jobs')->where('queue', 'audit')->count());
    }

    public function test_a_rolled_back_action_leaves_no_entry(): void
    {
        $user = User::factory()->create();

        try {
            DB::transaction(function () use ($user): void {
                app(AuditRecorder::class)->record($user, AuditAction::BikeCreated, (string) Str::uuid(), [
                    'registration' => 'CF12 ABC',
                ]);

                throw new RuntimeException('stop');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, AuditLog::query()->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_writing_the_same_event_twice_stores_one_row(): void
    {
        $user = User::factory()->create();
        $event = new AuditEventRecorded(
            id: (string) Str::uuid7(),
            occurredAt: now()->utc()->format(AuditLog::DATE_FORMAT),
            userId: $user->id,
            roles: [],
            action: AuditAction::BikeCreated->value,
            entityType: 'bike',
            entityId: (string) Str::uuid(),
            operationId: (string) Str::uuid(),
            details: ['registration' => 'CF12 ABC'],
        );

        $this->assertTrue(app(AuditWriter::class)->write($event));
        $this->assertFalse(app(AuditWriter::class)->write($event));
        $this->assertSame(1, AuditLog::query()->count());
    }

    public function test_stored_entries_cannot_be_updated_or_deleted(): void
    {
        $user = User::factory()->create();
        $id = (string) Str::uuid7();
        AuditLog::query()->insert([
            'id' => $id,
            'occurred_at' => now()->utc()->format(AuditLog::DATE_FORMAT),
            'recorded_at' => now()->utc()->format(AuditLog::DATE_FORMAT),
            'user_id' => $user->id,
            'roles' => json_encode([]),
            'action' => 'bike.created',
            'entity_type' => 'bike',
            'entity_id' => (string) Str::uuid(),
            'operation_id' => (string) Str::uuid(),
            'details' => json_encode(['registration' => 'CF12 ABC']),
        ]);

        try {
            // A rejected statement aborts a Postgres transaction. The nested
            // transaction rolls back to a savepoint so the assertion can run.
            DB::transaction(function () use ($id): void {
                DB::table('audit_logs')->where('id', $id)->update(['action' => 'bike.retired']);
            });
            $this->fail('Update should be rejected.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('append-only', $exception->getMessage());
        }

        try {
            DB::transaction(function () use ($id): void {
                DB::table('audit_logs')->where('id', $id)->delete();
            });
            $this->fail('Delete should be rejected.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('append-only', $exception->getMessage());
        }

        $this->assertSame('bike.created', DB::table('audit_logs')->where('id', $id)->value('action'));
    }

    public function test_prune_deletes_only_expired_entries_and_respects_the_configured_period(): void
    {
        $user = User::factory()->create();
        $this->insertLog($user, now()->subMonthsNoOverflow(6)->subDay());
        $kept = $this->insertLog($user, now()->subMonthsNoOverflow(6)->addDay());

        $this->artisan('audit:prune')->assertSuccessful();

        $this->assertSame(1, AuditLog::query()->count());
        $this->assertTrue(AuditLog::query()->whereKey($kept)->exists());

        config(['audit.retention_months' => '0']);
        $this->artisan('audit:prune')->assertFailed();
        $this->assertSame(1, AuditLog::query()->count());

        config(['audit.retention_months' => '6.5']);
        $this->artisan('audit:prune')->assertFailed();
        $this->assertSame(1, AuditLog::query()->count());
    }

    public function test_every_write_route_is_audited_or_deferred(): void
    {
        $audited = [
            'jobs.store',
            'jobs.update',
            'jobs.relay',
            'jobs.action',
            'jobs.schedule',
            'jobs.cancel',
            'shifts.logon',
            'shifts.logoff',
            'bikes.store',
            'bikes.update',
            'bikes.retire',
            'bikes.return-to-lockup',
        ];

        $deferred = [
            'me.update',
            'location-shares.store',
            'location-shares.destroy',
            'public.location-share.pin',
            'jobs.recurring.store',
            'jobs.recurring.update',
            'jobs.recurring.destroy',
            'postcode-areas.store',
            'postcode-areas.update',
            'postcode-areas.import',
            'job-contents.store',
            'job-contents.update',
            'blood-bike-groups.store',
            'blood-bike-groups.update',
            'cancellation-reasons.store',
            'cancellation-reasons.update',
        ];

        $writes = collect(app('router')->getRoutes())
            ->filter(function ($route): bool {
                $uri = $route->uri();
                $methods = $route->methods();

                return str_starts_with($uri, 'api/')
                    && array_intersect($methods, ['POST', 'PUT', 'PATCH', 'DELETE']) !== [];
            })
            ->map(fn ($route): ?string => $route->getName())
            ->filter()
            ->values();

        foreach ($writes as $name) {
            $this->assertTrue(
                in_array($name, $audited, true) || in_array($name, $deferred, true),
                "Write route {$name} is neither audited nor deferred.",
            );
        }

        foreach ([...$audited, ...$deferred] as $name) {
            $this->assertTrue($writes->contains($name), "Listed route {$name} is not registered.");
        }
    }

    private function insertLog(User $user, \DateTimeInterface $occurredAt): string
    {
        $id = (string) Str::uuid7();
        $stamp = $occurredAt->format(AuditLog::DATE_FORMAT);

        AuditLog::query()->insert([
            'id' => $id,
            'occurred_at' => $stamp,
            'recorded_at' => $stamp,
            'user_id' => $user->id,
            'roles' => json_encode([]),
            'action' => 'bike.created',
            'entity_type' => 'bike',
            'entity_id' => (string) Str::uuid(),
            'operation_id' => (string) Str::uuid(),
            'details' => json_encode(['registration' => 'CF12 ABC']),
        ]);

        return $id;
    }
}
