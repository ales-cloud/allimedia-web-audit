<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('audits', function (Blueprint $table): void {
            $table->boolean('public_preview_enabled')->default(false)->index();
            $table->char('request_fingerprint', 64)->nullable()->unique();
        });
        Schema::table('leads', function (Blueprint $table): void {
            $table->dropForeign(['audit_id']);
            $table->uuid('audit_id')->nullable()->change();
            $table->foreign('audit_id')->references('id')->on('audits')->nullOnDelete();
            $table->string('domain', 253)->nullable()->index();
            $table->jsonb('categories')->default('[]');
            $table->string('report_status')->default('pending')->index();
            $table->timestampTz('report_expires_at')->nullable();
            $table->string('privacy_version')->nullable();
            $table->boolean('pending_marketing_consent')->default(false);
            $table->unique(['audit_id', 'email_hash']);
            $table->index(['created_at', 'id']);
            $table->index(['verified_at', 'created_at']);
        });
        Schema::create('report_access_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('audit_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('lead_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestampTz('expires_at')->index();
            $table->timestampTz('created_at');
        });
        Schema::create('lead_consents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('lead_id')->constrained()->cascadeOnDelete();
            $table->string('version');
            $table->text('text');
            $table->string('source');
            $table->timestampTz('granted_at');
        });
        Schema::create('privacy_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('email_hash', 64)->index();
            $table->char('token_hash', 64)->unique();
            $table->timestampTz('expires_at')->index();
            $table->timestampTz('created_at');
        });
        Schema::create('contact_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('lead_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('privacy_request_id')->nullable()->constrained()->cascadeOnDelete();
            $table->text('payload')->nullable();
            $table->string('status')->default('pending');
            $table->timestampTz('expires_at')->index();
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        foreach (['contact_messages', 'privacy_requests', 'lead_consents', 'report_access_grants'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('leads', function (Blueprint $table): void {
            $table->dropUnique(['audit_id', 'email_hash']);
            $table->dropIndex(['created_at', 'id']);
            $table->dropIndex(['verified_at', 'created_at']);
            $table->dropColumn(['domain', 'categories', 'report_status', 'report_expires_at', 'privacy_version', 'pending_marketing_consent']);
        });
        Schema::table('audits', function (Blueprint $table): void {
            $table->dropColumn(['public_preview_enabled', 'request_fingerprint']);
        });
    }
};
