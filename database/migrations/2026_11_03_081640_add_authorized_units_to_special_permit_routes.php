<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('special_permit_routes', function (Blueprint $table): void {
            $table->unsignedInteger('authorized_units')->nullable();
        });
        $routes = json_decode(file_get_contents(database_path('data/special-permit-routes.json')), true, flags: JSON_THROW_ON_ERROR);
        DB::transaction(function () use ($routes): void {
            foreach ($routes as $route) {
                DB::table('special_permit_routes')->where('code', $route['code'])->update(['authorized_units' => $route['authorizedUnits']]);
                DB::table('franchise_applications')->where('application_type', 'special_permit')->where('special_permit_route_code', $route['code'])->whereNull('authorized_units')->update(['authorized_units' => $route['authorizedUnits']]);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('special_permit_routes', function (Blueprint $table): void {
            $table->dropColumn('authorized_units');
        });
    }
};
