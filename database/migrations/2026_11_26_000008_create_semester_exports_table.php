<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('semester_exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('semester_id')->constrained();
            $table->unsignedBigInteger('revision');
            $table->decimal('ratio', 8, 4);
            $table->json('rows');
            $table->string('path')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('semester_exports');
    }
};
