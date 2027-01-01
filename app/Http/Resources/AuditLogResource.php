<?php

namespace App\Http\Resources;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AuditLog
 */
class AuditLogResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $action = AuditAction::from($this->action);
        $details = $this->details ?? [];

        return [
            'id' => $this->id,
            'occurredAt' => $this->occurred_at?->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'action' => $this->action,
            'user' => [
                'id' => $this->user_id,
                'name' => $this->user?->name,
                'roles' => $this->roles ?? [],
            ],
            'description' => $action->describe(is_array($details) ? $details : []),
            'entity' => $this->entity_type === null ? null : [
                'type' => $this->entity_type,
                'id' => $this->entity_id,
            ],
            'operationId' => $this->operation_id,
            'details' => (object) $details,
        ];
    }
}
