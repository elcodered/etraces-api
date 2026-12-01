<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class RoleCatalog
{
    public const PROFILES = [
        ['value' => 'inspector', 'label' => 'Inspection Officer', 'description' => 'View inspection bookings, review inspection documents, and record inspection results only.', 'access_role' => 'inspector', 'system' => true],
        ['value' => 'evaluator', 'label' => 'Tricycle Evaluator', 'description' => 'Evaluate new franchise and special permit applications through endorsement only. Add operational units on active routes; request administrator approval for edits or removals.', 'access_role' => 'evaluator', 'system' => true],
        ['value' => 'admin', 'label' => 'Administrator', 'description' => 'Manage accounts, user roles, applications, routes, inspections, and complaints.', 'access_role' => 'admin', 'system' => true],
        ['value' => 'pacd', 'label' => 'PACD Personnel', 'description' => 'Review complaint identities and process complaints in the PACD workspace.', 'access_role' => 'pacd', 'system' => true],
        ['value' => 'client', 'label' => 'Client Representative', 'description' => 'Submit and track cooperative applications and inspection bookings.', 'access_role' => 'client', 'system' => true],
    ];

    /** @return array<int, array<string, mixed>> */
    public static function all(): array
    {
        return [...self::PROFILES, ...DB::table('user_roles')->orderBy('label')->get(['value', 'label', 'description', 'access_role'])
            ->map(fn (object $role): array => [...(array) $role, 'system' => false])->all()];
    }

    public static function accessRole(?string $role): ?string
    {
        if (in_array($role, array_column(self::PROFILES, 'value'), true)) {
            return $role;
        }

        return $role ? DB::table('user_roles')->where('value', $role)->value('access_role') : null;
    }

    /** @return array<int, string> */
    public static function valuesForAccess(string $accessRole): array
    {
        return [$accessRole, ...DB::table('user_roles')->where('access_role', $accessRole)->pluck('value')->all()];
    }
}
