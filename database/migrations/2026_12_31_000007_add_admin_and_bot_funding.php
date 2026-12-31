<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false);
            $table->timestamp('blocked_at')->nullable();
        });
        DB::statement('CREATE UNIQUE INDEX users_single_admin ON users (is_admin) WHERE is_admin');
        Schema::table('lieng_wagers', function (Blueprint $table) {
            $table->smallInteger('bot_count')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('lieng_wagers', fn (Blueprint $table) => $table->dropColumn('bot_count'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['is_admin', 'blocked_at']));
    }
};
