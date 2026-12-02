<?php

namespace App\Http\Controllers;

use App\Http\Resources\FranchiseApplicationResource;
use App\Models\FranchiseApplication;
use App\Services\ApplicationReviewWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ApplicationReviewController extends Controller
{
    public function update(Request $request, FranchiseApplication $application): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['recommendation', 'decision', 'route'])],
            'version' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'max:5000'],
            'outcome' => ['required_if:action,recommendation,decision', Rule::in(['approved', 'returned', 'disapproved'])],
            'target' => ['required_if:action,route', Rule::in(['evaluator', 'cooperative'])],
            'documents' => ['sometimes', 'array'], 'documents.*' => ['uuid', 'distinct'],
        ]);
        DB::transaction(function () use ($request, $application, $data): void {
            $record = FranchiseApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
            ApplicationReviewWorkflow::apply($request->user()->fresh(), $record, $data);
        });

        return response()->json(['application' => (new FranchiseApplicationResource($application->fresh()))->resolve($request), 'message' => 'Application review saved.']);
    }

    public function comply(Request $request, FranchiseApplication $application): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:0'], 'reason' => ['required', 'string', 'max:5000']]);
        DB::transaction(function () use ($request, $application, $data): void {
            $record = FranchiseApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
            ApplicationReviewWorkflow::apply($request->user()->fresh(), $record, [...$data, 'action' => 'compliance']);
        });

        return response()->json(['application' => (new FranchiseApplicationResource($application->fresh()))->resolve($request), 'message' => 'Compliance submitted for evaluation.']);
    }
}
