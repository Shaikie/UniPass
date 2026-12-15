<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_reservations', function (Blueprint $table) {
            $table->unique(['organization_id', 'id'], 'market_reservations_tenant_id');
            $table->boolean('sandbox_checkout_required')->default(false);
        });
        Schema::create('market_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('reservation_id');
            $table->foreign(['organization_id', 'reservation_id'], 'market_payments_tenant_reservation')->references(['organization_id', 'id'])->on('market_reservations')->restrictOnDelete();
            $table->foreignId('ledger_transaction_id')->unique()->constrained()->restrictOnDelete();
            $table->string('idempotency_key', 64)->unique();
            $table->string('provider_reference')->unique();
            $table->string('provider', 30);
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3);
            $table->timestamps();
            $table->unique(['organization_id', 'reservation_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_payments');
        Schema::table('market_reservations', function (Blueprint $table) {
            $table->dropUnique('market_reservations_tenant_id');
            $table->dropColumn('sandbox_checkout_required');
        });
    }
};
