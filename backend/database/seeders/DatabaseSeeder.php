<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database. Packages add their seeders here.
     */
    public function run(): void
    {
        $this->call(DemoCompanySeeder::class);
    }
}
