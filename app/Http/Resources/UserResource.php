<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Services\AdminDashboardService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'         => (int) $this->id,
            'name'       => $this->name,
            'username'   => $this->username,
            'email'      => $this->email,
            'role'       => $this->role,
            'branch_id'  => $this->branch_id !== null ? (int) $this->branch_id : null,
            'branch'     => $this->whenLoaded('branch', fn (): ?array => $this->branch ? [
                'id'   => (int) $this->branch->id,
                'name' => $this->branch->name,
            ] : null),
            'created_at' => $this->created_at
                ?->copy()
                ->setTimezone(AdminDashboardService::TZ_PERU)
                ->toIso8601String(),
        ];
    }
}
