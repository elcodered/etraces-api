<?php

namespace App\Services;

use GdImage;

class RouteImagePreprocessor
{
    public function analyze(GdImage $source, array $proposal): array
    {
        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, 900 / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));
        $sample = imagecreatetruecolor($w, $h);
        imagefill($sample, 0, 0, imagecolorallocate($sample, 255, 255, 255));
        imagecopyresampled($sample, $source, 0, 0, 0, 0, $w, $h, $width, $height);
        try {
            $rows = [];
            $photoRows = [];
            for ($y = 0; $y < $h; $y++) {
                $row = '';
                for ($x = 0; $x < $w; $x++) {
                    $color = imagecolorat($sample, $x, $y);
                    $r = ($color >> 16) & 255;
                    $g = ($color >> 8) & 255;
                    $b = $color & 255;
                    $max = max($r, $g, $b);
                    $min = min($r, $g, $b);
                    if ($min >= 230 && $max - $min <= 25) {
                        $row .= 'W';
                    } elseif ($b >= 130 && $b > $r * 1.7 && $b > $g * 1.7) {
                        $row .= 'B';
                    } elseif ($r >= 150 && $r > $g * 1.9 && $r > $b * 1.9) {
                        $row .= 'R';
                    } else {
                        $row .= $max > 45 && $max - $min >= 12 ? 'P' : '.';
                    }
                }
                $rows[] = $row;
                if (substr_count($row, 'P') > $w * 0.3) {
                    $photoRows[] = $y;
                }
            }
            if (count($photoRows) > $h * 0.4) {
                $top = min($photoRows);
                $bottom = max($photoRows);
                $columns = [];
                for ($x = 0; $x < $w; $x++) {
                    $count = 0;
                    for ($y = $top; $y <= $bottom; $y++) {
                        $count += $rows[$y][$x] === 'P' ? 1 : 0;
                    }
                    if ($count > ($bottom - $top + 1) * 0.3) {
                        $columns[] = $x;
                    }
                }
                if (count($columns) > $w * 0.4) {
                    $left = min($columns);
                    $right = max($columns);
                    $proposal['crop'] = $this->rectangle($left, $top, $right + 1, $bottom + 1, $w, $h, $width, $height);
                    $proposal['crop_source'] = 'detected_map_content';
                }
            }
            $panels = [];
            foreach (['B', 'R', 'W'] as $kind) {
                foreach ($this->panels($rows, $w, $h, $kind) as $panel) {
                    $panels[] = [...$this->rectangle($panel['left'], $panel['top'], $panel['right'] + 1, $panel['bottom'] + 1, $w, $h, $width, $height), 'kind' => $kind === 'W' ? 'annotation' : 'description'];
                }
            }
            $proposal['exclusions'] = $panels;
            $proposal['enhance'] = true;
            $proposal['analysis_limit'] = 1400;
            $proposal['min_component_pixels'] = 16;
            $histograms = ['main' => [], 'benefiting' => []];
            for ($y = 0; $y < $h; $y++) {
                for ($x = 0; $x < $w; $x++) {
                    $originalX = $x * $width / $w;
                    $originalY = $y * $height / $h;
                    $crop = $proposal['crop'];
                    if ($originalX < $crop['x'] || $originalX >= $crop['x'] + $crop['width'] || $originalY < $crop['y'] || $originalY >= $crop['y'] + $crop['height']) {
                        continue;
                    }
                    $excluded = false;
                    foreach ($panels as $panel) {
                        if ($originalX >= $panel['x'] && $originalX <= $panel['x'] + $panel['width'] && $originalY >= $panel['y'] && $originalY <= $panel['y'] + $panel['height']) {
                            $excluded = true;
                            break;
                        }
                    }
                    if ($excluded) {
                        continue;
                    }
                    $rgb = imagecolorat($sample, $x, $y);
                    $r = ($rgb >> 16) & 255;
                    $g = ($rgb >> 8) & 255;
                    $b = $rgb & 255;
                    $layer = $b > $r + 12 && $b > $g + 8 ? 'main' : ($r > $b + 35 && $r > $g + 15 ? 'benefiting' : null);
                    if (! $layer) {
                        continue;
                    }
                    $key = intdiv($r, 16).':'.intdiv($g, 16).':'.intdiv($b, 16);
                    $bucket = $histograms[$layer][$key] ?? ['count' => 0, 'r' => 0, 'g' => 0, 'b' => 0];
                    $bucket['count']++;
                    $bucket['r'] += $r;
                    $bucket['g'] += $g;
                    $bucket['b'] += $b;
                    $histograms[$layer][$key] = $bucket;
                }
            }
            foreach ($histograms as $layer => $buckets) {
                usort($buckets, function (array $a, array $b): int {
                    $score = fn (array $bucket): float => $bucket['count'] * ((max($bucket['r'], $bucket['g'], $bucket['b']) - min($bucket['r'], $bucket['g'], $bucket['b'])) / $bucket['count'] / 255) ** 2;

                    return $score($b) <=> $score($a);
                });
                $best = $buckets[0] ?? null;
                $total = array_sum(array_column($buckets, 'count'));
                if ($best && $best['count'] >= 20 && $best['count'] >= $total * 0.015) {
                    $proposal[$layer] = [...($proposal[$layer] ?? []), 'target_rgb' => array_map(fn (string $channel): int => (int) round($best[$channel] / $best['count']), ['r', 'g', 'b']), 'color_distance' => 55, 'saturation_min' => 0.1, 'value_min' => 0.15];
                }
            }

            return $proposal;
        } finally {
            unset($sample);
        }
    }

    private function rectangle(int $left, int $top, int $right, int $bottom, int $w, int $h, int $width, int $height): array
    {
        $x = max(0, (int) floor($left * $width / $w));
        $y = max(0, (int) floor($top * $height / $h));

        return ['x' => $x, 'y' => $y, 'width' => min($width - $x, (int) ceil(($right - $left) * $width / $w)), 'height' => min($height - $y, (int) ceil(($bottom - $top) * $height / $h))];
    }

    private function panels(array $rows, int $width, int $height, string $kind): array
    {
        $groups = [];
        $minimum = max(25, (int) ($width * 0.13));
        $gap = max(3, (int) ($width * 0.008));
        for ($y = 0; $y < $height; $y += 2) {
            $start = null;
            $last = 0;
            $runs = [];
            for ($x = 0; $x <= $width + $gap; $x++) {
                if ($x < $width && $rows[$y][$x] === $kind) {
                    $start ??= $x;
                    $last = $x;
                } elseif ($start !== null && $x - $last > $gap) {
                    if ($last - $start >= $minimum) {
                        $runs[] = [$start, $last];
                    }
                    $start = null;
                }
            }
            foreach ($runs as [$left, $right]) {
                $match = null;
                foreach ($groups as $index => $group) {
                    $overlap = min($right, $group['right']) - max($left, $group['left']);
                    if ($y - $group['bottom'] <= 8 && $overlap >= min($right - $left, $group['right'] - $group['left']) * 0.8) {
                        $match = $index;
                        break;
                    }
                }
                if ($match === null) {
                    $groups[] = ['left' => $left, 'right' => $right, 'top' => $y, 'bottom' => $y];
                } else {
                    $groups[$match]['left'] = min($groups[$match]['left'], $left);
                    $groups[$match]['right'] = max($groups[$match]['right'], $right);
                    $groups[$match]['bottom'] = $y;
                }
            }
        }
        $result = [];
        foreach ($groups as $group) {
            $w = $group['right'] - $group['left'] + 1;
            $h = $group['bottom'] - $group['top'] + 1;
            if ($h < max(12, $height * 0.022) || ($kind !== 'W' && ($h < max(20, $height * 0.04) || $w / $h > 8)) || ($kind === 'W' && $w * $h > $width * $height * 0.35)) {
                continue;
            }
            $filled = 0;
            for ($y = $group['top']; $y <= $group['bottom']; $y++) {
                $filled += substr_count(substr($rows[$y], $group['left'], $w), $kind);
            }
            if ($filled / ($w * $h) < 0.62) {
                continue;
            }
            $result[] = $group;
        }

        return $result;
    }
}
