<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('report_review_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('audit_id')->constrained('audits')->cascadeOnDelete();
            $table->text('payload');
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_review_events');
    }
};
