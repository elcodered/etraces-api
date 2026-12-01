<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('franchise_routes', function (Blueprint $table): void {
            $table->string('code', 8)->primary();
            $table->string('name', 500);
            $table->unsignedInteger('authorized_units');
        });
        $routes = json_decode(file_get_contents(database_path('data/franchise-routes.json')), true, flags: JSON_THROW_ON_ERROR);
        DB::table('franchise_routes')->insert(array_map(fn (array $route): array => ['code' => $route['code'], 'name' => $route['name'], 'authorized_units' => $route['authorizedUnits']], $routes));
        Schema::create('franchise_applications', function (Blueprint $table): void {
            $table->id();
            $table->string('reference')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('submission_key');
            $table->string('route_code', 8);
            $table->foreign('route_code')->references('code')->on('franchise_routes');
            $table->string('route_name', 500);
            $table->unsignedInteger('authorized_units');
            $table->unsignedInteger('unit_count');
            $table->string('status', 20)->default('pending')->index();
            $table->text('review_notes')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'submission_key']);
        });
        Schema::create('franchise_units', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('franchise_application_id')->constrained()->cascadeOnDelete();
            $table->string('mv', 100);
            $table->string('body', 100);
            $table->string('plate', 100);
            $table->timestamps();
            foreach (['mv', 'body', 'plate'] as $field) {
                $table->unique(['franchise_application_id', $field]);
            }
        });
        Schema::create('franchise_documents', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('franchise_application_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('franchise_unit_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('key', 40);
            $table->string('path');
            $table->string('original_name');
            $table->string('mime_type', 50);
            $table->unsignedInteger('size');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('franchise_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('franchise_application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action');
            $table->text('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('franchise_events');
        Schema::dropIfExists('franchise_documents');
        Schema::dropIfExists('franchise_units');
        Schema::dropIfExists('franchise_applications');
        Schema::dropIfExists('franchise_routes');
    }
};
