<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Support\AuthPanel;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Signed-in browser sessions (session driver "database"), for
 * Admin → Devices → Signed-in sessions: see who is logged in where, and log a
 * session out remotely. Deleting the row ends it: that browser's next request
 * has no session, so it lands on the login page.
 */
class LoginSessions
{
    /** Session key: the Device the user signed in on (set on Login). */
    public const DEVICE_KEY = 'login_device_id';

    public function query(): Builder
    {
        return DB::connection(config('session.connection'))->table(config('session.table', 'sessions'));
    }

    /** Signed-in sessions that haven't expired yet. */
    public function active(): Builder
    {
        $since = now()->subMinutes((int) config('session.lifetime', 120))->getTimestamp();

        return $this->query()->whereNotNull('user_id')->where('last_activity', '>=', $since);
    }

    /**
     * Active sessions with their user, panel and device, newest activity first.
     *
     * @return Collection<int, object>
     */
    public function list(int $limit = 300): Collection
    {
        $rows = $this->active()->orderByDesc('last_activity')->limit($limit)
            ->get(['id', 'user_id', 'ip_address', 'user_agent', 'last_activity', 'payload']);

        $users = User::with('roles:id,name')->whereIn('id', $rows->pluck('user_id')->unique())->get()->keyBy('id');
        $devices = \App\Models\Device::whereIn('id', $rows->map(fn ($r) => $this->payload($r->payload)[self::DEVICE_KEY] ?? null)->filter()->unique())
            ->get()->keyBy('id');

        return $rows->map(function ($row) use ($users, $devices) {
            $data = $this->payload($row->payload);
            unset($row->payload);

            $row->user = $users->get($row->user_id);
            $row->panel = in_array($data['auth_panel'] ?? null, AuthPanel::PANELS, true) ? $data['auth_panel'] : null;
            $row->device = $devices->get($data[self::DEVICE_KEY] ?? 0);
            $row->is_current = $row->id === session()->getId();

            return $row;
        })->filter(fn ($row) => $row->user !== null)->values();
    }

    /** Log one session out. */
    public function end(string $sessionId, User $admin): void
    {
        $row = $this->query()->where('id', $sessionId)->whereNotNull('user_id')->first();
        if (! $row) {
            throw new RuntimeException(__('This session has already ended.'));
        }
        if ($row->id === session()->getId()) {
            throw new RuntimeException(__('This is your current session — use Log out instead.'));
        }

        $user = $this->guard(User::find($row->user_id), $admin);

        $this->query()->where('id', $sessionId)->delete();
        $this->forgetRememberMe($user);

        activity('auth')->causedBy($admin)->performedOn($user)->event('session_ended')
            ->withProperties(['ip' => $row->ip_address, 'user_agent' => Str::limit((string) $row->user_agent, 200)])
            ->log("Logged out {$user->name} remotely ({$row->ip_address})");
    }

    /** Log every session of a user out (except the admin's own current one). */
    public function endAllFor(User $user, User $admin): int
    {
        $this->guard($user, $admin);

        $count = $this->query()->where('user_id', $user->id)->where('id', '!=', session()->getId())->delete();
        $this->forgetRememberMe($user);

        activity('auth')->causedBy($admin)->performedOn($user)->event('session_ended')
            ->withProperties(['count' => $count])
            ->log("Logged out {$user->name} from all devices ({$count})");

        return $count;
    }

    private function guard(?User $user, User $admin): User
    {
        if (! $user) {
            throw new RuntimeException(__('This user no longer exists.'));
        }
        if ($user->hasRole('superadmin') && ! $admin->hasRole('superadmin') && $user->id !== $admin->id) {
            throw new RuntimeException(__('Only a superadmin can log out a superadmin.'));
        }

        return $user;
    }

    /**
     * "Remember me" would sign the browser straight back in: a new token
     * makes every remember cookie of this user worthless. Sessions still
     * open elsewhere stay signed in.
     */
    private function forgetRememberMe(User $user): void
    {
        $user->setRememberToken(Str::random(60));
        $user->saveQuietly();
    }

    /** @return array<string, mixed> */
    private function payload(?string $payload): array
    {
        try {
            $raw = base64_decode((string) $payload, true);
            if ($raw === false) {
                return [];
            }
            if (config('session.encrypt')) {
                $raw = Crypt::decryptString($raw);
            }
            $data = @unserialize($raw, ['allowed_classes' => false]);

            return is_array($data) ? $data : [];
        } catch (\Throwable) {
            return [];
        }
    }
}
