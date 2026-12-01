<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ProfilePhotoController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $request->validate(['profile_photo' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:2048', 'dimensions:max_width=4096,max_height=4096']]);
        $path = null;
        $oldPath = null;
        try {
            $user = DB::transaction(function () use ($request, &$path, &$oldPath): User {
                $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
                abort_unless($user->hasAccessRole('admin', 'inspector', 'evaluator', 'pacd') && $user->status === 'approved', 403);
                $path = $request->file('profile_photo')->store('profile-photos/'.$user->id, 'local');
                if (! $path) {
                    throw new \RuntimeException('Unable to store profile picture.');
                }
                $oldPath = $user->profile_photo_path;
                $user->profile_photo_path = $path;
                $user->recordAccountEvent('profile_photo_updated', $user, $user->status, 'Profile picture updated.', ['filename' => $request->file('profile_photo')->getClientOriginalName()]);
                $user->save();

                return $user;
            });
        } catch (Throwable $exception) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }
        if ($oldPath) {
            Storage::disk('local')->delete($oldPath);
        }

        return response()->json(['user' => $user, 'message' => 'Your profile picture has been updated.']);
    }

    public function destroy(Request $request): JsonResponse
    {
        $oldPath = null;
        $user = DB::transaction(function () use ($request, &$oldPath): User {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($user->hasAccessRole('admin', 'inspector', 'evaluator', 'pacd') && $user->status === 'approved', 403);
            $oldPath = $user->profile_photo_path;
            if ($oldPath) {
                $user->profile_photo_path = null;
                $user->recordAccountEvent('profile_photo_removed', $user, $user->status, 'Profile picture removed.');
                $user->save();
            }

            return $user;
        });
        if ($oldPath) {
            Storage::disk('local')->delete($oldPath);
        }

        return response()->json(['user' => $user, 'message' => 'Your profile picture has been removed.']);
    }

    public function show(Request $request, User $user, string $version): StreamedResponse
    {
        abort_unless($request->user()->id === $user->id || $request->user()->hasAccessRole('admin'), 403);
        $path = $user->profile_photo_path;
        abort_unless($path && hash_equals(substr(hash('sha256', $path), 0, 16), $version) && Storage::disk('local')->exists($path), 404);
        $mime = Storage::disk('local')->mimeType($path);
        abort_unless(in_array($mime, ['image/jpeg', 'image/png'], true), 415);

        return Storage::disk('local')->response($path, 'profile-picture.'.pathinfo($path, PATHINFO_EXTENSION), [
            'Content-Type' => $mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}
