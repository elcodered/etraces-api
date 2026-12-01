<?php

namespace App\Jobs;

use App\Models\GisRouteEvent;
use App\Models\GisRouteRevision;
use App\Services\AutomaticRouteConverter;
use App\Services\PngRouteExtractor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ExtractGisRoute implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public function __construct(public int $revisionId, public bool $automatic = false)
    {
        $this->onQueue('gis');
    }

    public function handle(PngRouteExtractor $extractor): void
    {
        $revision = GisRouteRevision::findOrFail($this->revisionId);
        if ($revision->status !== 'processing') {
            return;
        }
        try {
            $result = $this->automatic
                ? app(AutomaticRouteConverter::class)->convert($revision, $extractor)
                : ['pixel_paths' => $extractor->extract(Storage::disk('local')->path($revision->original_path), $revision->settings ?? []), 'processing_error' => null];
            DB::transaction(function () use ($result): void {
                $revision = GisRouteRevision::lockForUpdate()->findOrFail($this->revisionId);
                if ($revision->status !== 'processing') {
                    return;
                }
                $revision->update([...$result, 'status' => 'draft']);
                GisRouteEvent::create(['gis_route_map_id' => $revision->gis_route_map_id, 'gis_route_revision_id' => $revision->id, 'actor_id' => $revision->updated_by, 'action' => $this->automatic ? 'automatic_conversion' : 'extracted', 'notes' => $this->automatic ? 'Image-space preview prepared automatically. No geographic coordinates were guessed. Visual confirmation and approval are required.' : 'Pixel paths only. Geographic alignment and administrator review are required.']);
            });
        } catch (Throwable $error) {
            $this->failed($error);
        }
    }

    public function failed(?Throwable $exception): void
    {
        DB::transaction(function () use ($exception): void {
            $revision = GisRouteRevision::lockForUpdate()->find($this->revisionId);
            if ($revision && $revision->status === 'processing') {
                $message = $exception !== null && get_class($exception) === \RuntimeException::class ? $exception->getMessage() : 'Map conversion could not finish. Please try again or upload a clearer PNG export.';
                $revision->update(['status' => 'draft', 'processing_error' => mb_substr($message, 0, 1000)]);
                GisRouteEvent::create(['gis_route_map_id' => $revision->gis_route_map_id, 'gis_route_revision_id' => $revision->id, 'actor_id' => null, 'action' => 'extraction_failed', 'notes' => $revision->processing_error]);
            }
        });
    }
}
