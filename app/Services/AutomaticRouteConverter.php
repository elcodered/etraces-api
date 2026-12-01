<?php

namespace App\Services;

use App\Models\GisRouteRevision;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class AutomaticRouteConverter
{
    public function convert(GisRouteRevision $revision, PngRouteExtractor $extractor): array
    {
        $path = Storage::disk('local')->path($revision->original_path);
        $settings = $revision->settings ?? [];
        $source = @imagecreatefrompng($path);
        if (! $source) {
            throw new RuntimeException('This PNG could not be read. Please upload a fresh PNG export.');
        }
        try {
            $proposal = app(RouteImagePreprocessor::class)->analyze($source, $extractor->suggestCrop($source));
            $settings = [...$settings, ...$proposal, 'conversion_mode' => 'automatic'];
            $crop = $settings['crop'];
            $scale = min(1, 1400 / max($crop['width'], $crop['height']));
            $w = max(1, (int) round($crop['width'] * $scale));
            $h = max(1, (int) round($crop['height'] * $scale));
            $preview = imagecreatetruecolor($w, $h);
            imagefill($preview, 0, 0, imagecolorallocate($preview, 255, 255, 255));
            imagecopyresampled($preview, $source, 0, 0, $crop['x'], $crop['y'], $w, $h, $crop['width'], $crop['height']);
            $previewPath = 'gis/previews/'.Str::uuid().'.png';
            ob_start();
            imagepng($preview, null, 7);
            $bytes = ob_get_clean();
            unset($preview);
            if (! Storage::disk('local')->put($previewPath, $bytes)) {
                throw new RuntimeException('The preview could not be saved. Please try the upload again.');
            }
        } finally {
            unset($source);
        }

        $pixels = ['main' => [], 'benefiting' => [], 'crop' => $crop];
        $error = null;
        $attempts = [
            [],
            ['main' => [...($settings['main'] ?? []), 'hue_min' => 170, 'hue_max' => 280, 'saturation_min' => 0.12, 'value_min' => 0.15]],
            ['enhance' => false, 'main' => [...($settings['main'] ?? []), 'hue_min' => 170, 'hue_max' => 280, 'saturation_min' => 0.1, 'value_min' => 0.12]],
        ];
        $attemptCount = 0;
        $attemptErrors = [];
        foreach ($attempts as $adjustment) {
            $attemptCount++;
            try {
                $pixels = $extractor->extract($path, [...$settings, ...$adjustment]);
                $settings = [...$settings, ...$adjustment];
                $error = null;
                break;
            } catch (RuntimeException $exception) {
                $error = $exception->getMessage();
                $attemptErrors[] = $error;
            }
        }
        $warnings = [];
        if (! in_array($settings['crop_source'], ['detected_frame', 'detected_map_content'], true)) {
            $warnings[] = 'No clear map frame was found. Check that legend samples were not traced as routes.';
        }
        if (count($pixels['main']) > 1) {
            $warnings[] = 'Several separate blue lines were found. They are kept separate; check which parts belong to the authorized route.';
        }
        if ($error) {
            $warnings[] = 'Automatic cleanup and color recovery could not isolate a reliable route. Your original PNG is preserved.';
        }
        $pixels['preview_path'] = $previewPath;
        $pixels['preview_width'] = $w;
        $pixels['preview_height'] = $h;
        $settings['automation'] = ['enhancement' => ['applied' => true, 'panels_excluded' => count($settings['exclusions'] ?? []), 'attempts' => $attemptCount, 'attempt_errors' => $attemptErrors, 'operations' => ['annotation masking', 'color sampling', 'edge sharpening', 'contrast adjustment', 'speckle removal']], 'state' => $error ? 'needs_attention' : 'ready', 'mode' => 'image', 'main_segments' => count($pixels['main']), 'benefiting_segments' => count($pixels['benefiting']), 'warnings' => $warnings, 'location_message' => 'The routes follow the uploaded map image. Geographic coordinates have not been inferred from the PNG.'];

        return ['pixel_paths' => $pixels, 'settings' => $settings, 'processing_error' => $error ? 'Automatic enhancement finished, but the route still needs attention. The original map has been kept intact.' : null];
    }

    public function assertReady(GisRouteRevision $revision): void
    {
        $pixels = $revision->pixel_paths ?? [];
        abort_unless(($revision->settings['automation']['state'] ?? null) === 'ready' && count($pixels['main'] ?? []) > 0, 422, 'Automatic tracing has not produced a route yet. Please upload a clearer map or retry conversion.');
        abort_unless(! empty($pixels['preview_path']) && Storage::disk('local')->exists($pixels['preview_path']), 422, 'The generated preview is missing. Please rebuild the map.');
        abort_unless($revision->alignment_verified, 422, 'Check the preview and confirm that the highlighted routes match the uploaded map.');
        $count = 0;
        foreach (['main', 'benefiting'] as $layer) {
            foreach ($pixels[$layer] ?? [] as $line) {
                abort_unless(is_array($line) && count($line) >= 2, 422, 'A traced route segment is invalid. Rebuild this map.');
                foreach ($line as $point) {
                    abort_unless(is_array($point) && count($point) === 2 && is_numeric($point[0]) && is_numeric($point[1]) && is_finite((float) $point[0]) && is_finite((float) $point[1]) && $point[0] >= 0 && $point[0] <= $revision->image_width && $point[1] >= 0 && $point[1] <= $revision->image_height, 422, 'A traced point is outside the uploaded image. Rebuild this map.');
                    $count++;
                }
            }
        }
        abort_if($count > 20000, 422, 'Too many traced vertices. Use a clearer, simpler route map.');
    }

    public function visualization(GisRouteRevision $revision, string $imageUrl): array
    {
        $pixels = $revision->pixel_paths;

        return ['mode' => 'image', 'image_url' => $imageUrl, 'crop' => $pixels['crop'], 'main' => $pixels['main'] ?? [], 'benefiting' => $pixels['benefiting'] ?? [], 'reverse_direction' => (bool) ($revision->settings['reverse_direction'] ?? false), 'location_message' => 'Image map view · geographic alignment is not established'];
    }
}
