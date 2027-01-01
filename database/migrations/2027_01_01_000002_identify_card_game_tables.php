<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['lieng_rooms', 'lieng_wagers'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('game', 12)->default('lieng');
            });
        }
    }

    public function down(): void
    {
        foreach (['lieng_rooms', 'lieng_wagers'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('game'));
        }
    }
};
