<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_payments', fn (Blueprint $t) => $t->unique(['organization_id', 'id'], 'market_payments_tenant_id'));
        Schema::create('market_refunds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('payment_id');
            $t->foreign(['organization_id', 'payment_id'], 'market_refunds_tenant_payment')->references(['organization_id', 'id'])->on('market_payments')->restrictOnDelete();
            $t->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('ledger_transaction_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $t->string('provider_reference')->nullable()->unique();
            $t->string('status', 20);
            $t->timestamps();
            $t->unique(['organization_id', 'payment_id']);
            $t->index(['organization_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_refunds');
        Schema::table('market_payments', fn (Blueprint $t) => $t->dropUnique('market_payments_tenant_id'));
    }
};
