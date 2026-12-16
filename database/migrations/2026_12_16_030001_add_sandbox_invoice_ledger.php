<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('institution_plan_invoices', function (Blueprint $table) {
            $table->foreignId('ledger_transaction_id')->nullable()->unique()->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('institution_plan_invoices', function (Blueprint $table) {
            $table->dropForeign(['ledger_transaction_id']);
            $table->dropUnique(['ledger_transaction_id']);
            $table->dropColumn('ledger_transaction_id');
        });
    }
};
