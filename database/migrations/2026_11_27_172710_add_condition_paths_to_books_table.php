<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('books', function (Blueprint $table) {
            $table->json('condition_paths')->nullable();
        });
        DB::table('books')->whereNotNull('condition_path')->orderBy('id')->chunkById(100, function ($books): void {
            foreach ($books as $book) {
                DB::table('books')->where('id', $book->id)->update(['condition_paths' => json_encode([$book->condition_path], JSON_THROW_ON_ERROR)]);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('books', function (Blueprint $table) {
            $table->dropColumn('condition_paths');
        });
    }
};
