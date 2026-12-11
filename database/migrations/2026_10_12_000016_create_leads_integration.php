<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('lead_integrations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->text('secret');
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
        });
        Schema::create('lead_sync_state', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->unsignedBigInteger('revision')->default(0);
            $table->uuid('generation');
        });
        DB::table('lead_sync_state')->insert(['id' => 1, 'revision' => 0, 'generation' => (string) \Illuminate\Support\Str::uuid()]);
        Schema::table('lead_sync_events', function (Blueprint $table): void {
            $table->unsignedBigInteger('revision')->nullable()->unique();
            $table->char('source_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lead_sync_events', function (Blueprint $table): void {
            $table->dropColumn(['revision', 'source_hash']);
        });
        Schema::dropIfExists('lead_sync_state');
        Schema::dropIfExists('lead_integrations');
    }
};
