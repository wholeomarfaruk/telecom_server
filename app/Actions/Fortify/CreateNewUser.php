<?php

namespace App\Actions\Fortify;

use App\Events\UserRegistered;
use App\Models\User;
use App\Services\ProfileService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Laravel\Jetstream\Jetstream;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules;

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        // Admin → Devices → Blocks, scope "Registration" (IP or device).
        if (app(\App\Services\BlockGuard::class)->isBlocked(request(), \App\Models\Block::SCOPE_REGISTRATION)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'email' => __('Registration is not available from this device or network.'),
            ]);
        }

        Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password' => $this->passwordRules(),
            'terms' => Jetstream::hasTermsAndPrivacyPolicyFeature() ? ['accepted', 'required'] : '',
        ])->validate();

        $user = User::create([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => Hash::make($input['password']),
        ]);

        // Master Profile: types flagged "assign on registration" (e.g. Customer)
        // get a profile linked to this new login.
        app(ProfileService::class)->createForRegisteredUser($user);

        $this->dispatchRegisteredEvent($user);

        return $user;
    }

    protected function dispatchRegisteredEvent(User $user): void
    {
        try {
            UserRegistered::dispatch($user, [
                'signup_date' => $user->created_at->format('M j, Y'),
                'login_url' => route('login'),
            ], 'signup_registered');
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch UserRegistered event for new user.', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
