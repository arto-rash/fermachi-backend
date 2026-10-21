<?php

use App\Support\Cities;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A member's and a farm's region become one of Azerbaijan's places
 * (config/cities.php), picked from a list instead of typed (21 Oct 2026).
 * Free text is mapped by the place name in it, else the nearest place to the
 * farm or home point, else cleared. One way: the free text isn't kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['farms' => ['latitude', 'longitude'], 'users' => ['home_lat', 'home_lng']] as $table => [$lat, $lng]) {
            DB::table($table)->select(['id', 'region', $lat, $lng])->orderBy('id')->each(function ($row) use ($table, $lat, $lng) {
                $slug = Cities::resolve($row->region, $row->{$lat}, $row->{$lng});
                if ($slug !== $row->region) {
                    DB::table($table)->where('id', $row->id)->update(['region' => $slug]);
                }
            });
        }
    }

    public function down(): void
    {
        // Nothing to undo: a slug is still a valid region.
    }
};
