<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lieng_wagers', function (Blueprint $table) {
            $table->json('solo_hand')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lieng_wagers', function (Blueprint $table) {
            $table->dropColumn('solo_hand');
        });
    }
};
