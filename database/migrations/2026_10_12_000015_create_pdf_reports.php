<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('pdf_queue_state', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
        });
        \Illuminate\Support\Facades\DB::table('pdf_queue_state')->insert(['id' => 1]);
        Schema::create('pdf_reports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('audit_id')->constrained()->cascadeOnDelete();
            $table->char('selection_hash', 64);
            $table->jsonb('packages');
            $table->string('status')->default('queued')->index();
            $table->uuid('fence')->nullable();
            $table->foreignUuid('asset_id')->nullable()->constrained('audit_assets')->nullOnDelete();
            $table->timestampTz('deadline_at');
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->string('error_code')->nullable();
            $table->jsonb('methodology')->nullable();
            $table->timestampsTz();
            $table->unique(['audit_id', 'selection_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pdf_reports');
        Schema::dropIfExists('pdf_queue_state');
    }
};
