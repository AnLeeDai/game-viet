<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chess_rooms', function (Blueprint $table) {
            $table->timestamp('started_at')->nullable();
            $table->timestamp('presence_grace_until')->nullable()->index();
            $table->boolean('white_ready')->default(false);
            $table->boolean('black_ready')->default(false);
        });
        DB::table('chess_rooms')->whereNotNull('black_player')
            ->update(['started_at' => DB::raw('updated_at')]);

        Schema::create('chess_room_presences', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('chess_room_id')->constrained()->cascadeOnDelete();
            $table->string('player', 64);
            $table->timestamp('expires_at')->index();
            $table->boolean('departing')->default(false);
            $table->index(['chess_room_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chess_room_presences');
        Schema::table('chess_rooms', function (Blueprint $table) {
            $table->dropIndex(['presence_grace_until']);
            $table->dropColumn(['started_at', 'presence_grace_until', 'white_ready', 'black_ready']);
        });
    }
};
