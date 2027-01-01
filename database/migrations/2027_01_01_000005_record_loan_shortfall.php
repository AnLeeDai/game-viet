<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lieng_loans', function (Blueprint $table) {
            // Older offers always matched the exact shortfall.
            $table->unsignedBigInteger('shortfall')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lieng_loans', function (Blueprint $table) {
            $table->dropColumn('shortfall');
        });
    }
};
