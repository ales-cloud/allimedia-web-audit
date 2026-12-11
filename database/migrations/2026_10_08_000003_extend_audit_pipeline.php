<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('audits', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('registered_domain', 253)->nullable()->index();
            $table->text('report_token')->nullable();
            $table->string('stage')->default('robots');
            $table->text('robots_policy')->nullable();
            $table->string('robots_state')->nullable();
            $table->string('sitemap_state')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('heartbeat_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->string('error_code')->nullable();
            $table->unsignedInteger('pages_processed')->default(0);
            $table->unsignedInteger('pages_discovered')->default(0);
            $table->unsignedInteger('requests_reserved')->default(0);
            $table->unsignedBigInteger('bytes_reserved')->default(0);
        });
        Schema::table('audit_pages', function (Blueprint $table): void {
            $table->char('url_hash', 64)->nullable();
            $table->string('source')->default('start');
            $table->string('status')->default('pending');
            $table->string('error_code')->nullable();
            $table->unique(['audit_id', 'url_hash']);
        });
        Schema::table('audit_checks', function (Blueprint $table): void {
            $table->unique(['audit_page_id', 'rule_key']);
        });
        Schema::create('audit_links', function (Blueprint $table): void {
            $table->foreignUuid('audit_page_id')->constrained()->cascadeOnDelete();
            $table->char('target_hash', 64);
            $table->primary(['audit_page_id', 'target_hash']);
        });
        Schema::create('audit_discovered_urls', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('audit_id')->constrained()->cascadeOnDelete();
            $table->text('url');
            $table->char('url_hash', 64);
            $table->string('source');
            $table->string('kind')->default('html');
            $table->string('status')->default('pending');
            $table->string('reason')->nullable();
            $table->unsignedSmallInteger('depth');
            $table->unsignedSmallInteger('priority')->default(10);
            $table->timestampsTz();
            $table->unique(['audit_id', 'url_hash', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_links');
        Schema::table('audit_checks', function (Blueprint $table): void {
            $table->dropUnique(['audit_page_id', 'rule_key']);
        });
        Schema::dropIfExists('audit_discovered_urls');
        Schema::table('audit_pages', function (Blueprint $table): void {
            $table->dropUnique(['audit_id', 'url_hash']);
            $table->dropColumn(['url_hash', 'source', 'status', 'error_code']);
        });
        Schema::table('audits', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('user_id');
            $table->dropColumn(['registered_domain', 'report_token', 'stage', 'robots_policy', 'robots_state', 'sitemap_state', 'started_at', 'heartbeat_at', 'cancelled_at', 'error_code', 'pages_processed', 'pages_discovered', 'requests_reserved', 'bytes_reserved']);
        });
    }
};
