<?php declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class InitialAdminSeeder extends Seeder
{
public function run(): void
{
    $email    = config('initial_admin.email');
    $password = config('initial_admin.password');

    // Nothing configured: skip, so no account is ever created with a default password
    if (! $email || ! $password) {
        $this->command?->warn('INITIAL_ADMIN_EMAIL / INITIAL_ADMIN_PASSWORD not set; skipping.');
        return;
    }

    // Only create if missing, so a redeploy never resets the password
    if (DB::table('users')->where('email', $email)->exists()) {
        return;
    }

    $now = now();
    DB::table('users')->insert([
        'name'              => config('initial_admin.name'),
        'email'             => $email,
        'password'          => Hash::make($password),
        'role'              => 'super_admin',
        'is_active'         => true,
        'email_verified_at' => $now,
        'created_at'        => $now,
        'updated_at'        => $now,
    ]);
}
}

postgresql:// examspheredb_user:GkHxvWI63hscMjrcrLPMErt4247LtuZJ@dpg-dc8nq6om7kps73dulgog-a/examspheredb

postgresql:// examsphere_uomm_user:SrcLdXChJAl65IV0Na3clY6GEaB1eWN8@dpg-dc7c31dg1s2s73b53qt0-a/examsphere_uomm

postgresql:// examspheredb_user:GkHxvWI63hscMjrcrLPMErt4247LtuZJ@dpg-dc8nq6om7kps73dulgog-a.ohio-postgres.render.com/examspheredb

