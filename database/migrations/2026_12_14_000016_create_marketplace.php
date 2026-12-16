<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_vendors', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('name', 120);
            $t->string('status')->default('pending');
            $t->timestamps();
            $t->unique(['organization_id', 'user_id']);
            $t->unique(['organization_id', 'id']);
        });
        Schema::create('market_offers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('vendor_id');
            $t->foreignId('event_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreign(['organization_id', 'vendor_id'])->references(['organization_id', 'id'])->on('market_vendors')->restrictOnDelete();
            $t->string('name', 120);
            $t->string('description', 700);
            $t->unsignedBigInteger('unit_price')->default(0);
            $t->string('currency', 3)->default('TZS');
            $t->unsignedInteger('stock');
            $t->string('status')->default('pending');
            $t->timestamps();
            $t->unique(['organization_id', 'id']);
            $t->index(['organization_id', 'status', 'id']);
        });
        Schema::create('market_reservations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('offer_id');
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->foreign(['organization_id', 'offer_id'])->references(['organization_id', 'id'])->on('market_offers')->restrictOnDelete();
            $t->string('request_key', 64)->unique();
            $t->string('public_code', 26)->unique();
            $t->unsignedInteger('quantity');
            $t->unsignedBigInteger('quoted_unit_price');
            $t->string('currency', 3);
            $t->string('status')->default('held');
            $t->timestamp('expires_at');
            $t->timestamps();
            $t->index(['organization_id', 'offer_id', 'status', 'expires_at'], 'market_reservations_offer_status');
            $t->index(['organization_id', 'user_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_reservations');
        Schema::dropIfExists('market_offers');
        Schema::dropIfExists('market_vendors');
    }
};
