<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Company;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The Global System organization, its first company and the first super admin.
 *
 * Safe to run more than once: anything that already exists is left as it is,
 * so changes made in the app (names, logos, passwords) are never overwritten.
 */
class ProductionSeeder extends Seeder
{
    public const ORGANIZATION_NAME = 'Global System';

    public const COMPANY_NAME = 'Global System';

    public const COMPANY_CODE = 'GL001';

    public function run(): void
    {
        $email = config('app.initial_admin.email');

        if (blank($email)) {
            throw new RuntimeException('Set INITIAL_ADMIN_EMAIL in the environment before seeding, so there is someone who can sign in.');
        }

        DB::transaction(function () use ($email): void {
            $organization = Organization::query()->first()
                ?? Organization::query()->create(['name' => self::ORGANIZATION_NAME, 'legal_name' => self::ORGANIZATION_NAME]);

            Company::query()->firstOrCreate(
                ['code' => self::COMPANY_CODE],
                ['organization_id' => $organization->id, 'name' => self::COMPANY_NAME, 'legal_name' => self::COMPANY_NAME],
            );

            $this->seedAdmin($organization, mb_strtolower($email));
        });
    }

    private function seedAdmin(Organization $organization, string $email): void
    {
        if (User::query()->where('email', $email)->exists()) {
            $this->command?->info("The administrator {$email} already exists and was left unchanged.");

            return;
        }

        $password = config('app.initial_admin.password');
        $generated = blank($password);

        if ($generated) {
            $password = Str::password(16, symbols: false);
        }

        User::query()->create([
            'organization_id' => $organization->id,
            'name' => config('app.initial_admin.name') ?: 'Administrator',
            'email' => $email,
            'password' => $password,
            'role' => Role::SuperAdmin,
            'job_title' => 'Administrator',
        ]);

        $this->command?->info("Created the super admin {$email}.");

        if ($generated) {
            $this->command?->warn("Its password is {$password} — it is shown only this once. Change it after signing in.");
        }
    }
}
