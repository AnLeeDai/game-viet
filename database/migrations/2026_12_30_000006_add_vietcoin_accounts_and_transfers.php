<?php

use App\Models\VietcoinAccount;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vietcoin_accounts', function (Blueprint $table) {
            $table->char('number', 12)->primary();
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
        });

        DB::table('users')->select('id')->eachById(function (stdClass $user): void {
            VietcoinAccount::numberFor((int) $user->id);
        });

        Schema::create('vietcoin_transfers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('request_id');
            // Keep the parties visible in statements after an account is closed.
            $table->unsignedBigInteger('sender_id');
            $table->string('sender_name');
            $table->char('sender_account', 12);
            $table->unsignedBigInteger('recipient_id');
            $table->string('recipient_name');
            $table->char('recipient_account', 12);
            $table->unsignedBigInteger('amount');
            $table->string('note', 140)->nullable();
            $table->timestamps();
            $table->unique(['sender_id', 'request_id']);
        });

        Schema::table('vietcoin_entries', function (Blueprint $table) {
            $table->foreignUuid('transfer_id')->nullable()->constrained('vietcoin_transfers');
        });
    }

    public function down(): void
    {
        Schema::table('vietcoin_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('transfer_id');
        });
        Schema::dropIfExists('vietcoin_transfers');
        Schema::dropIfExists('vietcoin_accounts');
    }
};
