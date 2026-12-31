<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lieng_loans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('room_id')->nullable()->constrained('lieng_rooms')->nullOnDelete();
            $table->foreignId('lender_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('borrower_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('lender_name');
            $table->string('borrower_name');
            $table->char('room_code', 8);
            $table->unsignedBigInteger('amount');
            $table->string('status', 12);
            $table->foreignUuid('disbursement_id')->nullable()->constrained('vietcoin_transfers');
            $table->foreignUuid('repayment_id')->nullable()->constrained('vietcoin_transfers');
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['room_id', 'status', 'expires_at']);
            $table->index(['lender_id', 'status']);
            $table->index(['borrower_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lieng_loans');
    }
};
