<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_promotions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('event_id')->constrained()->restrictOnDelete();
            $t->string('code', 32);
            $t->unsignedSmallInteger('basis_points');
            $t->unsignedInteger('max_orders');
            $t->timestamp('starts_at');
            $t->timestamp('expires_at');
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['event_id', 'code']);
        });
        Schema::create('ticket_promo_redemptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('ticket_promotion_id')->constrained()->restrictOnDelete();
            $t->foreignId('order_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('discount_minor');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_promo_redemptions');
        Schema::dropIfExists('ticket_promotions');
    }
};
