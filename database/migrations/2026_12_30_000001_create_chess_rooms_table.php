<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chess_rooms', function (Blueprint $table) {
            $table->id();
            $table->string('code', 8)->unique();
            $table->string('name', 40);
            $table->boolean('is_public');
            $table->string('white_player', 64)->index();
            $table->string('black_player', 64)->nullable()->index();
            $table->json('match');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['is_public', 'black_player', 'closed_at', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chess_rooms');
    }
};
