<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            $table->string('pending_consent_version')->nullable();
            $table->text('pending_consent_text')->nullable();
        });
        DB::statement('CREATE INDEX leads_domain_prefix_idx ON leads (domain varchar_pattern_ops)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS leads_domain_prefix_idx');
        Schema::table('leads', function (Blueprint $table): void {
            $table->dropColumn(['pending_consent_version', 'pending_consent_text']);
        });
    }
};
