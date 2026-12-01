<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['mv', 'body', 'plate', 'replacement'])]
class FranchiseUnit extends Model
{
    protected function casts(): array
    {
        return ['replacement' => 'array'];
    }
}
