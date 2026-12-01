<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class GisGeometry
{
    public function fit(array $points, int $width, int $height): array
    {
        $this->check(count($points) >= 4 && count($points) <= 30, 'Use at least four control points, spread across the map.');
        $matrix = [[0.0, 0.0, 0.0], [0.0, 0.0, 0.0], [0.0, 0.0, 0.0]];
        $longitude = $latitude = [0.0, 0.0, 0.0];
        foreach ($points as $point) {
            $this->check(is_array($point) && isset($point['x'], $point['y'], $point['lng'], $point['lat']), 'Each control point needs image X/Y and longitude/latitude.');
            foreach (['x', 'y', 'lng', 'lat'] as $key) {
                $this->check(is_numeric($point[$key]) && is_finite((float) $point[$key]), 'Control point values must be finite numbers.');
            }
            $this->check($point['x'] >= 0 && $point['x'] <= $width && $point['y'] >= 0 && $point['y'] <= $height, 'Control points must be inside the original image.');
            $this->position([$point['lng'], $point['lat']]);
            $row = [$point['x'] / $width, $point['y'] / $height, 1.0];
            for ($i = 0; $i < 3; $i++) {
                $longitude[$i] += $row[$i] * $point['lng'];
                $latitude[$i] += $row[$i] * $point['lat'];
                for ($j = 0; $j < 3; $j++) {
                    $matrix[$i][$j] += $row[$i] * $row[$j];
                }
            }
        }
        $transform = ['method' => 'affine_least_squares', 'crs' => 'EPSG:4326', 'width' => $width, 'height' => $height, 'longitude' => $this->solve($matrix, $longitude), 'latitude' => $this->solve($matrix, $latitude)];
        $residuals = [];
        foreach ($points as $point) {
            $residuals[] = $this->distance($this->project([$point['x'], $point['y']], $transform), [$point['lng'], $point['lat']]);
        }
        $transform['residuals_m'] = $residuals;
        $transform['rmse_m'] = sqrt(array_sum(array_map(fn (float $value): float => $value ** 2, $residuals)) / count($residuals));
        $transform['max_error_m'] = max($residuals);
        $transform['image_corners'] = array_map(fn (array $point): array => $this->project($point, $transform), [[0, 0], [$width, 0], [$width, $height], [0, $height]]);

        return $transform;
    }

    private function solve(array $matrix, array $values): array
    {
        for ($column = 0; $column < 3; $column++) {
            $pivot = $column;
            for ($row = $column + 1; $row < 3; $row++) {
                if (abs($matrix[$row][$column]) > abs($matrix[$pivot][$column])) {
                    $pivot = $row;
                }
            }
            $this->check(abs($matrix[$pivot][$column]) > 1e-10, 'Control points are collinear or too close together. Spread them across the image.');
            [$matrix[$column], $matrix[$pivot]] = [$matrix[$pivot], $matrix[$column]];
            [$values[$column], $values[$pivot]] = [$values[$pivot], $values[$column]];
            $divisor = $matrix[$column][$column];
            for ($j = $column; $j < 3; $j++) {
                $matrix[$column][$j] /= $divisor;
            }
            $values[$column] /= $divisor;
            for ($row = 0; $row < 3; $row++) {
                if ($row === $column) {
                    continue;
                }
                $factor = $matrix[$row][$column];
                for ($j = $column; $j < 3; $j++) {
                    $matrix[$row][$j] -= $factor * $matrix[$column][$j];
                }
                $values[$row] -= $factor * $values[$column];
            }
        }

        return $values;
    }

    public function project(array $point, array $transform): array
    {
        $x = $point[0] / $transform['width'];
        $y = $point[1] / $transform['height'];
        $result = [];
        foreach (['longitude', 'latitude'] as $axis) {
            $result[] = $transform[$axis][0] * $x + $transform[$axis][1] * $y + $transform[$axis][2];
        }
        $this->position($result);

        return $result;
    }

    public function convert(array $pixels, array $transform): array
    {
        $features = [];
        foreach (['main', 'benefiting'] as $layer) {
            foreach ($pixels[$layer] ?? [] as $path) {
                if (count($path) >= 2) {
                    $features[] = ['type' => 'Feature', 'properties' => ['layer' => $layer], 'geometry' => ['type' => 'LineString', 'coordinates' => array_map(fn (array $point): array => $this->project($point, $transform), $path)]];
                }
            }
        }
        $main = collect($features)->first(fn (array $feature): bool => $feature['properties']['layer'] === 'main');
        if ($main) {
            foreach (['origin' => $main['geometry']['coordinates'][0], 'destination' => $main['geometry']['coordinates'][array_key_last($main['geometry']['coordinates'])]] as $layer => $point) {
                $features[] = ['type' => 'Feature', 'properties' => ['layer' => $layer, 'label' => ucfirst($layer)], 'geometry' => ['type' => 'Point', 'coordinates' => $point]];
            }
        }

        return ['type' => 'FeatureCollection', 'features' => $features];
    }

    public function validate(array $geometry, bool $forReview = false): array
    {
        $this->check(($geometry['type'] ?? null) === 'FeatureCollection' && is_array($geometry['features'] ?? null) && count($geometry['features']) <= 600, 'Supply a GeoJSON FeatureCollection with up to 600 features.');
        $clean = [];
        $vertexCount = 0;
        foreach ($geometry['features'] as $feature) {
            $this->check(is_array($feature) && ($feature['type'] ?? null) === 'Feature', 'Invalid GeoJSON feature.');
            $layer = $feature['properties']['layer'] ?? '';
            $type = $feature['geometry']['type'] ?? '';
            $coordinates = $feature['geometry']['coordinates'] ?? [];
            $this->check(in_array($layer, ['main', 'benefiting', 'origin', 'destination', 'landmark', 'boundary'], true), 'Unknown map layer.');
            if (in_array($layer, ['main', 'benefiting'], true)) {
                $this->check($type === 'LineString' && is_array($coordinates) && count($coordinates) >= 2, 'Road layers must be LineStrings with at least two vertices.');
                foreach ($coordinates as $position) {
                    $this->position($position);
                }
                $this->check(count(array_unique(array_map(fn (array $point): string => json_encode($point), $coordinates))) >= 2, 'A road segment must have distinct vertices.');
                $vertexCount += count($coordinates);
            } elseif ($layer === 'boundary') {
                $this->check($type === 'Polygon' && is_array($coordinates) && count($coordinates) >= 1 && count($coordinates) <= 20, 'Boundary layers must be verified GeoJSON polygons.');
                foreach ($coordinates as $ring) {
                    $this->check(is_array($ring) && count($ring) >= 4 && $ring[0] === $ring[array_key_last($ring)], 'Polygon rings must be closed.');
                    foreach ($ring as $position) {
                        $this->position($position);
                    }
                    $vertexCount += count($ring);
                }
            } else {
                $this->check($type === 'Point', 'Markers must be GeoJSON Points.');
                $this->position($coordinates);
                $vertexCount++;
            }
            $this->check($vertexCount <= 20000, 'The map exceeds the 20,000-vertex limit. Simplify it before saving.');
            $label = $feature['properties']['label'] ?? '';
            $this->check(is_string($label) && mb_strlen($label) <= 160, 'Marker labels must be at most 160 characters.');
            $clean[] = ['type' => 'Feature', 'properties' => ['layer' => $layer, 'label' => $label], 'geometry' => ['type' => $type, 'coordinates' => $coordinates]];
        }
        if ($forReview) {
            $main = array_values(array_filter($clean, fn (array $feature): bool => $feature['properties']['layer'] === 'main'));
            $this->check(count($main) === 1, 'Join the authorized main route into one continuous line before review. Keep benefiting roads separate.');
            foreach (['origin', 'destination'] as $layer) {
                $markers = array_values(array_filter($clean, fn (array $feature): bool => $feature['properties']['layer'] === $layer));
                $this->check(count($markers) === 1, 'Set exactly one origin and one destination.');
                $line = $main[0]['geometry']['coordinates'];
                $endpoint = $layer === 'origin' ? $line[0] : $line[array_key_last($line)];
                $this->check($this->distance($endpoint, $markers[0]['geometry']['coordinates']) <= 100, 'Origin and destination must align with the main route direction and endpoints (within 100 m).');
            }
        }

        return ['type' => 'FeatureCollection', 'features' => $clean];
    }

    private function position(mixed $position): void
    {
        $this->check(is_array($position) && count($position) === 2 && is_numeric($position[0]) && is_numeric($position[1]), 'Coordinates must be [longitude, latitude].');
        $this->check(is_finite((float) $position[0]) && is_finite((float) $position[1]) && abs($position[0]) <= 180 && abs($position[1]) <= 85, 'Coordinates must be valid WGS84 positions supported by the basemap.');
    }

    public function distance(array $a, array $b): float
    {
        $latitude = deg2rad(($a[1] + $b[1]) / 2);

        return hypot(($a[0] - $b[0]) * 111320 * cos($latitude), ($a[1] - $b[1]) * 111320);
    }

    private function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['geometry' => $message]);
        }
    }
}
