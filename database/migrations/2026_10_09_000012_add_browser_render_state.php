<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('audit_assets', function (Blueprint $table): void {
            $table->string('render_state', 16)->default('offline');
            $table->timestampTz('captured_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('audit_assets', function (Blueprint $table): void {
            $table->dropColumn(['render_state', 'captured_at']);
        });
    }
};
