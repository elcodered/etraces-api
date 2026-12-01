<?php

namespace App\Console\Commands;

use App\Models\FranchiseDocument;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

#[Signature('franchise:prune-uploads')]
#[Description('Delete unsubmitted franchise document uploads older than two days')]
class PruneFranchiseUploads extends Command
{
    public function handle(): int
    {
        $removed = 0;
        FranchiseDocument::whereNull('franchise_application_id')->whereNull('draft_uuid')->where('created_at', '<', now()->subDays(2))->chunkById(100, function ($documents) use (&$removed): void {
            foreach ($documents as $document) {
                DB::transaction(function () use ($document, &$removed): void {
                    $staged = FranchiseDocument::whereKey($document->id)->whereNull('franchise_application_id')->whereNull('draft_uuid')->lockForUpdate()->first();
                    if ($staged && Storage::disk('local')->delete($staged->path)) {
                        $staged->delete();
                        $removed++;
                    }
                });
            }
        });
        $this->info('Removed '.$removed.' unsubmitted uploads.');

        return self::SUCCESS;
    }
}
