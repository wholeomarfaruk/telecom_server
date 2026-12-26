<?php

namespace Database\Seeders;

use App\Models\Panel;
use App\Models\User;
// use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            PermissionSeeder::class,
            PanelSeeder::class,
            AssignPermissionSeeder::class,
            SettingsSeeder::class,
            LanguageSeeder::class,
            CountrySeeder::class,
            CurrencySeeder::class,
            GenderSeeder::class,
            SmsTemplateSeeder::class,
            EmailTemplateSeeder::class,
            NotificationEventSeeder::class,
            ProfileTypeSeeder::class,
            ServiceSeeder::class,
            ProductSeeder::class,
            LibrarySeeder::class,
        ]);
        $this->superadmin();
    }

    /**
     * The first login, only when there is no superadmin yet. Set SUPERADMIN_EMAIL and
     * SUPERADMIN_PASSWORD in .env; without a password a server gets a random one,
     * shown here once. (No factory: it needs faker, which a server doesn't install.)
     */
    protected function superadmin(): void
    {
        if (User::role('superadmin')->exists()) {
            return;
        }

        $email = config('app.superadmin.email');
        $password = config('app.superadmin.password') ?: (app()->environment('local', 'testing') ? 'password' : null);
        $made = $password === null;
        $password ??= Str::password(16, symbols: false);

        $user = User::firstOrNew(['email' => $email]);
        if (! $user->exists) {
            $user->forceFill(['name' => 'superadmin', 'password' => Hash::make($password), 'email_verified_at' => now()])->save();
            if ($made) {
                $this->command?->warn("Superadmin: {$email} / {$password}  (shown once, write it down and change it after the first login)");
            }
        }
        $user->assignRole('superadmin');
        $user->panels()->syncWithoutDetaching([Panel::where('slug', 'admin')->value('id')]);
    }
}
