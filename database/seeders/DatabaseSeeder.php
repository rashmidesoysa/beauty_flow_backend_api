<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;

class DatabaseSeeder extends Seeder
{
    /**
     * Production-safe seed: only creates the initial administrator from
     * ADMIN_EMAIL / ADMIN_PASSWORD when no admin exists yet.
     * Demo data is opt-in:  php artisan db:seed --class=DemoDataSeeder
     */
    public function run(): void
    {
        if (! User::admins()->exists() && config('beautyflow.initial_admin.email') && config('beautyflow.initial_admin.password')) {
            Artisan::call('beautyflow:create-admin');
            $this->command?->info(trim(Artisan::output()));
        }
    }
}
