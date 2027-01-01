<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Delete audit entries older than the configured retention period.
 * The only deletion the append-only triggers allow.
 */
final class PruneAuditLogs extends Command
{
    protected $signature = 'audit:prune {--dry-run : Report how many entries would be deleted}';

    protected $description = 'Delete audit entries older than the configured retention period';

    public function handle(): int
    {
        $months = $this->retentionMonths();
        if ($months === null) {
            $this->error('AUDIT_RETENTION_MONTHS must be a whole number of at least 1.');

            return self::FAILURE;
        }

        $cutoff = now()->subMonthsNoOverflow($months)->utc();
        $cutoffValue = $cutoff->format(AuditLog::DATE_FORMAT);

        if ($this->option('dry-run')) {
            $count = DB::table('audit_logs')->where('occurred_at', '<', $cutoffValue)->count();
            $this->info("Would delete {$count} audit entries.");

            return self::SUCCESS;
        }

        $deleted = 0;

        do {
            $batch = DB::transaction(function () use ($cutoffValue): int {
                $guardId = (string) Str::uuid();
                DB::table('audit_log_purges')->insert([
                    'id' => $guardId,
                    'cutoff' => $cutoffValue,
                ]);

                $ids = DB::table('audit_logs')
                    ->where('occurred_at', '<', $cutoffValue)
                    ->orderBy('occurred_at')
                    ->orderBy('id')
                    ->limit(1000)
                    ->pluck('id');

                $count = 0;
                if ($ids->isNotEmpty()) {
                    $count = DB::table('audit_logs')->whereIn('id', $ids)->delete();
                }

                DB::table('audit_log_purges')->where('id', $guardId)->delete();

                return $count;
            });

            $deleted += $batch;
        } while ($batch === 1000);

        Log::info('Pruned expired audit entries.', [
            'deleted' => $deleted,
            'retention_months' => $months,
        ]);
        $this->info("Deleted {$deleted} audit entries.");

        return self::SUCCESS;
    }

    private function retentionMonths(): ?int
    {
        $raw = config('audit.retention_months');
        if ($raw === null || $raw === '') {
            return null;
        }

        $months = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $months === false ? null : $months;
    }
}
