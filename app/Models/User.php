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
use Illuminate\Support\Str;

#[Fillable(['name', 'first_name', 'middle_name', 'last_name', 'email', 'password', 'cooperative_name', 'registration_number', 'contact_number'])]
#[Hidden(['password', 'remember_token', 'board_resolution_path', 'representative_id_path', 'cooperative_document_path', 'cooperative_account_change', 'profile_photo_path'])]
class User extends Authenticatable
{
    protected $appends = ['access_role', 'account_change', 'profile_photo_url', 'review_role'];

    protected $attributes = ['role' => 'client', 'status' => 'pending'];

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected function reviewRole(): Attribute
    {
        return Attribute::get(fn (): ?string => RoleCatalog::reviewRole($this->role));
    }

    protected function accessRole(): Attribute
    {
        return Attribute::get(fn (): ?string => RoleCatalog::accessRole($this->role));
    }

    protected function profilePhotoUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->profile_photo_path
            ? '/api/account-photos/'.$this->id.'/'.substr(hash('sha256', $this->profile_photo_path), 0, 16)
            : null);
    }

    protected function accountChange(): Attribute
    {
        return Attribute::get(function (): ?array {
            $change = $this->cooperative_account_change;
            if (! $change) {
                return null;
            }
            $change['documents'] = collect($change['documents'])->map(fn (array $document, string $type): array => [
                'key' => $type, 'filename' => $document['filename'],
                'url' => '/api/account-change-documents/'.$this->id.'/'.$change['id'].'/'.$type,
            ])->values()->all();

            return $change;
        });
    }

    public function hasAccessRole(string ...$roles): bool
    {
        return in_array($this->access_role, $roles, true);
    }

    public function recordAccountEvent(string $action, User $actor, ?string $previousStatus, string $reason, array $details = []): void
    {
        $this->account_audit_trail = [...($this->account_audit_trail ?? []), [
            'id' => (string) Str::uuid(),
            'action' => $action, 'actor_id' => $actor->id, 'actor' => $actor->name,
            'at' => now()->toIso8601String(), 'previous_status' => $previousStatus,
            'new_status' => $this->status, 'reason' => $reason, ...$details,
        ]];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'gis_permissions' => 'array',
            'password' => 'hashed',
            'reviewed_at' => 'datetime',
            'account_audit_trail' => 'array',
            'account_document_reviews' => 'array',
            'cooperative_account_change' => 'array',
        ];
    }
}
