<?php

namespace Database\Seeders;

use App\Models\LeaveType;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['Annual Leave', 'Sick Leave', 'Family Responsibility Leave'] as $name) {
            LeaveType::firstOrCreate(['name' => $name]);
        }
    }
}
