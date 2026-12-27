<?php

namespace App\Http\Resources;

use App\Support\AuditMetadata;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AuditLogResource extends JsonResource
{
    /**
     * Transform the resource into an array matching frontend AuditLogItem contract
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'timestamp' => $this->timestamp->toIso8601String(),
            'userName' => $this->user?->name ?? ($this->user_id === null ? 'System' : 'Unavailable'),
            'userId' => $this->user_id,
            'action' => $this->action,
            'hotelId' => $this->hotel_id,
            'hotelName' => $this->hotel?->name,
            'meta' => AuditMetadata::forResponse($this->action, $this->meta),
        ];
    }
}

