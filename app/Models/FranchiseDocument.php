<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

#[Fillable(['uuid', 'user_id', 'key', 'path', 'original_name', 'mime_type', 'size'])]
class FranchiseDocument extends Model
{
    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime', 'responded_at' => 'datetime', 'response_history' => 'array', 'audit_trail' => 'array'];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(FranchiseApplication::class, 'franchise_application_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function auditEntry(string $action, User $actor, array $details = []): array
    {
        $version = 1 + count(array_filter($this->audit_trail ?? [], fn (array $entry): bool => $entry['action'] === 'resubmitted' && ($entry['replacement'] ?? false)));

        return array_merge([
            'id' => (string) Str::uuid(), 'action' => $action, 'at' => now()->toIso8601String(),
            'actor_id' => $actor->id, 'actor' => $actor->name,
            'version' => $version + (! empty($details['replacement']) ? 1 : 0),
            'filename' => $this->original_name, 'path' => $this->path,
            'notice' => null, 'explanation' => null, 'replacement' => false,
        ], $details);
    }

    public function auditTrail(): array
    {
        if ($this->audit_trail) {
            return $this->audit_trail;
        }
        $responses = $this->response_history ?? [];
        $actor = $this->user?->name ?? 'Account #'.$this->user_id;
        $trail = [[
            'id' => 'initial', 'action' => 'submitted', 'at' => ($this->application?->created_at ?? $this->created_at)->toIso8601String(),
            'actor_id' => $this->user_id, 'actor' => $actor, 'version' => 1,
            'filename' => $responses[0]['previous_name'] ?? $this->original_name, 'path' => $responses[0]['previous_path'] ?? $this->path,
            'notice' => null, 'explanation' => null, 'replacement' => false,
        ]];
        $version = 1;
        foreach ($responses as $index => $response) {
            $path = $responses[$index + 1]['previous_path'] ?? $this->path;
            $replacement = $path !== ($response['previous_path'] ?? $path);
            $version += $replacement ? 1 : 0;
            $trail[] = [
                'id' => 'response-'.($index + 1), 'action' => 'resubmitted', 'at' => $response['at'],
                'actor_id' => $this->user_id, 'actor' => $actor, 'version' => $version,
                'filename' => $responses[$index + 1]['previous_name'] ?? $this->original_name, 'path' => $path,
                'notice' => $response['notice'] ?? null, 'explanation' => $response['explanation'] ?? null, 'replacement' => $replacement,
            ];
        }
        if ($this->reviewed_at) {
            $trail[] = [
                'id' => 'latest-review', 'action' => $this->review_status, 'at' => $this->reviewed_at->toIso8601String(),
                'actor_id' => $this->reviewed_by, 'actor' => $this->reviewer?->name ?? 'Administrator', 'version' => $version,
                'filename' => $this->original_name, 'path' => $this->path,
                'notice' => $this->notice, 'explanation' => null, 'replacement' => false,
            ];
        }

        return $trail;
    }
}
