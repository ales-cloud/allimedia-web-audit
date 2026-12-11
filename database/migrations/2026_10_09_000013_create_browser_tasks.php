<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('browser_queue_state', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
        });
        DB::table('browser_queue_state')->insert(['id' => 1]);
        Schema::create('browser_tasks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('audit_id')->unique()->constrained('audits')->cascadeOnDelete();
            $table->foreignUuid('audit_page_id')->nullable()->constrained('audit_pages')->nullOnDelete();
            $table->string('status', 24)->index();
            $table->unsignedSmallInteger('priority')->default(0);
            $table->text('input')->nullable();
            $table->uuid('fence')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('dispatches')->default(0);
            $table->string('error_code', 64)->nullable();
            $table->timestampTz('deadline_at');
            $table->timestampTz('lease_until')->nullable()->index();
            $table->timestampTz('heartbeat_at')->nullable();
            $table->timestampTz('dispatched_at')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->jsonb('resources')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('browser_tasks');
        Schema::dropIfExists('browser_queue_state');
    }
};
