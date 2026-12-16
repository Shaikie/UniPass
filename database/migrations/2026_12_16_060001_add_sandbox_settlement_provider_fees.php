<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sandbox_checkout_settlements', function (Blueprint $table) {
            $table->unsignedBigInteger('provider_fee_minor')->default(0);
            $table->json('provider_fee_breakdown')->nullable();
            $table->foreignId('provider_fee_transaction_id')->nullable();
            $table->unique('provider_fee_transaction_id', 'sandbox_settlement_fee_tx_unique');
            $table->foreign('provider_fee_transaction_id', 'sandbox_settlement_fee_tx_fk')->references('id')->on('ledger_transactions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sandbox_checkout_settlements', function (Blueprint $table) {
            $table->dropForeign(DB::getDriverName() === 'sqlite' ? ['provider_fee_transaction_id'] : 'sandbox_settlement_fee_tx_fk');
            $table->dropUnique('sandbox_settlement_fee_tx_unique');
            $table->dropColumn(['provider_fee_minor', 'provider_fee_breakdown', 'provider_fee_transaction_id']);
        });
    }
};
