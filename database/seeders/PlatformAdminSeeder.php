<?php

namespace Database\Seeders;

use App\Models\PlatformAdmin;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The platform admin who signs in to the admin panel and registers organizations.
 *
 * Run with: php artisan db:seed --class=PlatformAdminSeeder --force
 * Safe to run more than once: an admin that already exists is left as it is.
 */
class PlatformAdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = mb_strtolower((string) config('app.platform_admin.email'));

        if ($email === '') {
            throw new RuntimeException('Set PLATFORM_ADMIN_EMAIL in the environment before running this seeder.');
        }

        if (PlatformAdmin::query()->where('email', $email)->exists()) {
            $this->command?->info("The platform admin {$email} already exists and was left unchanged.");

            return;
        }

        $password = (string) config('app.platform_admin.password');
        $generated = $password === '';

        if ($generated) {
            $password = Str::password(16, symbols: false);
        } elseif (mb_strlen($password) < 8) {
            throw new RuntimeException('PLATFORM_ADMIN_PASSWORD must be at least 8 characters.');
        }

        PlatformAdmin::query()->create([
            'name' => config('app.platform_admin.name') ?: 'Platform Admin',
            'email' => $email,
            'password' => $password,
        ]);

        $this->command?->info("Created the platform admin {$email}.");

        if ($generated) {
            $this->command?->warn("Its password is {$password} — it is shown only this once.");
        }
    }
}
