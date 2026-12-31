<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lieng_rooms', function (Blueprint $table) {
            $table->id();
            $table->char('code', 8)->unique();
            $table->string('name', 40);
            $table->boolean('is_public');
            $table->unsignedBigInteger('stake');
            $table->json('members');
            $table->json('hand')->nullable();
            $table->timestamp('waiting_until')->nullable();
            $table->timestamps();
            $table->index(['is_public', 'waiting_until']);
        });
        Schema::create('lieng_wagers', function (Blueprint $table) {
            $table->id();
            $table->uuid('match_id');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('room_id')->nullable()->constrained('lieng_rooms')->nullOnDelete();
            $table->unsignedBigInteger('winner_id')->nullable();
            $table->unsignedBigInteger('reserved');
            $table->unsignedBigInteger('committed')->default(0);
            $table->unsignedBigInteger('payout')->default(0);
            $table->string('status', 12)->default('held');
            $table->timestamp('expires_at')->nullable();
            $table->unique(['match_id', 'user_id']);
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lieng_wagers');
        Schema::dropIfExists('lieng_rooms');
    }
};
