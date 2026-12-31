<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vietcoin_entries', function (Blueprint $table) {
            $table->json('counterparty')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vietcoin_entries', function (Blueprint $table) {
            $table->dropColumn('counterparty');
        });
    }
};
