<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chess_rooms', function (Blueprint $table) {
            $table->json('rematch')->nullable();
            $table->index('updated_at');
        });
    }

    public function down(): void
    {
        Schema::table('chess_rooms', function (Blueprint $table) {
            $table->dropIndex(['updated_at']);
            $table->dropColumn('rematch');
        });
    }
};
