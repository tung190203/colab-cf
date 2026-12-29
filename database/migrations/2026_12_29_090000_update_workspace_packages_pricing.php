<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        // Deactivate old packages (preserve records for existing bookings foreign keys)
        DB::table('packages')
            ->where('is_active', true)
            ->update([
                'is_active' => false,
                'updated_at' => $now,
            ]);

        $newPackages = [
            [
                'name' => 'Hot Desk - Ngày',
                'category' => 'basic',
                'price' => 50000,
                'duration' => 480,
                'duration_label' => 'Bàn không cố định · Nước mát, WiFi, điều hoà',
                'is_active' => true,
                'free_drinks_count' => 0,
            ],
            [
                'name' => 'Hot Desk - Tháng',
                'category' => 'basic',
                'price' => 1200000,
                'duration' => 43200,
                'duration_label' => 'Bàn không cố định · Thanh toán 1 lần · Nước mát, WiFi, điều hoà',
                'is_active' => true,
                'free_drinks_count' => 0,
            ],
            [
                'name' => 'Dedicated Desk - Ngày',
                'category' => 'basic',
                'price' => 80000,
                'duration' => 480,
                'duration_label' => 'Bàn cố định · Nước mát, WiFi, điều hoà',
                'is_active' => true,
                'free_drinks_count' => 0,
            ],
            [
                'name' => 'Dedicated Desk - Tháng',
                'category' => 'basic',
                'price' => 2000000,
                'duration' => 43200,
                'duration_label' => 'Bàn cố định · Thanh toán 1 lần · Nước mát, WiFi, điều hoà',
                'is_active' => true,
                'free_drinks_count' => 0,
            ],
        ];

        foreach ($newPackages as $pkg) {
            DB::table('packages')->updateOrInsert(
                ['name' => $pkg['name'], 'category' => $pkg['category']],
                array_merge($pkg, [
                    'created_at' => $now,
                    'updated_at' => $now,
                ])
            );
        }
    }

    public function down(): void
    {
        $now = now();

        DB::table('packages')
            ->whereIn('name', [
                'Hot Desk - Ngày',
                'Hot Desk - Tháng',
                'Dedicated Desk - Ngày',
                'Dedicated Desk - Tháng',
            ])
            ->update([
                'is_active' => false,
                'updated_at' => $now,
            ]);

        DB::table('packages')
            ->where('category', 'basic')
            ->whereIn('name', ['1 giờ', '2 giờ', 'Nửa ngày', 'Cả ngày'])
            ->update([
                'is_active' => true,
                'updated_at' => $now,
            ]);
    }
};
