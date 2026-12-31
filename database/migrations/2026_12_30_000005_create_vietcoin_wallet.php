<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('vietcoin_balance')->default(10000);
        });
        Schema::table('chess_rooms', function (Blueprint $table) {
            $table->unsignedBigInteger('vietcoin_stake')->default(0);
        });
        Schema::create('vietcoin_wagers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('game', 12);
            $table->foreignId('room_id')->nullable()->constrained('chess_rooms')->nullOnDelete();
            $table->foreignId('first_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('second_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('winner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('amount');
            $table->string('status', 12);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'expires_at']);
            $table->index(['status', 'room_id']);
        });
        Schema::create('vietcoin_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('event_key', 96)->unique();
            $table->string('kind', 12);
            $table->string('game', 12)->nullable();
            $table->bigInteger('delta');
            $table->unsignedBigInteger('balance_after');
            $table->timestamps();
            $table->index(['user_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vietcoin_entries');
        Schema::dropIfExists('vietcoin_wagers');
        Schema::table('chess_rooms', fn (Blueprint $table) => $table->dropColumn('vietcoin_stake'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('vietcoin_balance'));
    }
};
