<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seat_status', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('showtime_id')->constrained('showtimes')->cascadeOnDelete();
            $table->foreignUuid('seat_id')->constrained('seats')->cascadeOnDelete();
            $table->string('status', 20)->default('AVAILABLE');
            $table->decimal('price', 15, 2);
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

            // one status row per seat per showtime
            $table->unique(['showtime_id', 'seat_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seat_status');
    }
};
