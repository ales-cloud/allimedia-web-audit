<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('browser_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('audit_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('audit_page_id')->constrained()->cascadeOnDelete();
            $table->string('status');
            $table->string('engine_version')->nullable();
            $table->string('source')->default('chromium_snapshot');
            $table->text('observations')->nullable();
            $table->string('error_code')->nullable();
            $table->timestampTz('measured_at')->nullable();
            $table->timestampTz('expires_at')->index();
            $table->timestampsTz();
            $table->unique(['audit_id', 'audit_page_id']);
        });
        Schema::table('audit_assets', function (Blueprint $table): void {
            $table->foreignUuid('browser_session_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('viewport')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('audit_assets', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('browser_session_id');
            $table->dropColumn(['viewport', 'width', 'height']);
        });
        Schema::dropIfExists('browser_sessions');
    }
};
