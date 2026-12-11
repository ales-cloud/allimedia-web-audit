<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('lead_sync_state', fn (Blueprint $table) => $table->uuid('ledger_guard')->nullable());
    }

    public function down(): void
    {
        Schema::table('lead_sync_state', fn (Blueprint $table) => $table->dropColumn('ledger_guard'));
    }
};
