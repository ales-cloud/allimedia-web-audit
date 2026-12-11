<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('audits', function (Blueprint $table): void {
            $table->text('ai_robots_policy')->nullable();
            $table->text('llms_analysis')->nullable();
        });
        Schema::create('ai_settings', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->boolean('api_enabled')->default(false);
            $table->string('mode')->default('manual');
            $table->string('provider')->default('openai');
            $table->string('model')->nullable();
            $table->bigInteger('monthly_limit')->default(0);
            $table->bigInteger('audit_limit')->default(0);
            $table->bigInteger('call_limit')->default(0);
            $table->unsignedInteger('max_tokens')->default(16000);
            $table->unsignedInteger('max_calls')->default(1);
            $table->unsignedInteger('daily_limit')->default(0);
            $table->timestamps();
        });
        Schema::create('ai_budget_months', function (Blueprint $table): void {
            $table->string('month', 7)->primary();
            $table->bigInteger('reserved')->default(0);
            $table->bigInteger('spent')->default(0);
        });
        Schema::create('ai_analyses', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('audit_id')->nullable()->constrained('audits')->nullOnDelete();
            $table->string('mode');
            $table->string('provider');
            $table->string('model');
            $table->string('prompt_version');
            $table->string('price_version');
            $table->string('month', 7)->index();
            $table->string('status')->index();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->bigInteger('estimated_cost');
            $table->bigInteger('actual_cost')->nullable();
            $table->string('request_id')->unique();
            $table->string('error_code')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('retention_until')->index();
            $table->timestamps();
            $table->index(['audit_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_analyses');
        Schema::dropIfExists('ai_budget_months');
        Schema::dropIfExists('ai_settings');
        Schema::table('audits', function (Blueprint $table): void {
            $table->dropColumn(['ai_robots_policy', 'llms_analysis']);
        });
    }
};
