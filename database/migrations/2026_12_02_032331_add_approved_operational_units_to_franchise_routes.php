<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('franchise_routes', function (Blueprint $table): void {
            $table->unsignedInteger('approved_operational_units')->default(0);
        });
        DB::table('franchise_routes')->update(['approved_operational_units' => DB::raw('authorized_units')]);
    }

    public function down(): void
    {
        Schema::table('franchise_routes', function (Blueprint $table): void {
            $table->dropColumn('approved_operational_units');
        });
    }
};
