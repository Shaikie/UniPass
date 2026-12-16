<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_webhook_subscriptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('destination', 64);
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'destination']);
        });

        Schema::create('partner_webhook_deliveries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('subscription_id')->constrained('partner_webhook_subscriptions')->restrictOnDelete();
            $t->foreignId('event_id')->constrained()->restrictOnDelete();
            $t->string('public_id', 26)->unique();
            $t->json('event_snapshot');
            $t->string('status', 16)->default('queued');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('due_at');
            $t->string('lease', 36)->nullable();
            $t->unsignedSmallInteger('last_http_status')->nullable();
            $t->timestamps();
            $t->unique(['subscription_id', 'event_id']);
            $t->index(['status', 'due_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_webhook_deliveries');
        Schema::dropIfExists('partner_webhook_subscriptions');
    }
};
