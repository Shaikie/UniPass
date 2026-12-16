<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sandbox_checkout_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->date('from_date');
            $table->date('to_date');
            $table->string('reference', 80);
            $table->string('snapshot', 64);
            $table->unsignedBigInteger('amount_minor');
            $table->string('status', 16)->default('requested');
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('ledger_transaction_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'reference'], 'sandbox_settlement_org_ref_key');
            $table->index(['organization_id', 'status', 'from_date', 'to_date'], 'sandbox_settlement_window_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sandbox_checkout_settlements');
    }
};
