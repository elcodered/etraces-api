<?php

namespace App\Services;

use App\Models\FranchiseApplication;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ApplicationReviewWorkflow
{
    public static function state(FranchiseApplication $application): array
    {
        return $application->review_workflow ?? ['version' => 0, 'round' => 1, 'history' => [], 'correction' => null];
    }

    public static function role(User $user): ?string
    {
        $role = RoleCatalog::reviewRole($user->role);

        return $user->status === 'approved' ? $role : null;
    }

    public static function latest(array $state, string $type): ?array
    {
        return collect($state['history'])->last(fn (array $entry): bool => $entry['type'] === $type && $entry['round'] === $state['round']);
    }

    public static function assertReady(FranchiseApplication $application): void
    {
        abort_unless(User::whereKey($application->user_id)->where('status', 'approved')->exists(), 422, 'The cooperative account must be approved first.');
        abort_if(! $application->documents()->exists() || $application->documents()->whereNull('reviewed_at')->exists(), 422, 'Review every application document before recommendation or approval.');
        foreach ($application->documents as $document) {
            abort_unless(Storage::disk('local')->exists($document->path), 422, 'An application document is missing.');
        }
    }

    public static function assertCanEdit(FranchiseApplication $application): void
    {
        $state = self::state($application);
        abort_if(self::latest($state, 'recommendation') || self::latest($state, 'decision') || in_array($state['correction']['status'] ?? null, ['awaiting_dispatch', 'with_cooperative'], true), 422, 'This review is locked. The Department Head must return it and the Section / Division Head must route the corrections before further editing.');
    }

    public static function assertCanProgress(FranchiseApplication $application, string $next): void
    {
        $state = self::state($application);
        abort_if($next === 'department_approval', 422, 'Record the Department Head decision with a reason in Application review.');
        abort_if(in_array($state['correction']['status'] ?? null, ['awaiting_dispatch', 'with_cooperative'], true), 422, 'Complete correction routing and cooperative compliance before advancing.');
        if (in_array($next, ['complied', 'awaiting_receipt', 'verified', 'completed'], true)) {
            abort_unless((self::latest($state, 'decision')['outcome'] ?? null) === 'approved', 422, 'Department Head approval is required before completing processing.');
        }
    }

    public static function apply(User $actor, FranchiseApplication $application, array $data): void
    {
        abort_unless($actor->status === 'approved', 403);
        $state = self::state($application);
        abort_unless((int) $data['version'] === $state['version'], 409, 'The review changed. Refresh the application before submitting.');
        $role = self::role($actor);
        $reason = trim($data['reason']);
        abort_if($reason === '', 422, 'Enter a reason or correction instructions.');
        $type = $data['action'];
        $entry = ['id' => (string) Str::uuid(), 'type' => $type, 'round' => $state['round'], 'actor_id' => $actor->id, 'actor' => $actor->name, 'role' => $role ?? 'client', 'at' => now()->toIso8601String(), 'reason' => $reason, 'previous_status' => $application->status, 'previous_stage' => $application->processing_stage];
        if ($type === 'recommendation') {
            abort_unless($role === 'review_head', 403, 'Only the Section / Division Head can recommend a decision.');
            abort_if(in_array($application->status, ['approved', 'rejected', 'revision'], true) || self::latest($state, 'decision') || in_array($state['correction']['status'] ?? null, ['awaiting_dispatch', 'with_cooperative'], true), 422, 'This application is not ready for a recommendation.');
            if (in_array($application->application_type, ['new', 'special_permit'], true)) {
                abort_unless(in_array($application->processing_stage, ['endorsed', 'preparing_authority', 'department_approval', 'awaiting_receipt', 'verified', 'completed', 'complied'], true), 422, 'The evaluator must endorse this application before a recommendation.');
            }
            self::assertReady($application);
            $entry['outcome'] = $data['outcome'];
            if ($state['correction']) {
                $state['correction']['status'] = 'resolved';
            }
        } elseif ($type === 'decision') {
            abort_unless($role === 'department_head', 403, 'Only the Department Head can make the final decision.');
            $recommendation = self::latest($state, 'recommendation');
            abort_unless($recommendation && ! self::latest($state, 'decision'), 422, 'A Section / Division Head recommendation is required before the final decision.');
            abort_if(in_array($application->status, ['approved', 'rejected'], true), 422, 'This application has already been closed.');
            $entry['outcome'] = $data['outcome'];
            $entry['recommendation_id'] = $recommendation['id'];
            $entry['changes_recommendation'] = $recommendation['outcome'] !== $data['outcome'];
            if ($data['outcome'] === 'approved') {
                self::assertReady($application);
                if (in_array($application->application_type, ['new', 'special_permit'], true)) {
                    abort_unless(in_array($application->processing_stage, ['preparing_authority', 'department_approval', 'awaiting_receipt', 'verified', 'completed', 'complied'], true), 422, 'Prepare the authority or permit before Department Head approval.');
                    if ($application->processing_stage === 'preparing_authority') {
                        $application->processing_stage = 'department_approval';
                        $application->processing_updated_at = now();
                    }
                    $application->status = 'in_review';
                    $application->events()->create(['actor_id' => $actor->id, 'processing_stage' => 'department_approval', 'action' => 'Department Head approved', 'note' => $reason]);
                } else {
                    $application->status = 'approved';
                    $application->completed_at = now();
                }
            } elseif ($data['outcome'] === 'returned') {
                $application->status = 'revision';
                $application->completed_at = null;
                $state['correction'] = ['decision_id' => $entry['id'], 'status' => 'awaiting_dispatch', 'reason' => $reason, 'target' => null, 'instructions' => null, 'documents' => []];
            } else {
                $application->status = 'rejected';
                $application->completed_at = null;
            }
            $application->review_notes = $reason;
            $application->reviewed_by = $actor->id;
            $application->reviewed_at = now();
        } elseif ($type === 'route') {
            abort_unless($role === 'review_head', 403, 'Only the Section / Division Head can route returned corrections.');
            abort_unless(($state['correction']['status'] ?? null) === 'awaiting_dispatch', 422, 'No Department Head corrections are awaiting routing.');
            $target = $data['target'];
            $ids = $data['documents'] ?? [];
            abort_if($target === 'evaluator' && $ids !== [], 422, 'Document correction notices are sent to the cooperative only.');
            $documents = $application->documents()->whereIn('uuid', $ids)->get();
            abort_unless($documents->count() === count($ids), 422, 'Select documents belonging to this application.');
            foreach ($documents as $document) {
                $document->audit_trail = $document->auditTrail();
                $document->review_status = 'nc';
                $document->notice = $state['correction']['reason']."\n\n".$reason;
                $document->client_response = null;
                $document->responded_at = null;
                $document->reviewed_at = null;
                $document->reviewed_by = $actor->id;
                $document->audit_trail = [...$document->audit_trail, $document->auditEntry('nc', $actor, ['notice' => $document->notice])];
                $document->save();
            }
            $state['round']++;
            $entry['round'] = $state['round'];
            $entry['target'] = $target;
            $entry['decision_id'] = $state['correction']['decision_id'];
            $entry['documents'] = $ids;
            $state['correction'] = [...$state['correction'], 'status' => $target === 'cooperative' ? 'with_cooperative' : 'with_evaluator', 'target' => $target, 'instructions' => $reason, 'documents' => $ids];
            $application->status = $target === 'cooperative' ? 'revision' : 'in_review';
            $application->review_notes = $state['correction']['reason']."\n\n".$reason;
            if (in_array($application->application_type, ['new', 'special_permit'], true)) {
                $application->processing_stage = 'evaluating';
                $application->processing_updated_at = now();
                $application->events()->create(['actor_id' => $actor->id, 'processing_stage' => 'evaluating', 'action' => 'Returned for correction', 'note' => $reason]);
            }
        } elseif ($type === 'compliance') {
            abort_unless($actor->hasAccessRole('client') && $actor->id === $application->user_id, 403);
            abort_unless(($state['correction']['status'] ?? null) === 'with_cooperative', 422, 'No cooperative corrections are awaiting your response.');
            abort_if($application->documents()->where('review_status', 'nc')->exists(), 422, 'Respond to each document correction notice before submitting compliance.');
            $entry['decision_id'] = $state['correction']['decision_id'];
            $state['correction']['status'] = 'with_evaluator';
            $state['correction']['response'] = $reason;
            $application->status = 'in_review';
        }
        $entry['new_status'] = $application->status;
        $entry['new_stage'] = $application->processing_stage;
        $state['history'][] = $entry;
        $state['version']++;
        $application->review_workflow = $state;
        $application->save();
        $application->events()->create(['actor_id' => $actor->id, 'action' => match ($type) {
            'recommendation' => 'Section / Division Head recommendation: '.$data['outcome'],
            'decision' => 'Department Head decision: '.$data['outcome'],
            'route' => 'Corrections routed to '.$data['target'],
            default => 'Cooperative compliance submitted',
        }, 'note' => $reason]);
    }
}
