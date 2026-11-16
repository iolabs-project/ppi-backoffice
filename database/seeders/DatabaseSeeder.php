<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // User::factory(10)->create();

        // User::factory()->create([
        //     'name'     => 'Admin PPI',
        //     'email'    => 'admin@ppi.com',
        //     'password' => bcrypt('password'),
        // ]);

         $this->call([
            PermissionSeeder::class,
            RoleSeeder::class,
            UserCompanySeeder::class,
            COASeeder::class,
            AccountSettingSeeder::class,
            InventorySeeder::class,
            // ContactSeeder::class,
            // DashboardDummySeeder::class,
        ]);
    }
}
