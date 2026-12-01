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
        Schema::create('special_permit_routes', function (Blueprint $table): void {
            $table->string('code', 8)->primary();
            $table->string('name', 500);
            $table->string('status', 20)->default('active');
        });
        $routes = json_decode(file_get_contents(database_path('data/special-permit-routes.json')), true, flags: JSON_THROW_ON_ERROR);
        DB::table('special_permit_routes')->insert(array_map(fn (array $route): array => ['code' => $route['code'], 'name' => $route['name'], 'status' => $route['status']], $routes));

        Schema::table('franchise_applications', function (Blueprint $table): void {
            $table->dropForeign(['route_code']);
        });
        Schema::table('franchise_applications', function (Blueprint $table): void {
            $table->string('route_code', 8)->nullable()->change();
            $table->unsignedInteger('authorized_units')->nullable()->change();
            $table->string('special_permit_route_code', 8)->nullable();
            $table->foreign('route_code')->references('code')->on('franchise_routes');
            $table->foreign('special_permit_route_code')->references('code')->on('special_permit_routes');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('franchise_applications')->where('application_type', 'special_permit')->exists()) {
            throw new RuntimeException('Special permit applications must be preserved before this migration can be rolled back.');
        }
        Schema::table('franchise_applications', function (Blueprint $table): void {
            $table->dropForeign(['special_permit_route_code']);
            $table->dropForeign(['route_code']);
        });
        Schema::table('franchise_applications', function (Blueprint $table): void {
            $table->dropColumn('special_permit_route_code');
            $table->string('route_code', 8)->nullable(false)->change();
            $table->unsignedInteger('authorized_units')->nullable(false)->change();
            $table->foreign('route_code')->references('code')->on('franchise_routes');
        });
        Schema::dropIfExists('special_permit_routes');
    }
};
