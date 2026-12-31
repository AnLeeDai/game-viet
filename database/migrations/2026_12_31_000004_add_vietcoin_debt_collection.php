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
            $table->unsignedBigInteger('vietcoin_debt_credit_id')->nullable()->index();
        });
        $borrowers = DB::table('lieng_loans')->where('status', 'active')->whereNotNull('borrower_id')
            ->whereNotNull('lender_id')->distinct()->pluck('borrower_id');
        foreach ($borrowers as $borrower) {
            $lastCredit = DB::table('vietcoin_entries as entry')->where('entry.user_id', $borrower)->where('entry.delta', '>', 0)
                ->whereNotExists(fn ($loan) => $loan->selectRaw('1')->from('lieng_loans')
                    ->whereColumn('lieng_loans.disbursement_id', 'entry.transfer_id'))
                ->max('entry.id');
            DB::table('users')->where('id', $borrower)->update(['vietcoin_debt_credit_id' => $lastCredit]);
        }
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('vietcoin_debt_credit_id'));
    }
};
