<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('role')->default('viewer');
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestampTz('two_factor_confirmed_at')->nullable();
        });

        Schema::create('audits', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('public_token_hash', 64)->unique();
            $table->string('host', 253)->index();
            $table->text('normalized_url');
            $table->string('status')->default('pending')->index();
            $table->string('mode')->default('standard');
            $table->jsonb('categories');
            $table->jsonb('scope');
            $table->string('rules_version');
            $table->string('score_version');
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('expires_at')->index();
            $table->timestampTz('email_verified_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('audit_pages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('audit_id')->constrained()->cascadeOnDelete();
            $table->text('url');
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedSmallInteger('depth')->default(0);
            $table->char('content_hash', 64)->nullable();
            $table->text('canonical')->nullable();
            $table->string('robots_status')->nullable();
            $table->timestampTz('fetched_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('audit_checks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('audit_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('audit_page_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('rule_key');
            $table->string('category');
            $table->string('status');
            $table->string('severity');
            $table->decimal('confidence', 4, 3)->nullable();
            $table->jsonb('evidence')->nullable();
            $table->text('explanation');
            $table->text('recommendation')->nullable();
            $table->string('rules_version');
            $table->timestampsTz();
            $table->index(['audit_id', 'category', 'status']);
        });

        Schema::create('audit_findings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('audit_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('audit_check_id')->constrained()->cascadeOnDelete();
            $table->string('severity');
            $table->text('description');
            $table->text('impact')->nullable();
            $table->string('effort')->nullable();
            $table->timestampsTz();
        });

        Schema::create('audit_scores', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('audit_id')->constrained()->cascadeOnDelete();
            $table->string('category');
            $table->decimal('value', 5, 2)->nullable();
            $table->unsignedInteger('relevant_checks')->default(0);
            $table->string('score_version');
            $table->timestampsTz();
            $table->unique(['audit_id', 'category']);
        });

        Schema::create('audit_assets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('audit_id')->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->string('private_key')->unique();
            $table->string('mime');
            $table->unsignedBigInteger('size');
            $table->timestampTz('expires_at')->index();
            $table->timestampsTz();
        });

        Schema::create('leads', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('audit_id')->constrained()->cascadeOnDelete();
            $table->text('email');
            $table->char('email_hash', 64)->index();
            $table->timestampTz('verified_at')->nullable();
            $table->char('verification_token_hash', 64)->nullable()->unique();
            $table->timestampTz('verification_expires_at')->nullable();
            $table->boolean('marketing_consent')->default(false);
            $table->string('consent_version')->nullable();
            $table->timestampTz('consented_at')->nullable();
            $table->timestampTz('retention_until')->index();
            $table->timestampsTz();
        });

        Schema::create('lead_sync_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type');
            $table->text('payload');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('next_attempt_at')->nullable()->index();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('domain_verifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('host', 253)->index();
            $table->string('method');
            $table->char('challenge_hash', 64)->unique();
            $table->timestampTz('verified_at')->nullable();
            $table->timestampTz('expires_at');
            $table->timestampsTz();
        });

        Schema::create('audit_jobs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('audit_id')->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->string('status')->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->string('error_code')->nullable();
            $table->timestampsTz();
        });

        Schema::create('audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('audit_id')->constrained()->cascadeOnDelete();
            $table->uuid('correlation_id')->index();
            $table->string('type');
            $table->jsonb('data')->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('api_usage', function (Blueprint $table): void {
            $table->id();
            $table->string('provider');
            $table->date('period');
            $table->unsignedBigInteger('requests')->default(0);
            $table->unsignedBigInteger('units')->default(0);
            $table->unique(['provider', 'period']);
        });

        Schema::create('abuse_events', function (Blueprint $table): void {
            $table->id();
            $table->char('subject_hash', 64)->index();
            $table->string('reason');
            $table->timestampTz('expires_at')->index();
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('suppression_list', function (Blueprint $table): void {
            $table->char('email_hash', 64)->primary();
            $table->string('reason');
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('admin_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('correlation_id')->index();
            $table->string('action');
            $table->timestampTz('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        foreach (['admin_audit_logs', 'suppression_list', 'abuse_events', 'api_usage', 'audit_events', 'audit_jobs', 'domain_verifications', 'lead_sync_events', 'leads', 'audit_assets', 'audit_scores', 'audit_findings', 'audit_checks', 'audit_pages', 'audits'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['role', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']);
        });
    }
};
