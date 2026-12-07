<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Production policy: No hardcoded dummy data or fake seeders.
     */
    public function run(): void
    {
        // Intentionally left empty — all monitoring records are created dynamically via the REST API.
    }
}
