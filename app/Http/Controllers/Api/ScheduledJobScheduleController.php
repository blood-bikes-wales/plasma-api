<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreScheduledJobScheduleRequest;
use App\Http\Requests\UpdateScheduledJobScheduleRequest;
use App\Http\Resources\ScheduledJobScheduleResource;
use App\Models\ScheduledJobSchedule;
use App\Models\User;
use App\Services\ScheduledJobs\ScheduledJobScheduleService;
use App\Services\What3words\MapLocationResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * PLM-46: trustee/admin-only CRUD for recurring run templates
 * (access:manage-scheduled-jobs, see routes/api.php /jobs/recurring).
 */
class ScheduledJobScheduleController extends Controller
{
    public function __construct(
        private readonly ScheduledJobScheduleService $schedules,
        private readonly MapLocationResolver $locations,
    ) {}

    public function index(): JsonResponse
    {
        return ScheduledJobScheduleResource::collection($this->schedules->list())->response();
    }

    public function store(StoreScheduledJobScheduleRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $schedule = $this->schedules->create(
            $user,
            $this->locations->resolveMany($request->validated(), ['jobs.{i}.collection', 'jobs.{i}.delivery']),
        );

        return (new ScheduledJobScheduleResource($schedule))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(ScheduledJobSchedule $schedule): JsonResponse
    {
        return (new ScheduledJobScheduleResource($this->schedules->find($schedule->id)))->response();
    }

    public function update(
        UpdateScheduledJobScheduleRequest $request,
        ScheduledJobSchedule $schedule,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $updated = $this->schedules->update(
            $user,
            $schedule,
            $this->locations->resolveMany($request->validated(), ['jobs.{i}.collection', 'jobs.{i}.delivery']),
        );

        return (new ScheduledJobScheduleResource($updated))->response();
    }

    public function destroy(Request $request, ScheduledJobSchedule $schedule): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $this->schedules->delete($user, $schedule);

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
