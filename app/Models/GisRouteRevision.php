<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GisRouteRevision extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['settings' => 'array', 'pixel_paths' => 'array', 'control_points' => 'array', 'transform' => 'array', 'geometry' => 'array', 'alignment_verified' => 'boolean', 'approved_at' => 'datetime', 'published_at' => 'datetime'];
    }

    public function map(): BelongsTo
    {
        return $this->belongsTo(GisRouteMap::class, 'gis_route_map_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
