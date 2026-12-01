<?php

namespace App\Http\Controllers;

use App\Http\Resources\FranchiseApplicationResource;
use App\Models\FranchiseApplication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class SpecialPermitCompletionController extends Controller
{
    public function upload(Request $request, string $reference, string $type): JsonResponse
    {
        abort_unless(in_array($type, ['receipt', 'permit'], true), 404);
        $application = FranchiseApplication::where('reference', $reference)->where('application_type', 'special_permit')->firstOrFail();
        if ($type === 'receipt') {
            abort_unless($request->user()->hasAccessRole('client') && $application->user_id === $request->user()->id, 403);
        } else {
            abort_unless($request->user()->hasAccessRole('admin'), 403);
        }
        $request->validate(['file' => ['required', 'file', $type === 'receipt' ? 'mimes:pdf,jpg,jpeg,png' : 'mimes:pdf', 'max:5120']]);
        $path = null;
        try {
            DB::transaction(function () use ($request, $application, $type, &$path): void {
                $record = FranchiseApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
                abort_if(in_array($record->status, ['revision', 'rejected'], true), 422, 'Resume the application review before uploading.');
                abort_unless($type === 'receipt' ? $record->processing_stage === 'awaiting_receipt' : in_array($record->processing_stage, ['verified', 'completed'], true), 422, $type === 'receipt' ? 'The payment receipt can be uploaded only at the receipt step.' : 'Verify the receipt before uploading the issued Special Permit.');
                $file = $request->file('file');
                $path = $file->store('special-permit-completion/'.$record->id, 'local');
                abort_unless($path, 500, 'Unable to store the document.');
                DB::table('special_permit_completion_files')->insert([
                    'franchise_application_id' => $record->id, 'type' => $type, 'path' => $path,
                    'original_name' => basename($file->getClientOriginalName()), 'mime_type' => $file->getMimeType(),
                    'uploaded_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $record->events()->create(['actor_id' => $request->user()->id, 'action' => $type === 'receipt' ? 'Fare Matrix payment receipt uploaded' : 'Issued Special Permit uploaded']);
            });
        } catch (Throwable $exception) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }

        return response()->json(['message' => $type === 'receipt' ? 'Payment receipt uploaded for administrator verification.' : 'Issued Special Permit uploaded.', 'application' => (new FranchiseApplicationResource($application->fresh()))->resolve($request)], 201);
    }

    public function document(Request $request, string $reference, int $file): StreamedResponse
    {
        $application = FranchiseApplication::where('reference', $reference)->where('application_type', 'special_permit')->firstOrFail();
        $admin = $request->user()->hasAccessRole('admin');
        abort_unless($admin || ($request->user()->hasAccessRole('client') && $application->user_id === $request->user()->id), 403);
        $document = DB::table('special_permit_completion_files')->where('id', $file)->where('franchise_application_id', $application->id)->first();
        abort_unless($document, 404);
        abort_if($document->type === 'permit' && ! $admin && ($application->processing_stage !== 'completed' || $application->status !== 'approved'), 403, 'The Special Permit is not ready for download.');
        abort_unless(Storage::disk('local')->exists($document->path), 404);

        return Storage::disk('local')->response($document->path, $document->original_name, [
            'Content-Type' => $document->mime_type, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ], $document->type === 'permit' && ! $admin ? 'attachment' : 'inline');
    }
}
