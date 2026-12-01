<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Runs on every `docker compose up` (see compose.yaml), so every seeder here must be insert-only.
     */
    public function run(): void
    {
        $this->call(DemoRecipientSeeder::class);
    }
}
