<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('browser_tasks', function (Blueprint $table): void {
            $table->timestampTz('artifacts_cleaned_at')->nullable();
        });
        Schema::table('pdf_reports', function (Blueprint $table): void {
            $table->timestampTz('artifacts_cleaned_at')->nullable();
            $table->uuid('queue_token')->nullable();
            $table->unsignedSmallInteger('dispatches')->default(0);
            $table->timestampTz('dispatched_at')->nullable();
            $table->boolean('queue_recovered')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('pdf_reports', function (Blueprint $table): void {
            $table->dropColumn(['artifacts_cleaned_at', 'queue_token', 'dispatches', 'dispatched_at', 'queue_recovered']);
        });
        Schema::table('browser_tasks', function (Blueprint $table): void {
            $table->dropColumn('artifacts_cleaned_at');
        });
    }
};
