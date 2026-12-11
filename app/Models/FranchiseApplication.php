<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['reference', 'user_id', 'submission_key', 'route_code', 'special_permit_route_code', 'route_name', 'authorized_units', 'unit_count', 'status', 'application_type', 'operation', 'franchise_number', 'reason'])]
class FranchiseApplication extends Model
{
    use HasFactory;

    public function submissionReference(): string
    {
        $prefix = config('franchise.reference_prefixes.'.$this->application_type);
        if (! $prefix || ! $this->id) {
            throw new \LogicException('A saved application with a supported type is required to generate its reference.');
        }

        return $prefix.'-'.($this->created_at ?? now())->format('Y').'-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    protected function casts(): array
    {
        return ['review_workflow' => 'array', 'processing_updated_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function evaluator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'evaluator_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function units(): HasMany
    {
        return $this->hasMany(FranchiseUnit::class)->orderBy('id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(FranchiseDocument::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(FranchiseEvent::class)->latest('id');
    }
}
