<?php

namespace App\Authorization;

/**
 * Named permissions from the Plasma capability matrix.
 *
 * Routes check these, never a client-supplied role header.
 */
enum Capability: string
{
    case ViewActiveShifts = 'view-active-shifts';
    case ManageShifts = 'manage-shifts';
    case ViewBikes = 'view-bikes';
    case ViewVolunteers = 'view-volunteers';
    case ViewDirectory = 'view-directory';
    case CreateJob = 'create-job';
    case ViewJobs = 'view-jobs';
    case ManageBikes = 'manage-bikes';
    case ViewPostcodeAreas = 'view-postcode-areas';
    case ManagePostcodeAreas = 'manage-postcode-areas';
    case ViewJobContents = 'view-job-contents';
    case ManageJobContents = 'manage-job-contents';
    case ViewBloodBikeGroups = 'view-blood-bike-groups';
    case ManageBloodBikeGroups = 'manage-blood-bike-groups';
    case ViewCancellationReasons = 'view-cancellation-reasons';
    case ManageCancellationReasons = 'manage-cancellation-reasons';
    case ManageScheduledJobs = 'manage-scheduled-jobs';
    case ViewAudit = 'view-audit';
}
