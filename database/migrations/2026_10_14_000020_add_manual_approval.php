<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('manual_requests', function (Blueprint $table): void {
            $table->text('approval')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->string('review_hash', 64)->nullable();
            $table->text('limitations_note')->nullable();
        });
        Schema::create('manual_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('manual_request_id')->constrained('manual_requests')->cascadeOnDelete();
            $table->string('state', 40);
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manual_events');
        Schema::table('manual_requests', fn (Blueprint $table) => $table->dropColumn(['approval', 'approved_at', 'review_hash', 'limitations_note']));
    }
};
