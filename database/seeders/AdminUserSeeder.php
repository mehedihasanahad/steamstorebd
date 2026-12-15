<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::firstOrCreate(
            ['email' => 'mehedihasanahad07@gmail.com'],
            [
                'name' => 'Admin',
                'email' => 'mehedihasanahad07@gmail.com',
                'password' => Hash::make('eu7pQRbVUaHRcBn$'),
                'email_verified_at' => now(),
            ]
        );

        // Set apart from the attributes above because is_admin is not
        // mass-assignable -- see the note on User::$fillable. Granting the
        // flag is meant to be a line somebody had to write on purpose.
        $admin->forceFill(['is_admin' => true])->save();
    }
}
