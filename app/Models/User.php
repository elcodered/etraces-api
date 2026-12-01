<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Services\RoleCatalog;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'cooperative_name', 'registration_number', 'contact_number'])]
#[Hidden(['password', 'remember_token', 'board_resolution_path', 'representative_id_path', 'cooperative_document_path'])]
class User extends Authenticatable
{
    protected $appends = ['access_role'];

    protected $attributes = ['role' => 'client', 'status' => 'pending'];

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected function accessRole(): Attribute
    {
        return Attribute::get(fn (): ?string => RoleCatalog::accessRole($this->role));
    }

    public function hasAccessRole(string ...$roles): bool
    {
        return in_array($this->access_role, $roles, true);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'gis_permissions' => 'array',
            'password' => 'hashed',
            'reviewed_at' => 'datetime',
        ];
    }
}
