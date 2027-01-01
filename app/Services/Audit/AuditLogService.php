<?php

namespace App\Services\Audit;

use App\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class AuditLogService
{
    /**
     * @param  array<string, mixed>  $filters
     * @param  array{o: string, i: string}|null  $cursor
     * @return array{entries: Collection<int, AuditLog>, nextCursor: string|null}
     */
    public function page(array $filters, int $limit, ?array $cursor): array
    {
        $query = AuditLog::query()
            ->with('user:id,name')
            ->orderByDesc('occurred_at')
            ->orderByDesc('id');

        $this->applyFilters($query, $filters);

        if ($cursor !== null) {
            $query->where(function (Builder $query) use ($cursor): void {
                $query->where('occurred_at', '<', $cursor['o'])
                    ->orWhere(function (Builder $query) use ($cursor): void {
                        $query->where('occurred_at', '=', $cursor['o'])
                            ->where('id', '<', $cursor['i']);
                    });
            });
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $entries = $rows->take($limit)->values();

        $nextCursor = null;
        if ($hasMore && $entries->isNotEmpty()) {
            /** @var AuditLog $last */
            $last = $entries->last();
            $nextCursor = $this->encodeCursor($last);
        }

        return ['entries' => $entries, 'nextCursor' => $nextCursor];
    }

    /**
     * @param  Builder<AuditLog>  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        if (isset($filters['userId'])) {
            $query->where('user_id', $filters['userId']);
        }
        if (isset($filters['action'])) {
            $query->where('action', $filters['action']);
        }
        if (isset($filters['entityType'])) {
            $query->where('entity_type', $filters['entityType']);
        }
        if (isset($filters['entityId'])) {
            $query->where('entity_id', $filters['entityId']);
        }
        if (isset($filters['from'])) {
            $query->where('occurred_at', '>=', CarbonImmutable::parse($filters['from'])->utc()->format(AuditLog::DATE_FORMAT));
        }
        if (isset($filters['to'])) {
            $query->where('occurred_at', '<', CarbonImmutable::parse($filters['to'])->utc()->format(AuditLog::DATE_FORMAT));
        }
    }

    private function encodeCursor(AuditLog $entry): string
    {
        $occurred = $entry->occurred_at?->utc()->format(AuditLog::DATE_FORMAT) ?? '';

        return rtrim(strtr(base64_encode(json_encode([
            'o' => $occurred,
            'i' => $entry->id,
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }
}
