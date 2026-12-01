<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GisRouteMap extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['current_revision_id' => 'integer', 'published_revision_id' => 'integer'];
    }

    public function currentRevision(): BelongsTo
    {
        return $this->belongsTo(GisRouteRevision::class, 'current_revision_id');
    }

    public function publishedRevision(): BelongsTo
    {
        return $this->belongsTo(GisRouteRevision::class, 'published_revision_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(GisRouteRevision::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(GisRouteEvent::class);
    }
}
