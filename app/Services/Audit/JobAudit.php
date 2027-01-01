<?php

namespace App\Services\Audit;

use App\Models\DeliveryLeg;
use App\Models\DeliveryRequest;

/**
 * Public job id and the non-personal identifiers stored on every job entry.
 */
final class JobAudit
{
    public static function entityId(DeliveryRequest|DeliveryLeg $job): string
    {
        return $job->id;
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function details(DeliveryRequest|DeliveryLeg $job, array $extra = []): array
    {
        $requestId = $job instanceof DeliveryLeg ? $job->request_id : $job->id;

        return [
            'reference' => $job->reference,
            'deliveryRequestId' => $requestId,
            ...$extra,
        ];
    }
}
