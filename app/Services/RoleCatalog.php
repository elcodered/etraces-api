<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class RoleCatalog
{
    public const PROFILES = [
        ['value' => 'inspector', 'label' => 'Inspection Officer', 'description' => 'View inspection bookings, review inspection documents, and record inspection results only.', 'access_role' => 'inspector', 'system' => true],
        ['value' => 'evaluator', 'label' => 'Tricycle Evaluator', 'description' => 'Evaluate new franchise and special permit applications through endorsement only. Add operational units on active routes; request administrator approval for edits or removals.', 'access_role' => 'evaluator', 'system' => true],
        ['value' => 'admin', 'label' => 'Section / Division Head (Administrator)', 'description' => 'Recommend application decisions, route Department Head corrections, and manage accounts, staff, routes, and services.', 'access_role' => 'admin', 'system' => true],
        ['value' => 'department_head', 'label' => 'Department Head', 'description' => 'Make final application decisions after the Section / Division Head recommendation, with a required reason.', 'access_role' => 'admin', 'system' => true],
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
        $profile = collect(self::PROFILES)->firstWhere('value', $role);
        if ($profile) {
            return $profile['access_role'];
        }
        $base = $role ? DB::table('user_roles')->where('value', $role)->value('access_role') : null;

        return collect(self::PROFILES)->firstWhere('value', $base)['access_role'] ?? null;
    }

    /** @return array<int, string> */
    public static function reviewRole(?string $role): ?string
    {
        $base = in_array($role, array_column(self::PROFILES, 'value'), true) ? $role : ($role ? DB::table('user_roles')->where('value', $role)->value('access_role') : null);

        return match ($base) {
            'admin' => 'review_head', 'department_head' => 'department_head', default => null
        };
    }

    public static function valuesForAccess(string $accessRole): array
    {
        $profiles = array_column(array_filter(self::PROFILES, fn (array $profile): bool => $profile['access_role'] === $accessRole), 'value');

        return [...$profiles, ...DB::table('user_roles')->whereIn('access_role', $profiles)->pluck('value')->all()];
    }
}
