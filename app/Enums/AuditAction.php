<?php

namespace App\Enums;

/**
 * Stable audit action codes. Descriptions are built when the trail is read.
 */
enum AuditAction: string
{
    case JobCreated = 'job.created';
    case JobUpdated = 'job.updated';
    case JobScheduled = 'job.scheduled';
    case JobRelayCreated = 'job.relay_created';
    case JobAllocated = 'job.allocated';
    case JobReallocated = 'job.reallocated';
    case JobCollected = 'job.collected';
    case JobDelivered = 'job.delivered';
    case JobCancelled = 'job.cancelled';
    case ShiftLoggedOn = 'shift.logged_on';
    case ShiftLoggedOff = 'shift.logged_off';
    case MileageRecorded = 'mileage.recorded';
    case BikeCreated = 'bike.created';
    case BikeUpdated = 'bike.updated';
    case BikeRetired = 'bike.retired';
    case BikeReturnedToLockup = 'bike.returned_to_lockup';

    public function entityType(): string
    {
        return match ($this) {
            self::JobCreated,
            self::JobUpdated,
            self::JobScheduled,
            self::JobRelayCreated,
            self::JobAllocated,
            self::JobReallocated,
            self::JobCollected,
            self::JobDelivered,
            self::JobCancelled => 'job',
            self::ShiftLoggedOn,
            self::ShiftLoggedOff => 'shift',
            self::MileageRecorded,
            self::BikeCreated,
            self::BikeUpdated,
            self::BikeRetired,
            self::BikeReturnedToLockup => 'bike',
        };
    }

    /**
     * @return list<string>
     */
    public function allowedDetailKeys(): array
    {
        return match ($this) {
            self::JobCreated => ['reference', 'deliveryRequestId', 'plannedRiderId'],
            self::JobUpdated => ['reference', 'deliveryRequestId', 'editId', 'fields'],
            self::JobScheduled => ['reference', 'deliveryRequestId', 'previous', 'next'],
            self::JobRelayCreated => ['reference', 'deliveryRequestId', 'legCount'],
            self::JobAllocated => ['reference', 'deliveryRequestId', 'shiftId'],
            self::JobReallocated => ['reference', 'deliveryRequestId', 'shiftId', 'previousShiftId'],
            self::JobCollected, self::JobDelivered => ['reference', 'deliveryRequestId'],
            self::JobCancelled => ['reference', 'deliveryRequestId', 'reasonId', 'reason'],
            self::ShiftLoggedOn => ['riderId', 'bikeId', 'registration'],
            self::ShiftLoggedOff => ['riderId', 'bikeId', 'registration', 'bikeKeptAt'],
            self::MileageRecorded => ['mileageReadingId', 'shiftId', 'kind', 'mileage', 'registration'],
            self::BikeCreated, self::BikeRetired => ['registration'],
            self::BikeUpdated => ['registration', 'changes'],
            self::BikeReturnedToLockup => ['registration', 'shiftId'],
        };
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public function describe(array $details): string
    {
        $reference = $this->text($details, 'reference', 'unknown');
        $registration = $this->text($details, 'registration', 'unknown');

        return match ($this) {
            self::JobCreated => "Created job {$reference}",
            self::JobUpdated => "Edited job {$reference}",
            self::JobScheduled => "Set the collection time for job {$reference}",
            self::JobRelayCreated => 'Converted job '.$reference.' to a relay of '.$this->text($details, 'legCount', '0').' legs',
            self::JobAllocated => "Allocated job {$reference}",
            self::JobReallocated => "Reallocated job {$reference}",
            self::JobCollected => "Marked job {$reference} collected",
            self::JobDelivered => "Marked job {$reference} delivered",
            self::JobCancelled => "Cancelled job {$reference} (".$this->text($details, 'reason', 'unknown').')',
            self::ShiftLoggedOn => "Logged a rider on with bike {$registration}",
            self::ShiftLoggedOff => 'Logged a rider off; bike kept at '.$this->text($details, 'bikeKeptAt', 'unknown'),
            self::MileageRecorded => 'Recorded '.$this->text($details, 'kind', 'unknown').' mileage '.$this->text($details, 'mileage', 'unknown')." on bike {$registration}",
            self::BikeCreated => "Added bike {$registration}",
            self::BikeUpdated => "Updated bike {$registration}",
            self::BikeRetired => "Retired bike {$registration}",
            self::BikeReturnedToLockup => "Returned bike {$registration} to lockup",
        };
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function text(array $details, string $key, string $fallback): string
    {
        $value = $details[$key] ?? null;

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return is_string($value) && $value !== '' ? $value : $fallback;
    }
}
