<?php

namespace App\Policies;

use App\Models\GisRouteMap;
use App\Models\User;

class GisRouteMapPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->permitted($user, 'view');
    }

    public function update(User $user, GisRouteMap $map): bool
    {
        return $this->permitted($user, 'edit');
    }

    public function review(User $user, GisRouteMap $map): bool
    {
        return $this->permitted($user, 'review');
    }

    public function publish(User $user, GisRouteMap $map): bool
    {
        return $this->permitted($user, 'publish');
    }

    public function permitted(User $user, string $permission): bool
    {
        if (! $user->hasAccessRole('admin') || $user->status !== 'approved') {
            return false;
        }

        // Existing administrators keep full access; an explicit list restricts GIS duties.
        return $user->gis_permissions === null || in_array($permission, (array) $user->gis_permissions, true);
    }
}
