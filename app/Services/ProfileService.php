<?php

namespace App\Services;

use App\Enums\Profile\Kind;
use App\Enums\User\Status as UserStatus;
use App\Models\Profile;
use App\Models\ProfileType;
use App\Models\ProfileTypeAssignment;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * All business logic of the Master Profile System lives here so it can be
 * reused from Livewire, controllers, API endpoints, imports and seeders.
 *
 * Types are passed as a map of  profile_type_id => [custom field values]:
 *   $service->create(['display_name' => 'Acme Ltd', ...], [1 => ['credit_limit' => 5000]]);
 */
class ProfileService
{
    /* ═══════════════════════════ CRUD ═══════════════════════════ */

    public function create(array $data, array $types = []): Profile
    {
        return DB::transaction(function () use ($data, $types) {
            $profile = Profile::create($this->prepareAttributes($data));
            $this->syncTypes($profile, $types);

            return $profile->fresh(['types', 'user']);
        });
    }

    public function update(Profile $profile, array $data, ?array $types = null): Profile
    {
        return DB::transaction(function () use ($profile, $data, $types) {
            $profile->update($this->prepareAttributes($data, $profile));

            if ($types !== null) {
                $this->syncTypes($profile, $types);
            }

            $profile = $profile->fresh(['types', 'user']);
            $this->syncUserFromProfile($profile);

            return $profile;
        });
    }

    /**
     * Soft-deletes the profile. The linked login (if any) is disabled, not
     * deleted, so audit history and authored records stay intact.
     */
    public function delete(Profile $profile): void
    {
        DB::transaction(function () use ($profile) {
            if ($profile->user && ! $profile->user->hasRole('superadmin')) {
                app(UserService::class)->setStatus($profile->user, UserStatus::INACTIVE);
            }

            // profiles.user_id is UNIQUE and trashed rows keep it — release the
            // login so it can get a new profile (the link is in the activity log).
            if ($profile->user_id) {
                activity('profiles')->causedBy(auth()->user())->performedOn($profile)
                    ->withProperties(['user_id' => $profile->user_id])->event('updated')
                    ->log("Login released from deleted profile \"{$profile->display_name}\"");
                $profile->forceFill(['user_id' => null])->saveQuietly();
            }

            $profile->delete();
        });
    }

    /** Free a login still held by a trashed profile (rows deleted before the fix above). */
    protected function releaseTrashedLink(User $user): void
    {
        Profile::onlyTrashed()->where('user_id', $user->id)->update(['user_id' => null]);
    }

    /**
     * Attach / update / detach profile types. Existing assignments keep their
     * code; new ones get the next code from the type's sequence.
     *
     * @param  array<int, array>  $types  profile_type_id => custom field values
     */
    public function syncTypes(Profile $profile, array $types): void
    {
        $typeIds = array_map('intval', array_keys($types));
        $existing = $profile->assignments()->get()->keyBy('profile_type_id');

        // Remove types no longer selected
        $profile->assignments()->whereNotIn('profile_type_id', $typeIds ?: [0])->delete();

        $models = ProfileType::whereIn('id', $typeIds)->get()->keyBy('id');

        foreach ($types as $typeId => $meta) {
            $type = $models->get((int) $typeId);
            if (! $type) {
                continue;
            }

            $meta = $this->cleanMeta($type, (array) $meta);

            if ($assignment = $existing->get($type->id)) {
                $assignment->update(['meta' => $meta]);
                continue;
            }

            ProfileTypeAssignment::create([
                'profile_id' => $profile->id,
                'profile_type_id' => $type->id,
                'code' => $type->generateCode(),
                'meta' => $meta,
                'is_active' => true,
            ]);
        }

        $profile->unsetRelation('types');
    }

    /** Add a single type to a profile, keeping the others. */
    public function attachType(Profile $profile, ProfileType|string $type, array $meta = []): ProfileTypeAssignment
    {
        $type = $type instanceof ProfileType ? $type : ProfileType::where('slug', $type)->firstOrFail();

        $current = $profile->assignments()->get()
            ->mapWithKeys(fn ($a) => [$a->profile_type_id => $a->meta ?? []])
            ->all();

        $current[$type->id] = $meta ?: ($current[$type->id] ?? []);
        $this->syncTypes($profile, $current);

        return $profile->assignments()->where('profile_type_id', $type->id)->firstOrFail();
    }

    public function setAssignmentActive(ProfileTypeAssignment $assignment, bool $active): void
    {
        $assignment->update(['is_active' => $active]);
    }

    /* ═══════════════════════════ Login ═══════════════════════════ */

