<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('book_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('semester_id')->constrained();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamp('expires_at');
            $table->unsignedSmallInteger('cost')->default(1);
            $table->string('pickup_location');
            $table->string('status')->default('ACTIVE');
            $table->text('cancellation_reason')->nullable();
            $table->timestamps();
        });
        DB::statement("CREATE UNIQUE INDEX reservations_book_active ON reservations (book_id) WHERE status = 'ACTIVE'");
        DB::statement("CREATE UNIQUE INDEX reservations_user_active ON reservations (user_id) WHERE status = 'ACTIVE'");
    }

    public function down(): void
    {
        Schema::dropIfExists('reservations');
    }
};
