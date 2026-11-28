<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('books', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('title');
            $table->string('author')->nullable();
            $table->string('publisher')->nullable();
            $table->unsignedSmallInteger('year')->nullable();
            $table->string('isbn', 30)->nullable();
            $table->string('condition')->default('Tốt');
            $table->text('description')->nullable();
            $table->string('cover_path')->nullable();
            $table->string('copyright_path')->nullable();
            $table->foreignId('contributor_id')->nullable()->constrained('users');
            $table->foreignId('holder_id')->nullable()->constrained('users');
            $table->foreignId('hub_id')->nullable()->constrained('hubs');
            $table->string('status')->default('PENDING')->index();
            $table->text('rejection_reason')->nullable();
            $table->uuid('qr_token')->nullable()->unique();
            $table->timestamp('applied_at')->nullable();
            $table->boolean('is_lendable')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('books');
    }
};
