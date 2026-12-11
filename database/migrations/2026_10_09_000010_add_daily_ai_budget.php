<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    public function up(): void
    {
        if (DB::table('ai_analyses')->where('status', 'completed')->whereNull('actual_cost')->exists()) {
            throw new RuntimeException('Dokončená AI analýza nemá skutečné náklady. Před migrací je nutné ruční finanční ověření.');
        }
        Schema::table('ai_settings', function (Blueprint $table): void {
            $table->bigInteger('daily_budget')->default(0);
        });
        Schema::create('ai_budget_days', function (Blueprint $table): void {
            $table->string('day', 10)->primary();
            $table->bigInteger('reserved')->default(0);
            $table->bigInteger('spent')->default(0);
        });
        Schema::table('ai_analyses', function (Blueprint $table): void {
            $table->string('budget_day', 10)->nullable()->index();
        });
        // Existující metadata jsou uložená v UTC. Neznámé výsledky nepřijdou o rezervaci.
        DB::statement("UPDATE ai_analyses SET budget_day = to_char(created_at, 'YYYY-MM-DD')");
        DB::statement("INSERT INTO ai_budget_days (day, reserved, spent)
            SELECT budget_day,
                COALESCE(SUM(CASE WHEN status IN ('reserved', 'dispatched', 'unknown') THEN estimated_cost ELSE 0 END), 0),
                COALESCE(SUM(CASE WHEN status = 'completed' THEN actual_cost ELSE 0 END), 0)
            FROM ai_analyses GROUP BY budget_day");
    }

    public function down(): void
    {
        Schema::table('ai_analyses', fn (Blueprint $table) => $table->dropColumn('budget_day'));
        Schema::dropIfExists('ai_budget_days');
        Schema::table('ai_settings', fn (Blueprint $table) => $table->dropColumn('daily_budget'));
    }
};
