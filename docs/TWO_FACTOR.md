# Two-step sign-in (2FA)

Every user picks at most one second factor (`users.two_factor_method`):

| Method | Where it's set up | Sign-in challenge |
|---|---|---|
| `totp`: authenticator app | Account Settings → Two Factor Authentication (Jetstream form) | `/two-factor-challenge` (Fortify), with recovery codes |
| `email`: code by email | Account Settings → Two-step sign-in | `/two-factor-otp` |
| `sms`: code by SMS | Account Settings → Two-step sign-in (needs a phone with country code) | `/two-factor-otp` |

Admins set the policy in **Site Settings → Security**:

- turn email codes and SMS codes on or off;
- "try another way" fallback;
- require 2FA for admin-panel users;
- code length, expiry, allowed wrong attempts and resend wait.

## Flow

```
POST /login
 └─ RedirectIfTwoFactorAuthenticatable   (App\Actions\Fortify, bound via
    │                                     Fortify::redirectUserForTwoFactorAuthenticationUsing)
    ├─ wrong password / disabled account → error, no code sent
    ├─ totp        → Fortify /two-factor-challenge
    ├─ email | sms → OtpService::issue(…, 'login') → /two-factor-otp (Livewire OtpChallenge)
    └─ none        → signed in
```

- Both challenges use Fortify's session keys (`login.id`, `login.remember`).
- A pending challenge expires after 15 minutes.
- If an SMS user's channel is unavailable (gateway off, phone removed), they get the code by email instead, so nobody is locked out.
- With "Require for admin panel" on, admin-panel users with no method get an email code at every sign-in.

## Security rules (NIST SP 800-63B and OWASP MFA guidance)

- Codes come from `random_int` and are stored only as a bcrypt hash (`otp_codes.code_hash`).
- Each code is single-use (`consumed_at`) and short-lived (5 minutes by default).
- Each code allows a limited number of wrong attempts (5 by default). After that it stops working, even if the right code is entered.
- Issuing a new code makes the earlier ones stop working. Resends have a cooldown (60 seconds by default), and each user can get at most 5 codes per 15 minutes.
- Sign-in verification is also rate-limited per user and IP.
- The challenge screen shows the destination masked (`ra***@gm***.com`, `+880******4567`).
- Codes are sent synchronously, so sign-in never waits on a queue worker.
- Sends, failures, successes, enabling, disabling and admin resets are recorded in the activity log (`auth`).
- Email and SMS are weaker than an authenticator app, especially SMS (SIM swap). The UI recommends the app.

## Using OTP for other features

`OtpService` works for any purpose, such as verifying a phone, confirming a payout, or approving a deletion:

```php
$otp = app(\App\Services\Otp\OtpService::class);

$otp->issue($user, 'confirm_payout', 'sms');           // throws OtpException (cooldown, unavailable, …)
$ok = $otp->verify($user, 'confirm_payout', $input);   // single use, attempt-limited
```

- Message text comes from the **email** and **SMS** templates with the key `otp`. Placeholders: `{code}`, `{minutes}`, `{name}`, `{app_name}`.
- In tests, `OtpService::generateUsing(fn () => '123456')` fixes the code.

## Admin

- **Users page:** a shield icon marks users with 2FA on.
- **Reset:** View → *Two-step → Reset* switches every method off for a user who lost their phone or email.
