<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Throwable;

/**
 * Topbar (database) notification for staff: access requests, agent
 * registrations, SIM mismatches…
 */
class AdminAlert extends Notification
{
    public function __construct(
        public string $message,
        public ?string $url = null,
        public string $level = 'info',
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['message' => $this->message, 'url' => $this->url, 'level' => $this->level];
    }

    /** Notify every active staff member who holds $permission (and all superadmins). */
    public static function toHoldersOf(string $permission, string $message, ?string $url = null, string $level = 'info'): void
    {
        try {
            $recipients = static::holdersOf($permission);
            $recipients->each(fn (User $user) => $user->notify(new static($message, $url, $level)));
        } catch (Throwable $e) {
            // An alert must never break the request that triggered it.
            report($e);
        }
    }

    /** @return Collection<int, User> */
    protected static function holdersOf(string $permission): Collection
    {
        $users = User::role('superadmin')->get();

        try {
            $users = $users->merge(User::permission($permission)->get());
        } catch (PermissionDoesNotExist) {
            // Permission not seeded yet — superadmins still hear about it.
        }

        return $users->unique('id')->filter(fn (User $u) => ! $u->status || $u->status->isActive())->values();
    }
}
