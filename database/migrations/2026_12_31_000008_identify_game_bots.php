<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vietcoin_wagers', function (Blueprint $table) {
            $table->string('bot_id', 32)->nullable();
        });
        Schema::table('lieng_wagers', function (Blueprint $table) {
            $table->json('bot_ids')->nullable();
            $table->string('winner_bot_id', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lieng_wagers', fn (Blueprint $table) => $table->dropColumn(['bot_ids', 'winner_bot_id']));
        Schema::table('vietcoin_wagers', fn (Blueprint $table) => $table->dropColumn('bot_id'));
    }
};
