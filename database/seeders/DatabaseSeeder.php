<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database with a realistic dataset.
     */
    public function run(): void
    {
        // Default test user
        User::factory()->create([
            'name'  => 'Test User',
            'email' => 'test@example.com',
        ]);

        $this->call([
            CatalogSeeder::class,
            FnbSeeder::class,
            PromoCodeSeeder::class,
        ]);
    }
}
