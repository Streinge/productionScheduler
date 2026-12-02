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
        if (! User::where('login', 'test')->exists()) {
            User::factory()->create([
                'name'  => 'Test User',
                'login' => 'test',
            ]);
        }

        $this->call(RoleSeeder::class);
        $this->call(WorkshopSeeder::class);
        // После участков: сидер ищет пошивные участки в справочнике.
        $this->call(TailProductivitySeeder::class);
    }
}
