<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\RoleCatalog;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Signature('etraces:create-account {email} {--role=client} {--name=} {--cooperative=} {--credentials-file=} {--password-stdin}')]
#[Description('Create an approved account with a generated password or a password from standard input; existing accounts are never overwritten')]
class CreateAccount extends Command
{
    public function handle(): int
    {
        $email = strtolower(trim($this->argument('email')));
        $role = $this->option('role');
        if (Validator::make(['email' => $email, 'role' => $role], ['email' => 'required|email|unique:users,email', 'role' => ['required', Rule::in(array_column(RoleCatalog::all(), 'value'))]])->fails()) {
            $this->error('Provide a valid, unused email and an existing role.');

            return self::FAILURE;
        }
        $passwordFromInput = (bool) $this->option('password-stdin');
        $password = $passwordFromInput ? rtrim(stream_get_contents(STDIN), "\r\n") : Str::random(24);
        if (Validator::make(['password' => $password], ['password' => 'required|string|min:8|max:255'])->fails()) {
            $this->error('Provide a password between 8 and 255 characters on standard input.');

            return self::FAILURE;
        }
        $user = new User;
        $user->name = $this->option('name') ?: collect(RoleCatalog::all())->firstWhere('value', $role)['label'];
        $user->email = $email;
        $user->password = $password;
        $user->role = $role;
        $user->status = 'approved';
        $user->cooperative_name = RoleCatalog::accessRole($role) === 'client' ? ($this->option('cooperative') ?: 'Initial Client Cooperative') : null;
        $path = $this->option('credentials-file');
        $credentials = "Role: $role\nEmail: $email\nPassword: $password\n\n";
        if ($path) {
            $handle = @fopen($path, 'x');
            if (! $handle) {
                $this->error('Credentials file must be a new, writable file. Account was not created.');

                return self::FAILURE;
            }
            chmod($path, 0600);
            fwrite($handle, $credentials);
            fclose($handle);
        }
        $user->save();
        $this->info('Approved '.$role.' account created: '.$email);
        if (! $path && ! $passwordFromInput) {
            $this->line($credentials);
        }

        return self::SUCCESS;
    }
}
