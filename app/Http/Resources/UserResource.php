<?php

namespace App\Http\Resources;

use App\Enums\UserRole;
use App\Support\Media;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array matching frontend UserListItem contract
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role->value === 'superadmin' ? 'super_admin' : $this->role->value,
            'hotelId' => $this->hotel_id,
            'hotelName' => $this->hotel?->name,
            'isActive' => $this->active,
            // Last observed successful login, not general activity or online presence.
            'lastActiveAt' => $this->lastRecordedLoginAt()?->toIso8601String(),
            'phoneNumber' => $this->phone_number ?? null,
            'avatarUrl' => Media::url($this->avatar_path),
            'emailVerifiedAt' => $this->email_verified_at?->toIso8601String(),
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
            'supervisor' => $this->whenLoaded('supervisor', function () {
                $supervisor = $this->supervisor;
                if ($this->hotel_id === null || ! $supervisor
                    || $supervisor->hotel_id !== $this->hotel_id
                    || $supervisor->role !== UserRole::MANAGER) {
                    return null;
                }

                return [
                    'id' => $supervisor->id,
                    'name' => $supervisor->name,
                    'email' => $supervisor->email,
                ];
            }, null),
        ];
    }
}
