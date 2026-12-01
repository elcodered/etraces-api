<?php

namespace Database\Factories;

use App\Models\GisRouteMap;
use Illuminate\Database\Eloquent\Factories\Factory;

class GisRouteRevisionFactory extends Factory
{
    public function definition(): array
    {
        return ['gis_route_map_id' => GisRouteMap::factory(), 'status' => 'draft', 'image_width' => 500, 'image_height' => 500, 'geometry' => ['type' => 'FeatureCollection', 'features' => []], 'settings' => ['crop_confirmed' => true, 'crop' => ['x' => 0, 'y' => 0, 'width' => 500, 'height' => 500]], 'control_points' => []];
    }
}
