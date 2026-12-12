<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CreateAdmin extends Command
{
    protected $signature = 'beautyflow:create-admin {--name=} {--email=} {--password=}';

    protected $description = 'Create an administrator account (defaults come from ADMIN_NAME / ADMIN_EMAIL / ADMIN_PASSWORD)';

    public function handle(): int
    {
        $defaults = config('beautyflow.initial_admin');
        $name = $this->option('name') ?: $defaults['name'] ?: $this->ask('Name', 'Administrator');
        $email = $this->option('email') ?: $defaults['email'] ?: $this->ask('E-mail');
        $password = $this->option('password') ?: $defaults['password'] ?: $this->secret('Password');

        $validator = Validator::make(compact('name', 'email', 'password'), [
            'name' => 'required|string|max:100',
            'email' => 'required|email|unique:users,email',
            'password' => ['required', Password::defaults()],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = User::create(['name' => $name, 'email' => strtolower($email), 'password' => Hash::make($password), 'user_type' => User::TYPE_ADMIN]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $this->info("Administrator {$user->email} created.");

        return self::SUCCESS;
    }
}
