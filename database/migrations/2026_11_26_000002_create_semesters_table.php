<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('semesters', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->decimal('ratio', 8, 4)->default('0.1');
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('revision')->default(0);
            $table->timestamps();
            $table->timestamp('ratio_confirmed_at')->nullable();
        });
        DB::statement('CREATE UNIQUE INDEX semesters_one_active ON semesters (is_active) WHERE is_active = TRUE');
    }

    public function down(): void
    {
        Schema::dropIfExists('semesters');
    }
};
