<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP INDEX reservations_user_active');
    }

    public function down(): void
    {
        DB::statement("CREATE UNIQUE INDEX reservations_user_active ON reservations (user_id) WHERE status = 'ACTIVE'");
    }
};
