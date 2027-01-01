<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sweep the audit queue. Cloud Scheduler starts this every 5 minutes through
 * the plasma-api-audit-drain Cloud Run job.
 */
final class DrainAuditQueue extends Command
{
    protected $signature = 'audit:drain';

    protected $description = 'Write queued audit events and report a stuck or failed audit queue';

    public function handle(): int
    {
        $this->call('queue:work', [
            'connection' => 'audit',
            '--queue' => 'audit',
            '--stop-when-empty' => true,
            '--max-time' => 50,
        ]);

        $failed = DB::table('failed_jobs')
            ->where('connection', 'audit')
            ->where('queue', 'audit')
            ->exists();

        $staleBefore = now()->subMinutes(15)->getTimestamp();
        $stale = DB::table('jobs')
            ->where('queue', 'audit')
            ->where('available_at', '<', $staleBefore)
            ->exists();

        if ($failed || $stale) {
            Log::critical('Audit queue needs attention.', [
                'failed_jobs' => $failed,
                'stale_jobs' => $stale,
            ]);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
