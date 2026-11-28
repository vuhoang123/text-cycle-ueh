<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('point_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('semester_id')->constrained();
            $table->foreignId('book_id')->nullable()->constrained();
            $table->string('event_key')->unique();
            $table->integer('amount');
            $table->string('description');
            $table->timestamp('created_at');
            $table->index(['semester_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('point_transactions');
    }
};
