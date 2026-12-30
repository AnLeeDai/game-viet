<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chess_rooms', function (Blueprint $table) {
            $table->string('game_type', 12)->default('chess')->index();
        });
    }

    public function down(): void
    {
        Schema::table('chess_rooms', function (Blueprint $table) {
            $table->dropIndex(['game_type']);
            $table->dropColumn('game_type');
        });
    }
};
