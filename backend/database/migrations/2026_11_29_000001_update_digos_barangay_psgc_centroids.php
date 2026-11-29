<?php

use App\Support\DigosBarangayCoordinates;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (DigosBarangayCoordinates::POINTS as $name => $point) {
            DB::table('barangays')
                ->where('name', $name)
                ->update([
                    'latitude' => $point['lat'],
                    'longitude' => $point['lng'],
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        // Intentionally left non-destructive; coordinate authority remains DigosBarangayCoordinates::POINTS.
    }
};
