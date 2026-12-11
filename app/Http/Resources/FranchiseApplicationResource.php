<?php

namespace App\Http\Resources;

use App\Models\FranchiseDocument;
use App\Services\ApplicationReviewWorkflow;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

class FranchiseApplicationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $unitNumbers = $this->units->values()->mapWithKeys(fn ($unit, int $index): array => [$unit->id => $index + 1]);
        $completion = null;
        if ($this->application_type === 'special_permit' && ($request->user()?->hasAccessRole('admin') || $request->user()?->id === $this->user_id)) {
            $files = DB::table('special_permit_completion_files')->where('franchise_application_id', $this->id)->latest('id')->get()->unique('type')->keyBy('type');
            $completion = ['message' => config('special_permit.completion_message'), 'receipt' => null, 'permit' => null];
            foreach (['receipt', 'permit'] as $type) {
                $file = $files->get($type);
                if ($file && ($type === 'receipt' || $request->user()->hasAccessRole('admin') || ($this->processing_stage === 'completed' && $this->status === 'approved'))) {
                    $completion[$type] = ['filename' => $file->original_name, 'url' => '/api/franchise/applications/'.$this->reference.'/completion-files/'.$file->id];
                }
            }
        }

        return [
            'id' => $this->id, 'reference' => $this->reference, 'user_id' => $this->user_id,
            'cooperative' => ['name' => $this->user?->cooperative_name, 'status' => $this->user?->status],
            'type' => match ($this->application_type) {
                'dropping_substitution' => 'Dropping and Substitution', 'renewal' => 'Renewal of Franchise', 'special_permit' => 'Special Permit', default => 'New Franchise'
            }, 'application_type' => $this->application_type, 'operation' => $this->operation, 'franchise_number' => $this->franchise_number, 'reason' => $this->reason, 'status' => $this->status,
            'completion' => $completion,
            'review_workflow' => ApplicationReviewWorkflow::state($this->resource),
            'processing' => in_array($this->application_type, ['new', 'special_permit'], true) ? [
                'stage' => $this->processing_stage,
                'cooperative' => $this->user?->cooperative_name,
                'evaluator' => $this->evaluator ? ['id' => $this->evaluator->id, 'name' => $this->evaluator->name] : null,
                'updated_at' => $this->processing_updated_at?->toIso8601String(),
                'history' => $this->events->whereNotNull('processing_stage')->sortBy('id')->map(fn ($event): array => [
                    'stage' => $event->processing_stage, 'actor' => $event->actor?->name ?? 'System', 'at' => $event->created_at->toIso8601String(),
                ])->values()->all(),
            ] : null,
            'route_code' => $this->special_permit_route_code ?? $this->route_code, 'route_name' => $this->route_name,
            'reason_label' => $this->application_type === 'special_permit' ? config('special_permit.reasons.'.$this->operation) : null,
            'authorized_units' => $this->authorized_units, 'unit_count' => $this->unit_count,
            'current_authorized_units' => $this->current_authorized_units,
            'review_notes' => $this->review_notes, 'created_at' => $this->created_at->toIso8601String(),
            'units' => $this->units->map(fn ($unit): array => ['id' => 'UNIT-'.$unit->id, 'mv' => $unit->mv, 'body' => $this->application_type === 'special_permit' ? null : $unit->body, 'plate' => $unit->plate, 'replacement' => $unit->replacement, 'route' => $this->special_permit_route_code ?? $this->route_code, 'coop' => 'COOP-'.$this->user_id, 'application' => $this->reference])->all(),
            'documents' => $this->documents->map(function (FranchiseDocument $doc) use ($unitNumbers): array {
                $audit = $doc->auditTrail();

                return [
                    'id' => $doc->uuid, 'key' => $doc->franchise_unit_id ? $doc->key.'-UNIT-'.$doc->franchise_unit_id : $doc->key,
                    'label' => ($this->application_type === 'special_permit' && $doc->key === 'vehicleInspection' ? 'Certificate of Roadworthiness — all units' : ($this->application_type === 'dropping_substitution' ? match ($doc->key) {
                        'operationalList' => 'Annex A — List of operational tricycle / motorela units', 'orcr' => 'Annex B — OR/CR of unit to be substituted', 'insurance' => 'Annex C — Insurance of unit to be substituted (unit, driver, and passengers)', 'vehicleInspection' => 'Annex D — Road worthiness of unit to be substituted (CTTMD–RTCD)', default => config('franchise.documents.'.$doc->key)
                    } : config('franchise.documents.'.$doc->key))).($doc->franchise_unit_id ? ' — unit '.($this->application_type === 'special_permit' ? $unitNumbers->get($doc->franchise_unit_id) : $doc->franchise_unit_id) : ''),
                    'filename' => $doc->original_name, 'mime_type' => $doc->mime_type,
                    'review_status' => $doc->review_status, 'notice' => $doc->notice, 'client_response' => $doc->client_response, 'responded_at' => $doc->responded_at?->toIso8601String(),
                    'document_key' => $doc->key, 'reviewed' => (bool) $doc->reviewed_at, 'url' => '/api/franchise/documents/'.$doc->uuid,
                    'submitted_at' => $audit[0]['at'],
                    'resubmission_count' => count(array_filter($audit, fn (array $entry): bool => $entry['action'] === 'resubmitted')),
                    'audit_trail' => array_map(fn (array $entry): array => [
                        'id' => $entry['id'], 'action' => $entry['action'], 'at' => $entry['at'],
                        'actor_id' => $entry['actor_id'], 'actor' => $entry['actor'], 'version' => $entry['version'],
                        'filename' => $entry['filename'], 'notice' => $entry['notice'], 'explanation' => $entry['explanation'], 'replacement' => $entry['replacement'],
                        'url' => in_array($entry['action'], ['submitted', 'resubmitted'], true) ? '/api/franchise/documents/'.$doc->uuid.'/versions/'.$entry['id'] : null,
                    ], $audit),
                ];
            })->all(),
            'events' => $this->events->map(fn ($event): array => ['id' => $event->id, 'action' => $event->processing_stage === 'preparing_authority' && $this->application_type === 'special_permit' ? config('special_permit.processing_stages.preparing_authority') : $event->action, 'note' => $event->note, 'actor' => $event->actor?->name ?? 'System', 'time' => $event->created_at->timezone('Asia/Manila')->format('M j, Y g:i A'), 'at' => $event->created_at->toIso8601String()])->all(),
        ];
    }
}
