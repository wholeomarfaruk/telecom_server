<?php

namespace App\Services;

use App\Enums\User\Status;
use App\Events\UserRegistered;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class UserService
{
    public function all(string $search = '')
    {
        return User::when($search, fn($q) => $q
            ->where('name', 'LIKE', "%{$search}%")
            ->orWhere('email', 'LIKE', "%{$search}%")
        )->latest()->get();
    }

    public function find(int $id): ?User
    {
        return User::find($id);
    }

    public function create(array $data): User
    {
        $user = User::create([
            'name'         => $data['name'],
            'email'        => $data['email'],
            'password'     => Hash::make($data['password']),
            'gender'       => $data['gender'] ?? null,
            'phone'        => $data['phone'] ?? null,
            'country_code' => $data['country_code'] ?? null,
            'address'      => $data['address'] ?? null,
            'bio'          => $data['bio'] ?? null,
        ]);

        $this->dispatchRegisteredEvent($user);

        return $user;
    }

    protected function dispatchRegisteredEvent(User $user): void
    {
        try {
            UserRegistered::dispatch($user, [
                'login_url' => route('login'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch UserRegistered event for new user.', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function assignRole(User $user, string $role): void
    {
        $user->syncRoles([$role]);
    }

    public function assignPanel(User $user, ?int $panelId): void
    {
        if ($panelId === null) {
            $user->panels()->detach();
            return;
        }
        $user->panels()->sync($panelId);
    }

    /**
     * Change the account status. Anything other than "active" blocks sign-in
     * (FortifyServiceProvider) and ends open sessions immediately.
     */
    public function setStatus(User $user, Status $status): bool
    {
        if ($user->hasRole('superadmin') && ! $status->isActive()) {
            return false;
        }

        $user->update(['status' => $status]);

        if (! $status->isActive()) {
            // Invalidate "remember me" cookies (they log in without a password check).
            $user->setRememberToken(\Illuminate\Support\Str::random(60));
            $user->saveQuietly();

            // Database sessions can be killed right away; for other drivers
            // PanelMiddleware signs the user out on their next request.
            if (config('session.driver') === 'database') {
                DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            }
        }

        return true;
    }

    public function delete(User $user): bool
    {
        if ($user->hasRole('superadmin')) {
            return false;
        }

        // Users are soft-deleted, so the FK's nullOnDelete never fires —
        // detach the master profile explicitly (the profile itself stays).
        $user->profile()->update(['user_id' => null]);

        $user->delete();
        return true;
    }
}
