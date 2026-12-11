<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('ai_analyses', function (Blueprint $table): void {
            $table->string('request_fingerprint', 64)->nullable();
            $table->unsignedInteger('input_limit')->nullable();
            $table->unsignedInteger('output_limit')->nullable();
            $table->bigInteger('input_rate')->nullable();
            $table->bigInteger('output_rate')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ai_analyses', fn (Blueprint $table) => $table->dropColumn(['request_fingerprint', 'input_limit', 'output_limit', 'input_rate', 'output_rate']));
    }
};
