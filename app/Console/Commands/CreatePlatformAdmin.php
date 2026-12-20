<?php

namespace App\Console\Commands;

use App\Models\PlatformAdmin;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

#[Signature('platform:admin {email : Sign-in email} {--name=Platform Admin : Display name} {--password= : Leave out to generate one}')]
#[Description('Create a platform admin who can sign in to the admin panel and register organizations')]
class CreatePlatformAdmin extends Command
{
    public function handle(): int
    {
        $email = mb_strtolower((string) $this->argument('email'));
        $password = (string) $this->option('password');
        $generated = $password === '';

        if ($generated) {
            $password = Str::password(16, symbols: false);
        }

        $validator = Validator::make(
            ['email' => $email, 'password' => $password],
            ['email' => ['required', 'email', 'unique:platform_admins,email'], 'password' => ['min:8']],
        );

        if ($validator->fails()) {
            $this->components->error($validator->errors()->first());

            return self::FAILURE;
        }

        PlatformAdmin::query()->create(['name' => $this->option('name'), 'email' => $email, 'password' => $password]);

        $this->components->info("Platform admin {$email} created.");

        if ($generated) {
            $this->components->warn("Password: {$password} (shown only this once)");
        }

        return self::SUCCESS;
    }
}
