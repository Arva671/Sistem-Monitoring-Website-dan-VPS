<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\VpsServer;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        User::query()->updateOrCreate(
            ['email' => 'admin@ardatamedia.com'],
            [
                'name' => 'Admin IT Ardata',
                'password' => Hash::make('password'),
                'role' => 'admin',
            ]
        );

        User::query()->updateOrCreate(
            ['email' => 'viewer@ardatamedia.com'],
            [
                'name' => 'Tim Viewer Ardata',
                'password' => Hash::make('password'),
                'role' => 'viewer',
            ]
        );

        VpsServer::query()->updateOrCreate(
            ['name' => 'VPS Dummy 1'],
            [
                'ip_address' => '127.0.0.1',
                'agent_endpoint_url' => 'http://127.0.0.1:9001/penuh',
                'threshold_percent' => 80,
                'cpu_usage' => 78.4,
                'ram_usage' => 84.2,
                'ram_total_gb' => 8,
                'ram_used_gb' => 6.74,
                'ram_free_gb' => 1.26,
                'disk_usage' => 96.0,
                'disk_total_gb' => 50,
                'disk_used_gb' => 48,
                'disk_free_gb' => 2,
                'uptime' => '14 hari 6 jam',
                'status' => 'penuh',
                'check_interval_minutes' => 5,
                'is_active' => true,
                'is_maintenance' => false,
                'last_checked_at' => now(),
            ]
        );

        VpsServer::query()->updateOrCreate(
            ['name' => 'VPS Dummy 2'],
            [
                'ip_address' => '127.0.0.1',
                'agent_endpoint_url' => 'http://127.0.0.1:9002',
                'threshold_percent' => 80,
                'cpu_usage' => 24.5,
                'ram_usage' => 35.0,
                'ram_total_gb' => 16,
                'ram_used_gb' => 5.6,
                'ram_free_gb' => 10.4,
                'disk_usage' => 28.0,
                'disk_total_gb' => 100,
                'disk_used_gb' => 28,
                'disk_free_gb' => 72,
                'uptime' => '32 hari 14 jam',
                'status' => 'aman',
                'check_interval_minutes' => 5,
                'is_active' => true,
                'is_maintenance' => false,
                'last_checked_at' => now(),
            ]
        );
    }
}
