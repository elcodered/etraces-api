<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class RoutePlanningGeometry
{
    public function validate(array $routes): array
    {
        $this->check(count($routes) <= 100, 'A scenario supports up to 100 routes.');
        $clean = [];
        $ids = [];
        $vertices = 0;
        $positions = [];
        foreach ($routes as $route) {
            $this->check(is_array($route), 'Each route must be an object.');
            $id = $route['id'] ?? '';
            $name = $route['name'] ?? '';
            $kind = $route['kind'] ?? '';
            $color = $route['color'] ?? ($kind === 'existing' ? '#1976d2' : '#8757d6');
            $this->check(is_string($id) && preg_match('/^[A-Za-z0-9_.:-]{1,80}$/D', $id) === 1 && ! isset($ids[$id]), 'Each route needs a unique ID.');
            $this->check(is_string($name) && trim($name) !== '' && mb_strlen($name) <= 160, 'Each route needs a name of up to 160 characters.');
            $this->check(in_array($kind, ['existing', 'proposed'], true), 'Choose existing or proposed for each route.');
            $this->check(is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/D', $color) === 1, 'Route colors must be six-digit hex colors.');
            $this->check(is_bool($route['visible'] ?? true), 'Route visibility must be true or false.');
            $this->check(is_string($route['source'] ?? '') && mb_strlen($route['source'] ?? '') <= 250, 'The route source must be at most 250 characters.');
            $lines = $route['lines'] ?? null;
            $this->check(is_array($lines) && count($lines) >= 1 && count($lines) <= 300, 'Each route needs 1–300 line parts.');
            $parts = [];
            foreach ($lines as $line) {
                $this->check(is_array($line) && count($line) >= 2, 'Each line needs at least two coordinates.');
                $part = [];
                foreach ($line as $point) {
                    $this->check(is_array($point) && count($point) === 2 && is_numeric($point[0]) && is_numeric($point[1]), 'Route coordinates must be [longitude, latitude].');
                    $point = [(float) $point[0], (float) $point[1]];
                    $this->check(is_finite($point[0]) && is_finite($point[1]) && abs($point[0]) <= 180 && abs($point[1]) <= 85, 'Routes must use WGS84 coordinates within the basemap coverage.');
                    $vertices++;
                    $this->check($vertices <= 10000, 'Simplify the scenario to at most 10,000 input vertices.');
                    if (! $part || $point !== $part[array_key_last($part)]) {
                        $part[] = $point;
                        $positions[] = $point;
                    }
                }
                $this->check(count($part) >= 2, 'A route line cannot consist of one repeated point.');
                $parts[] = $part;
            }
            $ids[$id] = true;
            $clean[] = ['id' => $id, 'name' => trim($name), 'kind' => $kind, 'color' => strtolower($color), 'visible' => $route['visible'] ?? true, 'source' => $route['source'] ?? '', 'lines' => $parts];
        }
        if ($positions) {
            $lng = array_column($positions, 0);
            $lat = array_column($positions, 1);
            $this->check(max($lng) - min($lng) <= 2 && max($lat) - min($lat) <= 2, 'Use routes within one local planning area (at most two degrees across).');
        }

        return $clean;
    }

    public function compare(array $routes, float $tolerance): array
    {
        $routes = $this->validate($routes);
        $this->check($tolerance >= 1 && $tolerance <= 30, 'The comparison tolerance must be 1–30 metres.');
        $visible = array_values(array_filter($routes, fn (array $route): bool => $route['visible']));
        $positions = array_merge([], ...array_map(fn (array $route): array => array_merge(...$route['lines']), $visible));
        $center = $positions ? [array_sum(array_column($positions, 0)) / count($positions), array_sum(array_column($positions, 1)) / count($positions)] : [0.0, 0.0];
        $xScale = 111320 * cos(deg2rad($center[1]));
        $project = fn (array $point): array => [($point[0] - $center[0]) * $xScale, ($point[1] - $center[1]) * 111320];
        $unproject = fn (array $point): array => [$point[0] / $xScale + $center[0], $point[1] / 111320 + $center[1]];
        $segments = [];
        $lengths = [];
        foreach ($visible as $route) {
            $seen = [];
            $lengths[$route['id']] = 0.0;
            foreach ($route['lines'] as $line) {
                for ($i = 1; $i < count($line); $i++) {
                    $a = $project($line[$i - 1]);
                    $b = $project($line[$i]);
                    $keys = [sprintf('%.4f,%.4f', ...$a), sprintf('%.4f,%.4f', ...$b)];
                    sort($keys);
                    $key = implode(':', $keys);
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $length = hypot($b[0] - $a[0], $b[1] - $a[1]);
                    if ($length < 0.01) {
                        continue;
                    }
                    $lengths[$route['id']] += $length;
                    $parts = (int) ceil($length / 100);
                    $this->check(count($segments) + $parts <= 12000, 'This scenario is too large for an interactive comparison. Split it into smaller areas.');
                    for ($part = 0; $part < $parts; $part++) {
                        $start = [$a[0] + ($b[0] - $a[0]) * $part / $parts, $a[1] + ($b[1] - $a[1]) * $part / $parts];
                        $end = [$a[0] + ($b[0] - $a[0]) * ($part + 1) / $parts, $a[1] + ($b[1] - $a[1]) * ($part + 1) / $parts];
                        $segments[] = ['route' => $route['id'], 'a' => $start, 'b' => $end, 'length' => $length / $parts];
                    }
                }
            }
        }
        $grid = [];
        foreach ($segments as $index => $segment) {
            foreach ($this->cells($segment, $tolerance) as $cell) {
                $grid[$cell][] = $index;
            }
        }
        $lookup = array_column($visible, null, 'id');
        $features = [];
        $pairs = [];
        $sharedLength = 0.0;
        $maxCount = 0;
        $comparisons = 0;
        foreach ($segments as $index => $segment) {
            $candidates = [];
            foreach ($this->cells($segment, $tolerance) as $cell) {
                foreach ($grid[$cell] as $candidate) {
                    $candidates[$candidate] = true;
                }
            }
            $intervals = [];
            $cuts = [0.0, 1.0];
            foreach ($candidates as $candidate => $unused) {
                $other = $segments[$candidate];
                if ($other['route'] === $segment['route']) {
                    continue;
                }
                $comparisons++;
                $this->check($comparisons <= 2000000, 'Too many nearby segments. Compare fewer routes at a time.');
                $interval = $this->overlap($segment, $other, $tolerance);
                if ($interval) {
                    $intervals[] = ['start' => $interval[0], 'end' => $interval[1], 'route' => $other['route']];
                    $cuts[] = $interval[0];
                    $cuts[] = $interval[1];
                }
            }
            sort($cuts, SORT_NUMERIC);
            $cuts = array_values(array_unique(array_map(fn (float $value): string => sprintf('%.8f', $value), $cuts)));
            for ($cut = 1; $cut < count($cuts); $cut++) {
                $start = (float) $cuts[$cut - 1];
                $end = (float) $cuts[$cut];
                $mid = ($start + $end) / 2;
                $distance = ($end - $start) * $segment['length'];
                if ($distance < 0.05) {
                    continue;
                }
                $members = [$segment['route'] => true];
                foreach ($intervals as $interval) {
                    if ($mid >= $interval['start'] && $mid <= $interval['end']) {
                        $members[$interval['route']] = true;
                    }
                }
                if (count($members) < 2) {
                    continue;
                }
                $ids = array_map('strval', array_keys($members));
                sort($ids, SORT_STRING);
                foreach ($ids as $otherId) {
                    if (strcmp($segment['route'], $otherId) < 0) {
                        $key = $segment['route'].'|'.$otherId;
                        $pairs[$key] ??= ['route_ids' => [$segment['route'], $otherId], 'length_m' => 0.0];
                        $pairs[$key]['length_m'] += $distance;
                    }
                }
                if ($ids[0] !== $segment['route']) {
                    continue;
                }
                $point = fn (float $fraction): array => $unproject([$segment['a'][0] + ($segment['b'][0] - $segment['a'][0]) * $fraction, $segment['a'][1] + ($segment['b'][1] - $segment['a'][1]) * $fraction]);
                $existing = count(array_filter($ids, fn (string $id): bool => $lookup[$id]['kind'] === 'existing'));
                $features[] = ['type' => 'Feature', 'properties' => ['route_count' => count($ids), 'route_ids' => $ids, 'existing_count' => $existing, 'proposed_count' => count($ids) - $existing, 'length_m' => round($distance, 2)], 'geometry' => ['type' => 'LineString', 'coordinates' => [$point($start), $point($end)]]];
                $this->check(count($features) <= 6000, 'Too many shared sections to display. Compare a smaller scenario.');
                $sharedLength += $distance;
                $maxCount = max($maxCount, count($ids));
            }
        }
        $pairResults = array_map(function (array $pair) use ($lookup, $lengths): array {
            return [...$pair, 'length_m' => round($pair['length_m'], 2), 'route_names' => array_map(fn (string $id): string => $lookup[$id]['name'], $pair['route_ids']), 'overlap_percent' => array_map(fn (string $id): float => $lengths[$id] > 0 ? round(min(100, 100 * $pair['length_m'] / $lengths[$id]), 1) : 0.0, $pair['route_ids'])];
        }, array_values($pairs));
        usort($pairResults, fn (array $a, array $b): int => $b['length_m'] <=> $a['length_m']);

        return ['summary' => ['total_routes' => count($routes), 'existing_routes' => count(array_filter($routes, fn (array $route): bool => $route['kind'] === 'existing')), 'proposed_routes' => count(array_filter($routes, fn (array $route): bool => $route['kind'] === 'proposed')), 'compared_routes' => count($visible), 'shared_length_m' => round($sharedLength, 2), 'max_routes_on_shared_section' => $maxCount, 'tolerance_m' => $tolerance], 'route_lengths_m' => array_map(fn (float $length): float => round($length, 2), $lengths), 'pairs' => $pairResults, 'corridors' => ['type' => 'FeatureCollection', 'features' => $features]];
    }

    private function cells(array $segment, float $padding): array
    {
        $cells = [];
        for ($x = (int) floor((min($segment['a'][0], $segment['b'][0]) - $padding) / 100); $x <= (int) floor((max($segment['a'][0], $segment['b'][0]) + $padding) / 100); $x++) {
            for ($y = (int) floor((min($segment['a'][1], $segment['b'][1]) - $padding) / 100); $y <= (int) floor((max($segment['a'][1], $segment['b'][1]) + $padding) / 100); $y++) {
                $cells[] = $x.':'.$y;
            }
        }

        return $cells;
    }

    private function overlap(array $a, array $b, float $tolerance): ?array
    {
        $ux = ($a['b'][0] - $a['a'][0]) / $a['length'];
        $uy = ($a['b'][1] - $a['a'][1]) / $a['length'];
        $vx = ($b['b'][0] - $b['a'][0]) / $b['length'];
        $vy = ($b['b'][1] - $b['a'][1]) / $b['length'];
        if (abs($ux * $vx + $uy * $vy) < cos(deg2rad(8))) {
            return null;
        }
        $project = fn (array $point): float => ($point[0] - $a['a'][0]) * $ux + ($point[1] - $a['a'][1]) * $uy;
        $t0 = $project($b['a']);
        $t1 = $project($b['b']);
        $start = max(0, min($t0, $t1));
        $end = min($a['length'], max($t0, $t1));
        if ($end - $start < 0.05) {
            return null;
        }
        foreach ([$start, $end] as $position) {
            $fraction = ($position - $t0) / ($t1 - $t0);
            $otherPoint = [$b['a'][0] + ($b['b'][0] - $b['a'][0]) * $fraction, $b['a'][1] + ($b['b'][1] - $b['a'][1]) * $fraction];
            $point = [$a['a'][0] + $ux * $position, $a['a'][1] + $uy * $position];
            if (hypot($otherPoint[0] - $point[0], $otherPoint[1] - $point[1]) > $tolerance) {
                return null;
            }
        }

        return [$start / $a['length'], $end / $a['length']];
    }

    private function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['routes' => $message]);
        }
    }
}