    /**
     * Give the profile a login. Creates a new user (or re-activates the linked
     * one), then applies role + panels.
     *
     * @param  array{email?:string,password?:?string,send_invite?:bool,role?:?string,panel_ids?:?array}  $options
     */
    public function enableLogin(Profile $profile, array $options = []): User
    {
        $profile->loadMissing('types', 'user');

        if (! $profile->loginAllowed()) {
            throw new InvalidArgumentException('None of this profile\'s types allow login.');
        }

        return DB::transaction(function () use ($profile, $options) {
            $email = $options['email'] ?? $profile->email;
            $password = $options['password'] ?? null;

            if (! $email) {
                throw new InvalidArgumentException('An email address is required to enable login.');
            }

            $user = $profile->user;

            if (! $user) {
                $user = User::create([
                    'name' => $profile->display_name,
                    'email' => $email,
                    'password' => Hash::make($password ?: Str::password(32)),
                    'phone' => $profile->phone,
                    'country_code' => $profile->country_code,
                    'gender' => $profile->gender,
                    'avatar_id' => $profile->avatar_id,
                    'status' => UserStatus::ACTIVE,
                ]);

                if ($password) {
                    $user->forceFill(['password_set_at' => now()])->save();
                }

                $profile->user()->associate($user);
                $profile->saveQuietly();
            } else {
                $updates = ['status' => UserStatus::ACTIVE];
                if ($email !== $user->email) {
                    $updates['email'] = $email;
                    $updates['email_verified_at'] = null;
                }
                if ($password) {
                    $updates['password'] = $password;
                    $updates['password_set_at'] = now();
                }
                $user->forceFill($updates)->save();
            }

            // Contact email and login email may differ; only fill a blank contact email.
            if (! $profile->email) {
                $profile->forceFill(['email' => $email])->saveQuietly();
            }

            $this->applyAccess($profile, $user, $options['role'] ?? null, $options['panel_ids'] ?? null);

            if (! empty($options['send_invite'])) {
                $this->sendPasswordLink($user);
            }

            activity('profiles')
                ->causedBy(auth()->user())
                ->performedOn($profile)
                ->withProperties(['user_id' => $user->id, 'email' => $user->email])
                ->event('updated')
                ->log("Login enabled for profile \"{$profile->display_name}\"");

            return $user;
        });
    }

    /** Link an existing user account to the profile. */
    public function linkUser(Profile $profile, User $user): void
    {
        $this->releaseTrashedLink($user);

        $other = Profile::where('user_id', $user->id)->where('id', '!=', $profile->id)->first();
        if ($other) {
            throw new InvalidArgumentException("User is already linked to profile \"{$other->display_name}\".");
        }

        $profile->user()->associate($user);
        $profile->saveQuietly();

        activity('profiles')
            ->causedBy(auth()->user())
            ->performedOn($profile)
            ->withProperties(['user_id' => $user->id, 'email' => $user->email])
            ->event('updated')
            ->log("User \"{$user->email}\" linked to profile \"{$profile->display_name}\"");
    }

    /** Block the linked user from signing in (keeps the account). */
    public function disableLogin(Profile $profile): void
    {
        $user = $profile->user;
        if (! $user) {
            return;
        }

        if ($user->hasRole('superadmin')) {
            throw new InvalidArgumentException('Superadmin login cannot be disabled.');
        }

        // Also ends open sessions so the change takes effect immediately.
        app(UserService::class)->setStatus($user, UserStatus::INACTIVE);

        activity('profiles')
            ->causedBy(auth()->user())
            ->performedOn($profile)
            ->withProperties(['user_id' => $user->id])
            ->event('updated')
            ->log("Login disabled for profile \"{$profile->display_name}\"");
    }

    /** Detach the user account from the profile (the user itself remains). */
    public function unlinkUser(Profile $profile): void
    {
        $userId = $profile->user_id;
        if (! $userId) {
            return;
        }

        $profile->user()->dissociate();
        $profile->saveQuietly();

        activity('profiles')
            ->causedBy(auth()->user())
            ->performedOn($profile)
            ->withProperties(['user_id' => $userId])
            ->event('updated')
            ->log("User account unlinked from profile \"{$profile->display_name}\"");
    }

    public function sendPasswordLink(User $user): string
    {
        return Password::sendResetLink(['email' => $user->email]);
    }

    /**
     * Role + panels for a profile's login. Explicit values win, otherwise the
     * defaults of the profile's types are used. Superadmin is never touched.
     */
    public function applyAccess(Profile $profile, User $user, ?string $role = null, ?array $panelIds = null): void
    {
        if ($user->hasRole('superadmin')) {
            return;
        }

        $loginTypes = $profile->types->where('allow_login', true);

        if ($role !== null && $role !== '') {
            // Picking a role switches to it; re-saving with a role the user
            // already has never strips their other roles.
            if (! $user->hasRole($role)) {
                $user->syncRoles([$role]);
            }
        } elseif (($default = $loginTypes->pluck('default_role')->filter()->first()) && $user->roles()->doesntExist()) {
            // Type default only for accounts without any role yet.
            $user->assignRole($default);
        }

        // Explicit list (even empty) → exactly those panels; null → type defaults, if any.
        if ($panelIds !== null) {
            $user->panels()->sync(array_map('intval', $panelIds));
        } else {
            $defaults = $loginTypes->pluck('default_panel_id')->filter()->unique()->values()->all();
            if ($defaults !== []) {
                $user->panels()->syncWithoutDetaching($defaults);
            }
        }
    }

