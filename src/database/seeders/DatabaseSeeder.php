<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([AccessControlSeeder::class, WorkOrderTypeSeeder::class]);
        \App\Domain\Messaging\MessageService::ensureDefaults(); // 2.11 · plantillas de WhatsApp
    }
}
