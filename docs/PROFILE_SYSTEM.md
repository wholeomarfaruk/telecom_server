# Master Profile System

A **profile** is the business record of a real person or organization: a customer, employee, vendor, owner, patient, student and so on.
A **user** is only a login account. A profile can have a login or not.

```
profile_types ──< profile_type_assignments >── profiles ──(0..1)── users
 (Customer,        (code CUS-00001,            (master data)       (login)
  Employee…)        custom field values)
```

- **One master profile can hold many types.** The same company can be both a Customer and a Vendor. It keeps one record and gets one code per type (`CUS-00012`, `VEN-00003`).
- **Admins create types at runtime** under Admin → Profiles → Profile Types. Each type has:
  - its own code prefix and numbering;
  - login rules: allowed or not, a default role, a default panel, and whether it is assigned automatically on public sign-up;
  - **custom fields**: text, long text, number, email, date, dropdown or yes/no. The values are stored per type in `profile_type_assignments.meta`.
- The seeded types are Customer, Employee, Vendor (no login) and Owner. You can edit, deactivate or delete them.

## Tables

| Table | Purpose |
|---|---|
| `profile_types` | name, plural_name, slug, icon, color, code_prefix / code_padding / next_number, allow_login, default_role, default_panel_id, assign_on_registration, `fields` (JSON schema), is_active, sort_order |
| `profiles` | uuid, user_id (nullable, unique), kind (individual / organization), names, contact, identity / tax numbers, address, avatar_id, notes, status, created_by / updated_by, soft deletes |
| `profile_type_assignments` | profile_id, profile_type_id, **code** (unique), **meta** (JSON), is_active |

## Using it from code

Always go through `App\Services\ProfileService`. It handles codes, the custom-field cleanup, login creation and activity logging.

```php
$service = app(\App\Services\ProfileService::class);
$customer = \App\Models\ProfileType::findBySlug('customer');

// Create: types are passed as [type_id => custom field values]
$profile = $service->create(
    ['kind' => 'organization', 'company_name' => 'Acme Ltd', 'email' => 'info@acme.test'],
    [$customer->id => ['customer_group' => 'Wholesale', 'credit_limit' => 50000]],
);

$service->attachType($profile, 'vendor');                 // add another type, keep the others
$service->enableLogin($profile, ['send_invite' => true]); // only if one of its types allows login
$service->disableLogin($profile);                         // the account stays, but sign-in is blocked
```

Queries and helpers:

```php
Profile::ofType('customer')->active()->search('acme')->get();
Profile::ofType(['vendor', 'owner'])->withLogin(false)->get();

$profile->codeFor('customer');                // "CUS-00012"
$profile->metaFor('employee', 'department');  // custom field value
$profile->hasType('vendor');
$profile->hasLogin(); $profile->loginActive();
auth()->user()->profile;                      // the master profile of the logged-in user
```

**For new modules**, store a foreign key to the profile, never to the user. Customers and vendors usually have no login, so a user key would not work for them:

```php
$table->foreignId('customer_profile_id')->constrained('profiles');
```

## Login behaviour

- **Login access card** on the profile form. You can:
  - create a new account, with a password or an emailed set-password link;
  - link an existing user;
  - choose the role and panels;
  - send a password link, unlink the account, or switch login off.
- **Login switched off.** The user's `status` becomes `inactive`. Fortify `authenticateUsing` (`FortifyServiceProvider`) refuses non-active users. `PanelMiddleware` signs out any session that is already open.
- **Deleting a profile** moves it to trash, which can be restored, and disables its login. **Deleting a user** unlinks it from its profile.
- **Public sign-up.** `CreateNewUser` calls `createForRegisteredUser()`, which gives every new user a profile with each type flagged "assign on registration". In the seed data that is Customer.
- **Superadmin.** The superadmin account is never changed or disabled through profiles.

## Users page integration

Admin → Users works with the profile system from the login side:

- **List:** a *Profile* column shows the linked profile's type codes; click it to open the profile. Locked accounts get a status badge. You can filter by profile type ("Has a profile", "No profile", or a single type) and by account status.
- **Add User:** an optional *Master Profile* section creates a linked profile, with codes, for the chosen login-enabled types.
- **View / Edit modal:**
  - *Account* status: anything other than Active blocks sign-in and ends open sessions. The superadmin is always active.
  - *Master Profile*: open or unlink the linked profile, create one from the user's data, or link an existing profile that has no login.
- **Sync:** editing phone, country code, gender or photo on the Users page updates the linked profile through `ProfileService::syncProfileFromUser()`. Names stay owned by the profile.

## Phone numbers and dial codes

Every phone is stored in two parts: the dial code (`country_code`, for example `+880`) and the national number (`phone`). Profiles also have `alt_country_code` with `alt_phone`.

- **UI:** use `<x-phone-input code="country_code" phone="phone" label="Phone" />`. It shows a searchable dial-code picker next to the number. Countries come from Site Settings → Countries and are cached; the cache clears when a country is saved.
- **Default code:** `default_phone_code()` returns the company country's code, or the SMS gateway's default code if no company country is set. New forms start with it.
- **Validation:** if a number is entered, a dial code is required. A code is stored only when a number exists.
- **Display:** `$user->fullPhone()`, `$profile->fullPhone()`, `$profile->fullAltPhone()` and `phone_display($code, $phone)` return `+880 01711000000`.
- **Sending:** `$user->phoneE164()`, `$profile->phoneE164()` and `phone_e164($code, $phone)` return `+8801711000000`.
  - Notification SMS now goes to this international number.
  - `SmsManager::sendNow()` adds the gateway's default code to any local number.
  - The Bangladeshi drivers strip the `+`, so they send `8801…`.

## Permissions

| Permission | Allows |
|---|---|
| `profile.view` | See the profiles list |
| `profile.create` | Create profiles |
| `profile.edit` | Edit profiles |
| `profile.delete` | Trash, restore and permanently delete profiles |
| `profile.login_manage` | Use the Login access card |
| `profile_type.view` | See profile types |
| `profile_type.manage` | Create, edit and delete profile types |

The superadmin gets all of them through `AssignPermissionSeeder`.

## Admin routes

| Route | Page |
|---|---|
| `admin.profiles.index` | All profiles. `?type=customer` shows one type's tab |
| `admin.profiles.create` | New profile. `?type=employee` preselects the type |
| `admin.profiles.edit` | Edit a profile. The URL uses the profile's uuid |
| `admin.profiles.types` | Profile Types manager |

The sidebar's **Profiles** menu lists every active type automatically.

## Setup on an existing install

```bash
php artisan migrate
php artisan db:seed --class=PermissionSeeder
php artisan db:seed --class=AssignPermissionSeeder
php artisan db:seed --class=ProfileTypeSeeder
php artisan permission:cache-reset
```

## Extending

- **Type-specific heavy data** (for example payroll history for employees): create a module table keyed by `profile_id`. Keep `meta` for simple fields.
- **Multiple addresses or contacts:** add a `profile_addresses` / `profile_contacts` table keyed by `profile_id`.
- **Changing a custom field key** hides the values saved under the old key. Rename the label instead.