    /**
     * Keep the linked login's basic info in step with the master profile.
     * The login email is NOT synced — it is managed from the login card
     * (enableLogin) because a contact email and a sign-in email may differ.
     */
    public function syncUserFromProfile(Profile $profile): void
    {
        $user = $profile->user;
        if (! $user) {
            return;
        }

        $updates = array_filter([
            'name' => $profile->display_name,
            'phone' => $profile->phone,
            'country_code' => $profile->country_code,
            'gender' => $profile->gender,
            'avatar_id' => $profile->avatar_id,
        ], fn ($v) => $v !== null);

        $user->forceFill($updates);
        if ($user->isDirty()) {
            $user->save();
        }
    }

    /* ═══════════════════════════ Registration ═══════════════════════════ */

    /**
     * Called after public sign-up: creates a master profile for the new user
     * with every type flagged `assign_on_registration`.
     */
    public function createForRegisteredUser(User $user): ?Profile
    {
        $types = ProfileType::active()->where('assign_on_registration', true)->pluck('id')->all();
        if ($types === [] || $user->profile()->exists()) {
            return null;
        }

        try {
            return $this->createForUser($user, $types);
        } catch (\Throwable $e) {
            Log::warning('Failed to create profile for registered user.', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Build a master profile from an existing login account and link them.
     * The user's role/panels are left untouched.
     *
     * @param  array<int>  $typeIds
     */
    public function createForUser(User $user, array $typeIds): Profile
    {
        if ($user->profile()->exists()) {
            throw new InvalidArgumentException('This user already has a profile.');
        }

        $this->releaseTrashedLink($user);

        return DB::transaction(function () use ($user, $typeIds) {
            $profile = $this->create([
                'display_name' => $user->name,
                'first_name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'country_code' => $user->country_code,
                'gender' => $user->gender,
                'address_line_1' => $user->address,
                'avatar_id' => $user->avatar_id,
            ], collect($typeIds)->mapWithKeys(fn ($id) => [(int) $id => []])->all());

            $profile->user()->associate($user);
            $profile->saveQuietly();

            activity('profiles')
                ->causedBy(auth()->user())
                ->performedOn($profile)
                ->withProperties(['user_id' => $user->id])
                ->event('created')
                ->log("Profile created for user \"{$user->email}\"");

            return $profile->fresh(['types', 'user']);
        });
    }

    /**
     * Reverse of syncUserFromProfile() for the few fields that are edited on
     * the Users page. Names stay profile-owned (first/last/company split).
     */
    public function syncProfileFromUser(User $user): void
    {
        $profile = $user->profile;
        if (! $profile) {
            return;
        }

        $profile->forceFill([
            'phone' => $user->phone,
            'country_code' => $user->country_code,
            'gender' => $user->gender,
            'avatar_id' => $user->avatar_id,
        ]);

        if ($profile->isDirty()) {
            $profile->save();
        }
    }

    /* ═══════════════════════════ Lookups ═══════════════════════════ */

    /** Profiles without a login whose types allow one — candidates to link to a user. */
    public function linkableProfiles(): Collection
    {
        return Profile::query()
            ->whereNull('user_id')
            ->whereHas('types', fn ($q) => $q->where('allow_login', true))
            ->with('types')
            ->orderBy('display_name')
            ->get();
    }

    /** Users that can still be linked to a profile. */
    public function linkableUsers(?Profile $except = null): Collection
    {
        return User::query()
            ->whereDoesntHave('profile', fn ($q) => $except ? $q->where('id', '!=', $except->id) : $q)
            ->orderBy('name')
            ->get(['id', 'name', 'email']);
    }

    /* ═══════════════════════════ Internals ═══════════════════════════ */

    protected function prepareAttributes(array $data, ?Profile $profile = null): array
    {
        $data = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $data);
        unset($data['user_id']); // login is managed via enableLogin()/linkUser()

        if (empty($data['display_name'])) {
            $data['display_name'] = $this->displayNameFrom($data, $profile);
        }

        $data['kind'] ??= $profile?->kind?->value ?? Kind::INDIVIDUAL->value;

        return array_intersect_key($data, array_flip((new Profile)->getFillable()));
    }

    public function displayNameFrom(array $data, ?Profile $profile = null): string
    {
        $kind = $data['kind'] ?? $profile?->kind?->value;

        if ($kind === Kind::ORGANIZATION->value && ! empty($data['company_name'])) {
            return $data['company_name'];
        }

        $name = trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? ''));

        return $name !== '' ? $name : ($data['company_name'] ?? $data['email'] ?? $profile?->display_name ?? 'Unnamed');
    }

    /** Keep only keys defined on the type, cast to the right PHP type. */
    protected function cleanMeta(ProfileType $type, array $meta): array
    {
        $clean = [];

        foreach ($type->normalizedFields() as $field) {
            $value = $meta[$field['key']] ?? null;

            $clean[$field['key']] = match ($field['type']) {
                'checkbox' => (bool) $value,
                'number' => is_numeric($value) ? $value + 0 : null,
                default => ($value === '' ? null : $value),
            };
        }

        return $clean;
    }
}
