<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('movies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('title', 200);
            $table->json('genres');
            $table->date('release_date');
            $table->string('age_rating', 10);
            $table->unsignedInteger('duration_minutes');
            $table->decimal('aggregate_rating', 3, 1)->default(0.0);
            $table->unsignedInteger('review_count')->default(0);
            $table->string('trailer_ref')->nullable();
            $table->text('synopsis');
            $table->json('cast');
            $table->string('director');
            $table->json('writers');
            $table->string('category');
            $table->string('poster_ref');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('movies');
    }
};
