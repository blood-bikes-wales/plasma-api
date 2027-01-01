<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\IndexAuditLogRequest;
use App\Http\Resources\AuditLogResource;
use App\Services\Audit\AuditLogService;
use Illuminate\Http\JsonResponse;

class AuditController extends Controller
{
    public function __construct(
        private readonly AuditLogService $audit,
    ) {}

    public function index(IndexAuditLogRequest $request): JsonResponse
    {
        $page = $this->audit->page(
            $request->safe()->only(['userId', 'action', 'entityType', 'entityId', 'from', 'to']),
            $request->limit(),
            $request->decodedCursor(),
        );

        return response()->json([
            'data' => AuditLogResource::collection($page['entries'])->resolve(),
            'meta' => ['nextCursor' => $page['nextCursor']],
        ]);
    }
}
