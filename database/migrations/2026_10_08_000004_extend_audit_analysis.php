<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('audit_pages', function (Blueprint $table): void {
            $table->text('analysis')->nullable();
            $table->char('final_url_hash', 64)->nullable();
        });
        Schema::table('audit_discovered_urls', function (Blueprint $table): void {
            $table->boolean('in_sitemap')->default(false);
            $table->text('alternates')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('fetch_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('audit_pages', fn (Blueprint $table) => $table->dropColumn(['analysis', 'final_url_hash']));
        Schema::table('audit_discovered_urls', fn (Blueprint $table) => $table->dropColumn(['in_sitemap', 'alternates', 'http_status', 'fetch_error']));
    }
};
