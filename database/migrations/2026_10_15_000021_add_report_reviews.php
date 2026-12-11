<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('report_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('audit_id')->unique()->constrained('audits')->cascadeOnDelete();
            $table->text('summary')->nullable();
            $table->text('decisions')->nullable();
            $table->string('snapshot_hash', 64);
            $table->string('approved_hash', 64)->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampsTz();
        });
        Schema::table('pdf_reports', function (Blueprint $table): void {
            $table->string('variant', 16)->default('legacy');
        });
    }

    public function down(): void
    {
        Schema::table('pdf_reports', fn (Blueprint $table) => $table->dropColumn('variant'));
        Schema::dropIfExists('report_reviews');
    }
};
