<?php declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class InitialAdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = 'wesodu448@gmail.com';

        // Only create if missing, so a redeploy never resets the password
        if (DB::table('users')->where('email', $email)->exists()) {
            return;
        }

        $now = now();
        DB::table('users')->insert([
            'name' => 'Super Admin',
            'email' => $email,
            'password' => Hash::make('SKuk@@11!'),
            'role' => 'super_admin',
            'is_active' => true,
            'email_verified_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
