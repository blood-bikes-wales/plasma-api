<?php

use App\Enums\JobScope;
use App\Http\Controllers\Api\AuditController;
use App\Http\Controllers\Api\BikeController;
use App\Http\Controllers\Api\BloodBikeGroupController;
use App\Http\Controllers\Api\CancellationReasonController;
use App\Http\Controllers\Api\DirectoryController;
use App\Http\Controllers\Api\JobContentTypeController;
use App\Http\Controllers\Api\JobController;
use App\Http\Controllers\Api\LocationShareController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\PostcodeAreaController;
use App\Http\Controllers\Api\PublicLocationShareController;
use App\Http\Controllers\Api\ScheduledJobScheduleController;
use App\Http\Controllers\Api\ServiceAreaController;
use App\Http\Controllers\Api\ShiftController;
use App\Http\Controllers\Api\VolunteerController;
use App\Http\Controllers\Api\What3wordsController;
use Illuminate\Support\Facades\Route;

// API routes are prefixed with /api. Application endpoints will be added here.
Route::get('/', fn () => response()->json([
    'name' => config('app.name'),
]));

Route::middleware(['auth.google', 'roles'])->group(function () {
    // Any signed-in user, whatever their roles: a profile and its own settings are not a capability.
    Route::get('/me', [MeController::class, 'show'])->name('me');
    Route::patch('/me', [MeController::class, 'update'])->name('me.update');

    Route::middleware('access:view-audit')->group(function () {
        Route::get('/audit', [AuditController::class, 'index'])->name('audit.index');
    });

    Route::middleware('access:view-active-shifts')->group(function () {
        Route::get('/shifts/active', [ShiftController::class, 'active'])->name('shifts.active');
    });

    Route::middleware('access:view-bikes')->group(function () {
        Route::get('/bikes', [BikeController::class, 'index'])->name('bikes.index');
    });

    Route::middleware('access:manage-bikes')->group(function () {
        Route::post('/bikes', [BikeController::class, 'store'])->name('bikes.store');
        Route::patch('/bikes/{bike}', [BikeController::class, 'update'])->name('bikes.update');
        Route::post('/bikes/{bike}/retire', [BikeController::class, 'retire'])->name('bikes.retire');
        Route::post('/bikes/{bike}/return-to-lockup', [BikeController::class, 'returnToLockup'])
            ->name('bikes.return-to-lockup');
    });

    Route::middleware('access:view-volunteers')->group(function () {
        Route::get('/volunteers', [VolunteerController::class, 'index'])->name('volunteers.index');
    });

    Route::middleware('access:manage-shifts')->group(function () {
        Route::post('/shifts/logon', [ShiftController::class, 'logon'])->name('shifts.logon');
        Route::post('/shifts/{shift}/logoff', [ShiftController::class, 'logoff'])->name('shifts.logoff');
    });

    Route::middleware('access:view-jobs')->group(function () {
        Route::get('/jobs/{scope}', [JobController::class, 'index'])
            ->whereIn('scope', array_map(
                static fn (JobScope $scope): string => $scope->value,
                JobScope::cases(),
            ))
            ->name('jobs.index');
        // Constrained to a uuid so it can never swallow /jobs/active or /jobs/completed (or any
        // other word), and so a malformed id is a 404 rather than a Postgres uuid cast error.
        Route::get('/jobs/{job}', [JobController::class, 'show'])
            ->whereUuid('job')
            ->name('jobs.show');
        Route::get('/jobs/{job}/edits', [JobController::class, 'edits'])
            ->whereUuid('job')
            ->name('jobs.edits');
    });

    Route::middleware('access:view-directory')->group(function () {
        Route::get('/directory/volunteers', [DirectoryController::class, 'volunteers'])
            ->name('directory.volunteers');
        Route::get('/directory/bikes', [DirectoryController::class, 'bikes'])
            ->name('directory.bikes');
        Route::get('/directory/bikes/{bike}', [DirectoryController::class, 'showBike'])
            ->name('directory.bikes.show');
    });

    Route::middleware('access:create-job')->group(function () {
        Route::post('/jobs', [JobController::class, 'store'])->name('jobs.store');
        Route::patch('/jobs/{job}', [JobController::class, 'update'])
            ->whereUuid('job')
            ->name('jobs.update');
        Route::post('/jobs/{job}/relay', [JobController::class, 'relay'])->name('jobs.relay');
        Route::post('/jobs/{job}/actions/{action}', [JobController::class, 'action'])
            ->whereIn('action', ['allocate', 'collect', 'deliver'])
            ->name('jobs.action');
        // Constrained to a uuid like GET /jobs/{job}, so a malformed id is a 404 rather than a Postgres uuid cast error.
        Route::post('/jobs/{job}/schedule', [JobController::class, 'schedule'])
            ->whereUuid('job')
            ->name('jobs.schedule');
        Route::post('/jobs/{job}/cancel', [JobController::class, 'cancel'])->name('jobs.cancel');

        Route::post('/location-shares', [LocationShareController::class, 'store'])->name('location-shares.store');
        Route::get('/location-shares/{share}', [LocationShareController::class, 'show'])
            ->whereUuid('share')
            ->name('location-shares.show');
        Route::delete('/location-shares/{share}', [LocationShareController::class, 'destroy'])
            ->whereUuid('share')
            ->name('location-shares.destroy');
    });

    Route::middleware('access:create-job')->prefix('what3words')->group(function () {
        Route::get('/status', [What3wordsController::class, 'status'])->name('what3words.status');
        Route::get('/convert-to-3wa', [What3wordsController::class, 'convertToThreeWordAddress'])
            ->name('what3words.convert-to-3wa');
        Route::get('/convert-to-coordinates', [What3wordsController::class, 'convertToCoordinates'])
            ->name('what3words.convert-to-coordinates');
        Route::get('/autosuggest', [What3wordsController::class, 'autosuggest'])
            ->name('what3words.autosuggest');
        Route::get('/grid-section', [What3wordsController::class, 'gridSection'])
            ->name('what3words.grid-section');
    });

    // PLM-46: recurring run templates. Trustee/admin only; never a controller
    // capability, unlike every other /jobs/* route above. A literal "recurring"
    // segment never collides with the constrained /jobs/{scope} or /jobs/{job}
    // routes above (whereIn to JobScope values, whereUuid), and has a different
    // shape from the existing singular POST /jobs/{job}/schedule (PLM-100).
    Route::middleware('access:manage-scheduled-jobs')->group(function () {
        Route::get('/jobs/recurring', [ScheduledJobScheduleController::class, 'index'])
            ->name('jobs.recurring.index');
        Route::post('/jobs/recurring', [ScheduledJobScheduleController::class, 'store'])
            ->name('jobs.recurring.store');
        Route::get('/jobs/recurring/{schedule}', [ScheduledJobScheduleController::class, 'show'])
            ->whereUuid('schedule')
            ->name('jobs.recurring.show');
        Route::patch('/jobs/recurring/{schedule}', [ScheduledJobScheduleController::class, 'update'])
            ->whereUuid('schedule')
            ->name('jobs.recurring.update');
        Route::delete('/jobs/recurring/{schedule}', [ScheduledJobScheduleController::class, 'destroy'])
            ->whereUuid('schedule')
            ->name('jobs.recurring.destroy');
    });

    Route::middleware('access:view-postcode-areas')->group(function () {
        Route::get('/service-areas', [ServiceAreaController::class, 'index'])
            ->name('service-areas.index');
        Route::get('/postcode-areas', [PostcodeAreaController::class, 'index'])
            ->name('postcode-areas.index');
        Route::get('/postcode-areas/lookup', [PostcodeAreaController::class, 'lookup'])
            ->name('postcode-areas.lookup');
    });

    Route::middleware('access:manage-postcode-areas')->group(function () {
        Route::post('/postcode-areas', [PostcodeAreaController::class, 'store'])
            ->name('postcode-areas.store');
        Route::patch('/postcode-areas/{outbound_postcode_area}', [PostcodeAreaController::class, 'update'])
            ->name('postcode-areas.update');
        Route::post('/postcode-areas/import', [PostcodeAreaController::class, 'import'])
            ->name('postcode-areas.import');
    });

    Route::middleware('access:view-job-contents')->group(function () {
        Route::get('/job-contents', [JobContentTypeController::class, 'index'])
            ->name('job-contents.index');
    });

    Route::middleware('access:manage-job-contents')->group(function () {
        Route::post('/job-contents', [JobContentTypeController::class, 'store'])
            ->name('job-contents.store');
        Route::patch('/job-contents/{jobContent}', [JobContentTypeController::class, 'update'])
            ->name('job-contents.update');
    });

    Route::middleware('access:view-blood-bike-groups')->group(function () {
        Route::get('/blood-bike-groups', [BloodBikeGroupController::class, 'index'])
            ->name('blood-bike-groups.index');
    });

    Route::middleware('access:manage-blood-bike-groups')->group(function () {
        Route::post('/blood-bike-groups', [BloodBikeGroupController::class, 'store'])
            ->name('blood-bike-groups.store');
        Route::patch('/blood-bike-groups/{bloodBikeGroup}', [BloodBikeGroupController::class, 'update'])
            ->name('blood-bike-groups.update');
    });

    Route::middleware('access:view-cancellation-reasons')->group(function () {
        Route::get('/cancellation-reasons', [CancellationReasonController::class, 'index'])
            ->name('cancellation-reasons.index');
    });

    Route::middleware('access:manage-cancellation-reasons')->group(function () {
        Route::post('/cancellation-reasons', [CancellationReasonController::class, 'store'])
            ->name('cancellation-reasons.store');
        Route::patch('/cancellation-reasons/{cancellationReason}', [CancellationReasonController::class, 'update'])
            ->name('cancellation-reasons.update');
    });
});

// Collector location share: no Google login. The capability token is a header,
// never a path, so it is not written to request logs. Unusable tokens are 404.
Route::middleware('throttle:location-share')->prefix('public/location-share')->group(function () {
    Route::get('/', [PublicLocationShareController::class, 'show'])->name('public.location-share.show');
    Route::post('/pin', [PublicLocationShareController::class, 'pin'])->name('public.location-share.pin');
});
