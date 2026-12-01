<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class PaymentOrderFactory extends Factory
{
    public function definition(): array
    {
        return ['reference' => 'OPR-TEST-'.Str::uuid(), 'submission_key' => Str::uuid(), 'user_id' => User::factory()->approved(),
            'matrix_quantity' => 1, 'verification_quantity' => 1, 'application_reference' => 'PAPER-MTOP-001', 'kind' => 'mtop_registration', 'cooperative_name' => fake()->company(),
            'representative_name' => fake()->name(), 'official_email' => fake()->safeEmail(),
            'issuance_status' => 'requested', 'receipt_status' => 'none', 'supporting_documents' => [], 'history' => [], 'version' => 0];
    }
}
