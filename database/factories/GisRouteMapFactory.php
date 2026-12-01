<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class GisRouteMapFactory extends Factory
{
    public function definition(): array
    {
        return ['catalog' => 'franchise', 'route_code' => 'B1', 'franchise_route_code' => 'B1'];
    }
}
