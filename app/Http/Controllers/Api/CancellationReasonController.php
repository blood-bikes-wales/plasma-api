<?php

namespace App\Http\Controllers\Api;

use App\Authorization\Capability;
use App\Authorization\RequestRoles;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCancellationReasonRequest;
use App\Http\Requests\UpdateCancellationReasonRequest;
use App\Http\Resources\CancellationReasonResource;
use App\Models\CancellationReason;
use App\Models\User;
use App\Services\CancellationReasons\CancellationReasonService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CancellationReasonController extends Controller
{
    public function __construct(
        private readonly CancellationReasonService $reasons,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $includeInactive = RequestRoles::hasCapability($request, Capability::ManageCancellationReasons);

        return CancellationReasonResource::collection($this->reasons->list($includeInactive))->response();
    }

    public function store(StoreCancellationReasonRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $entry = $this->reasons->create($user, $request->validated());

        return (new CancellationReasonResource($entry))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateCancellationReasonRequest $request, CancellationReason $cancellationReason): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $entry = $this->reasons->update($user, $cancellationReason, $request->validated());

        return (new CancellationReasonResource($entry))->response();
    }
}
