<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('manual_sources', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('public_key', 64);
            $table->uuid('guard');
            $table->timestamps();
        });
        Schema::create('manual_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('source_id')->constrained('manual_sources')->cascadeOnDelete();
            $table->uuid('request_id');
            $table->string('domain', 253);
            $table->json('packages');
            $table->timestampTz('submitted_at');
            $table->timestampTz('verified_at');
            $table->timestampTz('retention_until')->index();
            $table->foreignUuid('audit_id')->nullable()->unique()->constrained('audits')->nullOnDelete();
            $table->text('client_summary')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['source_id', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manual_requests');
        Schema::dropIfExists('manual_sources');
    }
};
