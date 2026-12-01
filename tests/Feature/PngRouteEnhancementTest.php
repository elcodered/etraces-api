<?php

namespace Tests\Feature;

use App\Models\GisRouteRevision;
use App\Services\AutomaticRouteConverter;
use App\Services\PngRouteExtractor;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PngRouteEnhancementTest extends TestCase
{
    public function test_satellite_map_panels_and_legend_samples_are_not_traced_as_roads(): void
    {
        Storage::fake('local');
        $image = imagecreatetruecolor(900, 1200);
        $white = imagecolorallocate($image, 255, 255, 255);
        $blue = imagecolorallocate($image, 20, 0, 255);
        $red = imagecolorallocate($image, 255, 0, 0);
        imagefill($image, 0, 0, $white);
        imagerectangle($image, 20, 20, 880, 1180, imagecolorallocate($image, 0, 0, 0));
        imagefilledrectangle($image, 45, 60, 855, 1100, imagecolorallocate($image, 76, 108, 91));
        imagefilledrectangle($image, 60, 80, 140, 1080, imagecolorallocate($image, 24, 41, 54));
        for ($x = 170; $x < 850; $x += 40) {
            for ($y = 70; $y < 1100; $y += 40) {
                imagefilledrectangle($image, $x, $y, $x + 6, $y + 6, imagecolorallocate($image, 65, 105, 145));
            }
        }
        imagesetthickness($image, 9);
        imageline($image, 180, 180, 360, 180, $blue);
        imageline($image, 360, 180, 360, 920, $blue);
        imageline($image, 360, 920, 650, 920, $blue);
        imageline($image, 170, 190, 345, 190, $red);
        imageline($image, 345, 190, 345, 935, $red);
        imageline($image, 345, 935, 650, 935, $red);
        imagefilledrectangle($image, 520, 100, 830, 460, $blue);
        imagefilledrectangle($image, 520, 480, 830, 700, $red);
        for ($y = 110; $y < 450; $y += 20) {
            imagestring($image, 3, 530, $y, 'Route description with white text', $white);
        }
        for ($y = 490; $y < 690; $y += 20) {
            imagestring($image, 3, 530, $y, 'Return direction description', $white);
        }
        imagefilledrectangle($image, 500, 730, 830, 870, $white);
        imageline($image, 520, 775, 650, 775, $blue);
        imageline($image, 520, 820, 650, 820, $red);
        $path = 'satellite-with-panels.png';
        imagepng($image, Storage::disk('local')->path($path));
        unset($image);
        $revision = GisRouteRevision::factory()->make(['gis_route_map_id' => 1, 'original_path' => $path, 'image_width' => 900, 'image_height' => 1200]);
        $result = app(AutomaticRouteConverter::class)->convert($revision, app(PngRouteExtractor::class));
        $this->assertSame('ready', $result['settings']['automation']['state']);
        $this->assertNull($result['processing_error']);
        $this->assertGreaterThanOrEqual(3, $result['settings']['automation']['enhancement']['panels_excluded']);
        $target = $result['settings']['main']['target_rgb'];
        $this->assertLessThan(45, $target[0]);
        $this->assertLessThan(45, $target[1]);
        $this->assertGreaterThan(220, $target[2]);
        $main = array_merge(...$result['pixel_paths']['main']);
        $this->assertNotEmpty($main);
        $this->assertTrue(collect($main)->contains(fn (array $point): bool => abs($point[0] - 360) < 8 && $point[1] > 500));
        foreach (['main', 'benefiting'] as $layer) {
            foreach ($result['pixel_paths'][$layer] as $line) {
                foreach ($line as [$x, $y]) {
                    $this->assertFalse($x > 520 && $x < 830 && $y > 100 && $y < 700, 'A description panel was traced.');
                    $this->assertFalse($x > 500 && $x < 830 && $y > 730 && $y < 870, 'A legend sample was traced.');
                }
            }
        }
        $this->assertFileExists(Storage::disk('local')->path($result['pixel_paths']['preview_path']));
    }

    public function test_faded_route_colors_are_sampled_automatically_without_masking_the_white_map(): void
    {
        Storage::fake('local');
        $image = imagecreatetruecolor(300, 250);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagesetthickness($image, 3);
        $paleBlue = imagecolorallocate($image, 180, 200, 235);
        imageline($image, 40, 80, 180, 80, $paleBlue);
        imageline($image, 180, 80, 180, 210, $paleBlue);
        imagepng($image, Storage::disk('local')->path('faded.png'));
        unset($image);
        $revision = GisRouteRevision::factory()->make(['gis_route_map_id' => 1, 'original_path' => 'faded.png', 'image_width' => 300, 'image_height' => 250]);
        $result = app(AutomaticRouteConverter::class)->convert($revision, app(PngRouteExtractor::class));
        $this->assertSame('ready', $result['settings']['automation']['state']);
        $this->assertNotEmpty($result['pixel_paths']['main']);
        $this->assertTrue($result['settings']['automation']['enhancement']['applied']);
        $this->assertLessThanOrEqual(3, $result['settings']['automation']['enhancement']['attempts']);
    }
}
