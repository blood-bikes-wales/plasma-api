<?php

namespace App\Http\Controllers\Api;

use App\Authorization\Capability;
use App\Authorization\RequestRoles;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreBloodBikeGroupRequest;
use App\Http\Requests\UpdateBloodBikeGroupRequest;
use App\Http\Resources\BloodBikeGroupResource;
use App\Models\BloodBikeGroup;
use App\Models\User;
use App\Services\BloodBikeGroups\BloodBikeGroupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BloodBikeGroupController extends Controller
{
    public function __construct(
        private readonly BloodBikeGroupService $groups,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $includeInactive = RequestRoles::hasCapability($request, Capability::ManageBloodBikeGroups);

        return BloodBikeGroupResource::collection($this->groups->list($includeInactive))->response();
    }

    public function store(StoreBloodBikeGroupRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $entry = $this->groups->create($user, $request->validated());

        return (new BloodBikeGroupResource($entry))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateBloodBikeGroupRequest $request, BloodBikeGroup $bloodBikeGroup): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $entry = $this->groups->update($user, $bloodBikeGroup, $request->validated());

        return (new BloodBikeGroupResource($entry))->response();
    }
}
