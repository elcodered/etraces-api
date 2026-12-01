<?php

namespace App\Services;

use RuntimeException;

class PngRouteExtractor
{
    public function suggestCrop(\GdImage $source): array
    {
        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, 800 / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));
        $sample = imagecreatetruecolor($w, $h);
        imagefill($sample, 0, 0, imagecolorallocate($sample, 255, 255, 255));
        imagecopyresampled($sample, $source, 0, 0, 0, 0, $w, $h, $width, $height);
        $dark = function (int $x, int $y) use ($sample): bool {
            $rgb = imagecolorat($sample, $x, $y);

            return max(($rgb >> 16) & 255, ($rgb >> 8) & 255, $rgb & 255) < 150;
        };
        $rows = [];
        for ($y = 0; $y < $h; $y++) {
            $start = 0;
            for ($x = 0; $x <= $w; $x++) {
                if ($x < $w && $dark($x, $y)) {
                    continue;
                }
                if ($x - $start >= $w * 0.4) {
                    $rows[] = [$start, $x - 1, $y];
                }
                $start = $x + 1;
            }
        }
        $best = null;
        $bestArea = 0;
        foreach ($rows as [$left, $right, $top]) {
            foreach ($rows as [$left2, $right2, $bottom]) {
                if ($bottom - $top < $h * 0.25 || abs($left - $left2) > 3 || abs($right - $right2) > 3) {
                    continue;
                }
                $area = ($right - $left) * ($bottom - $top);
                if ($area <= $bestArea) {
                    continue;
                }
                $sides = 0;
                for ($y = $top; $y <= $bottom; $y++) {
                    $sides += ($dark($left, $y) ? 1 : 0) + ($dark($right, $y) ? 1 : 0);
                }
                if ($sides / (2 * ($bottom - $top + 1)) >= 0.7) {
                    $best = ['x' => (int) floor($left / $scale), 'y' => (int) floor($top / $scale), 'width' => (int) floor(($right - $left + 1) / $scale), 'height' => (int) floor(($bottom - $top + 1) / $scale)];
                    $bestArea = $area;
                }
            }
        }
        unset($sample);
        if ($best) {
            $best['width'] = min($best['width'], $width - $best['x']);
            $best['height'] = min($best['height'], $height - $best['y']);
        }

        return ['crop' => $best ?? ['x' => 0, 'y' => 0, 'width' => $width, 'height' => $height], 'crop_confirmed' => false, 'crop_source' => $best ? 'detected_frame' : 'manual_required'];
    }

    public function extract(string $path, array $settings): array
    {
        $source = @imagecreatefrompng($path);
        if (! $source) {
            throw new RuntimeException('The PNG could not be decoded. Upload an intact PNG export.');
        }
        try {
            $width = imagesx($source);
            $height = imagesy($source);
            $crop = $settings['crop'] ?? ['x' => 0, 'y' => 0, 'width' => $width, 'height' => $height];
            if ($crop['x'] < 0 || $crop['y'] < 0 || $crop['width'] < 10 || $crop['height'] < 10 || $width < $crop['x'] + $crop['width'] || $height < $crop['y'] + $crop['height']) {
                throw new RuntimeException('The selected map crop must fit inside the original PNG.');
            }
            $limit = max(500, min(1500, (int) ($settings['analysis_limit'] ?? 1000)));
            $scale = min(1, $limit / max($crop['width'], $crop['height']));
            $w = max(1, (int) round($crop['width'] * $scale));
            $h = max(1, (int) round($crop['height'] * $scale));
            $image = imagecreatetruecolor($w, $h);
            $white = imagecolorallocate($image, 255, 255, 255);
            imagefill($image, 0, 0, $white);
            imagecopyresampled($image, $source, 0, 0, $crop['x'], $crop['y'], $w, $h, $crop['width'], $crop['height']);
            if ($settings['enhance'] ?? false) {
                imageconvolution($image, [[0, -1, 0], [-1, 8, -1], [0, -1, 0]], 4, 0);
                imagefilter($image, IMG_FILTER_CONTRAST, -10);
            }
            $blocked = [];
            foreach ($settings['exclusions'] ?? [] as $rectangle) {
                $left = max(0, (int) floor(($rectangle['x'] - $crop['x']) * $w / $crop['width']) - 1);
                $right = min($w - 1, (int) ceil(($rectangle['x'] + $rectangle['width'] - $crop['x']) * $w / $crop['width']) + 1);
                $top = max(0, (int) floor(($rectangle['y'] - $crop['y']) * $h / $crop['height']) - 1);
                $bottom = min($h - 1, (int) ceil(($rectangle['y'] + $rectangle['height'] - $crop['y']) * $h / $crop['height']) + 1);
                for ($y = $top; $y <= $bottom; $y++) {
                    $blocked[$y][] = [$left, $right];
                }
            }
            $masks = ['main' => [], 'benefiting' => []];
            for ($y = 1; $y < $h - 1; $y++) {
                for ($x = 1; $x < $w - 1; $x++) {
                    $excluded = false;
                    foreach ($blocked[$y] ?? [] as [$left, $right]) {
                        if ($x >= $left && $x <= $right) {
                            $excluded = true;
                            break;
                        }
                    }
                    if ($excluded) {
                        continue;
                    }
                    $rgb = imagecolorat($image, $x, $y);
                    [$hue, $saturation, $value] = $this->hsv(($rgb >> 16) & 255, ($rgb >> 8) & 255, $rgb & 255);
                    foreach (['main' => [185, 265], 'benefiting' => [345, 65]] as $layer => $range) {
                        $filter = $settings[$layer] ?? [];
                        $min = $filter['hue_min'] ?? $range[0];
                        $max = $filter['hue_max'] ?? $range[1];
                        $matchesHue = $min <= $max ? $hue >= $min && $hue <= $max : $hue >= $min || $hue <= $max;
                        $target = $filter['target_rgb'] ?? null;
                        $distance = $target ? sqrt(((($rgb >> 16) & 255) - $target[0]) ** 2 + (((($rgb >> 8) & 255) - $target[1]) ** 2) + (($rgb & 255) - $target[2]) ** 2) : 0;
                        if ($matchesHue && $distance <= ($filter['color_distance'] ?? 442) && $saturation >= ($filter['saturation_min'] ?? 0.45) && $value >= ($filter['value_min'] ?? 0.3)) {
                            $masks[$layer][$y * $w + $x] = true;
                        }
                    }
                }
            }
            unset($image);
            $result = ['main' => [], 'benefiting' => [], 'crop' => $crop, 'analysis_width' => $w, 'analysis_height' => $h];
            foreach ($masks as $layer => $mask) {
                if (count($mask) > 160000) {
                    throw new RuntimeException('Too many pixels match the color filter. Tighten the thresholds or crop before extracting again.');
                }
                if ($settings['enhance'] ?? false) {
                    $mask = $this->removeSpeckles($mask, $w, max(5, min(40, (int) ($settings['min_component_pixels'] ?? 10))));
                }
                $skeleton = $this->thin($mask, $w);
                foreach ($this->paths($skeleton, $w) as $path) {
                    if (count($path) < 5) {
                        continue;
                    }
                    $points = array_map(fn (int $key): array => [$crop['x'] + ($key % $w) * $crop['width'] / $w, $crop['y'] + intdiv($key, $w) * $crop['height'] / $h], $path);
                    $result[$layer][] = $this->simplify($points, max(1, 1 / $scale));
                    if (count($result[$layer]) >= 250) {
                        throw new RuntimeException('More than 250 segments detected. Exclude legends and labels using the map crop.');
                    }
                }
            }
            if (! count($result['main'])) {
                throw new RuntimeException('No blue route lines were found. Adjust the crop or blue hue and saturation thresholds, then try again.');
            }

            return $result;
        } finally {
            unset($source);
        }
    }

    private function removeSpeckles(array $pixels, int $width, int $minimum): array
    {
        $remaining = $pixels;
        $result = [];
        foreach ($pixels as $start => $unused) {
            if (! isset($remaining[$start])) {
                continue;
            }
            $queue = [$start];
            unset($remaining[$start]);
            for ($i = 0; $i < count($queue); $i++) {
                $key = $queue[$i];
                foreach ([-$width - 1, -$width, -$width + 1, -1, 1, $width - 1, $width, $width + 1] as $offset) {
                    $neighbor = $key + $offset;
                    if (isset($remaining[$neighbor])) {
                        unset($remaining[$neighbor]);
                        $queue[] = $neighbor;
                    }
                }
            }
            if (count($queue) >= $minimum) {
                foreach ($queue as $key) {
                    $result[$key] = true;
                }
            }
        }

        return $result;
    }

    private function hsv(int $r, int $g, int $b): array
    {
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $delta = $max - $min;
        if ($delta === 0) {
            return [0.0, 0.0, $max / 255];
        }
        $hue = $max === $r ? 60 * fmod(($g - $b) / $delta, 6) : ($max === $g ? 60 * (($b - $r) / $delta + 2) : 60 * (($r - $g) / $delta + 4));

        return [$hue < 0 ? $hue + 360 : $hue, $max > 0 ? $delta / $max : 0, $max / 255];
    }

    private function thin(array $pixels, int $width): array
    {
        $offsets = [-$width, -$width + 1, 1, $width + 1, $width, $width - 1, -1, -$width - 1];
        for ($iteration = 0; $iteration < 80; $iteration++) {
            $changed = false;
            for ($phase = 0; $phase < 2; $phase++) {
                $remove = [];
                foreach ($pixels as $key => $unused) {
                    $n = array_map(fn (int $offset): int => isset($pixels[$key + $offset]) ? 1 : 0, $offsets);
                    $count = array_sum($n);
                    if ($count < 2 || $count > 6) {
                        continue;
                    }
                    $transitions = 0;
                    for ($i = 0; $i < 8; $i++) {
                        if ($n[$i] === 0 && $n[($i + 1) % 8] === 1) {
                            $transitions++;
                        }
                    }
                    $a = $phase === 0 ? $n[0] * $n[2] * $n[4] : $n[0] * $n[2] * $n[6];
                    $b = $phase === 0 ? $n[2] * $n[4] * $n[6] : $n[0] * $n[4] * $n[6];
                    if ($transitions === 1 && $a === 0 && $b === 0) {
                        $remove[] = $key;
                    }
                }
                foreach ($remove as $key) {
                    unset($pixels[$key]);
                    $changed = true;
                }
            }
            if (! $changed) {
                return $pixels;
            }
        }
        throw new RuntimeException('Route lines are too thick to extract reliably. Tighten the color filter or use a clearer PNG.');
    }

    private function paths(array $pixels, int $width): array
    {
        $adjacency = [];
        foreach ($pixels as $key => $unused) {
            $neighbors = [];
            foreach ([[-1, -1], [0, -1], [1, -1], [-1, 0], [1, 0], [-1, 1], [0, 1], [1, 1]] as [$dx, $dy]) {
                $next = $key + $dy * $width + $dx;
                if (! isset($pixels[$next])) {
                    continue;
                }
                if ($dx !== 0 && $dy !== 0 && (isset($pixels[$key + $dx]) || isset($pixels[$key + $dy * $width]))) {
                    continue;
                }
                $neighbors[] = $next;
            }
            $adjacency[$key] = $neighbors;
        }
        $starts = array_keys(array_filter($adjacency, fn (array $neighbors): bool => count($neighbors) !== 2));
        $starts = array_merge($starts, array_keys($adjacency));
        $visited = [];
        $paths = [];
        foreach ($starts as $start) {
            foreach ($adjacency[$start] as $next) {
                $edge = min($start, $next).':'.max($start, $next);
                if (isset($visited[$edge])) {
                    continue;
                }
                $path = [$start];
                $previous = $start;
                while (true) {
                    $visited[min($previous, $next).':'.max($previous, $next)] = true;
                    $path[] = $next;
                    if (count($adjacency[$next]) !== 2 || $next === $start) {
                        break;
                    }
                    $following = $adjacency[$next][0] === $previous ? $adjacency[$next][1] : $adjacency[$next][0];
                    $previous = $next;
                    $next = $following;
                }
                $paths[] = $path;
            }
        }

        return $paths;
    }

    private function simplify(array $points, float $epsilon): array
    {
        $last = count($points) - 1;
        if ($last < 2) {
            return $points;
        }
        $a = $points[0];
        $b = $points[$last];
        $length = hypot($b[0] - $a[0], $b[1] - $a[1]);
        $max = 0;
        $index = 0;
        for ($i = 1; $i < $last; $i++) {
            $distance = $length > 0 ? abs(($b[1] - $a[1]) * $points[$i][0] - ($b[0] - $a[0]) * $points[$i][1] + $b[0] * $a[1] - $b[1] * $a[0]) / $length : hypot($points[$i][0] - $a[0], $points[$i][1] - $a[1]);
            if ($distance > $max) {
                $max = $distance;
                $index = $i;
            }
        }
        if ($max <= $epsilon) {
            return [$a, $b];
        }
        $left = $this->simplify(array_slice($points, 0, $index + 1), $epsilon);
        array_pop($left);

        return array_merge($left, $this->simplify(array_slice($points, $index), $epsilon));
    }
}
