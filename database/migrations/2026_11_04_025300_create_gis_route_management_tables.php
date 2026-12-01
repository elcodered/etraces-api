<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->json('gis_permissions')->nullable();
        });
        Schema::create('gis_route_maps', function (Blueprint $table): void {
            $table->id();
            $table->string('catalog', 20);
            $table->string('route_code', 8);
            $table->string('franchise_route_code', 8)->nullable();
            $table->string('special_permit_route_code', 8)->nullable();
            $table->foreign('franchise_route_code')->references('code')->on('franchise_routes')->restrictOnDelete();
            $table->foreign('special_permit_route_code')->references('code')->on('special_permit_routes')->restrictOnDelete();
            $table->unsignedBigInteger('current_revision_id')->nullable();
            $table->unsignedBigInteger('published_revision_id')->nullable();
            $table->timestamps();
            $table->unique(['catalog', 'route_code']);
        });
        Schema::create('gis_route_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gis_route_map_id')->constrained()->restrictOnDelete();
            $table->string('status', 24)->default('draft');
            $table->string('original_path')->nullable();
            $table->string('original_name')->nullable();
            $table->unsignedInteger('image_width')->nullable();
            $table->unsignedInteger('image_height')->nullable();
            $table->json('settings')->nullable();
            $table->json('pixel_paths')->nullable();
            $table->json('control_points')->nullable();
            $table->json('transform')->nullable();
            $table->json('geometry')->nullable();
            $table->text('processing_error')->nullable();
            $table->text('review_notes')->nullable();
            $table->boolean('alignment_verified')->default(false);
            foreach (['created_by', 'updated_by', 'reviewed_by', 'approved_by', 'published_by'] as $column) {
                $table->foreignId($column)->nullable()->constrained('users')->nullOnDelete();
            }
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
        Schema::table('gis_route_maps', function (Blueprint $table): void {
            $table->foreign('current_revision_id')->references('id')->on('gis_route_revisions')->restrictOnDelete();
            $table->foreign('published_revision_id')->references('id')->on('gis_route_revisions')->restrictOnDelete();
        });
        Schema::create('gis_route_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gis_route_map_id')->constrained()->restrictOnDelete();
            $table->foreignId('gis_route_revision_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 50);
            $table->text('notes')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gis_route_events');
        Schema::table('gis_route_maps', function (Blueprint $table): void {
            $table->dropForeign(['current_revision_id']);
            $table->dropForeign(['published_revision_id']);
        });
        Schema::dropIfExists('gis_route_revisions');
        Schema::dropIfExists('gis_route_maps');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('gis_permissions');
        });
    }
};
