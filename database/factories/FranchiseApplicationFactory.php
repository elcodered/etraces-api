<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class FranchiseApplicationFactory extends Factory
{
    public function definition(): array
    {
        return ['reference' => 'FR-TEST-'.Str::uuid(), 'user_id' => User::factory()->approved(), 'submission_key' => Str::uuid(), 'route_code' => 'B6', 'route_name' => 'National Road Junction to Alviola Village, Barangay Baan Km.3', 'authorized_units' => 5, 'unit_count' => 1, 'status' => 'pending'];
    }
}
