<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('title');
            $t->string('slug');
            $t->text('description')->nullable();
            $t->string('status')->default('draft');
            $t->string('visibility')->default('public');
            $t->string('venue')->nullable();
            $t->timestamp('starts_at');
            $t->timestamp('ends_at');
            $t->unsignedInteger('capacity')->nullable();
            $t->string('currency', 3)->default('TZS');
            $t->timestamps();
            $t->unique(['organization_id', 'slug']);
            $t->index(['organization_id', 'status', 'starts_at']);
        });

        Schema::create('ticket_categories', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->constrained()->restrictOnDelete();
            $t->string('name');
            $t->unsignedBigInteger('price_minor')->default(0);
            $t->string('currency', 3)->default('TZS');
            $t->unsignedInteger('inventory');
            $t->unsignedInteger('sold')->default(0);
            $t->unsignedInteger('per_order_limit')->default(10);
            $t->timestamp('sales_start')->nullable();
            $t->timestamp('sales_end')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });

        Schema::create('orders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('event_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('public_id')->unique();
            $t->string('status')->default('pending');
            $t->unsignedBigInteger('subtotal_minor')->default(0);
            $t->unsignedBigInteger('fee_minor')->default(0);
            $t->unsignedBigInteger('total_minor')->default(0);
            $t->string('currency', 3)->default('TZS');
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'status']);
        });

        Schema::create('order_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained()->restrictOnDelete();
            $t->foreignId('ticket_category_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('quantity');
            $t->unsignedBigInteger('unit_price_minor');
            $t->unsignedBigInteger('total_minor');
            $t->timestamps();
        });

        Schema::create('campaigns', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('title');
            $t->text('description')->nullable();
            $t->unsignedBigInteger('target_minor')->nullable();
            $t->unsignedBigInteger('fixed_amount_minor')->nullable();
            $t->string('currency', 3)->default('TZS');
            $t->string('status')->default('draft');
            $t->timestamp('deadline')->nullable();
            $t->boolean('allow_anonymous')->default(true);
            $t->timestamps();
        });

        Schema::create('contributions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('campaign_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedBigInteger('amount_minor');
            $t->string('currency', 3)->default('TZS');
            $t->string('status')->default('pending');
            $t->boolean('anonymous')->default(false);
            $t->string('public_id')->unique();
            $t->timestamps();
        });

        Schema::create('payment_intents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('contribution_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('idempotency_key')->unique();
            $t->string('provider')->default('sandbox');
            $t->string('provider_reference')->nullable()->unique();
            $t->string('status')->default('pending');
            $t->unsignedBigInteger('amount_minor');
            $t->unsignedBigInteger('fee_minor')->default(0);
            $t->unsignedBigInteger('provider_cost_minor')->default(0);
            $t->unsignedBigInteger('net_minor')->default(0);
            $t->string('currency', 3)->default('TZS');
            $t->json('metadata')->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'status']);
        });

        Schema::create('payment_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payment_intent_id')->constrained()->restrictOnDelete();
            $t->string('event_key')->unique();
            $t->string('event_type');
            $t->json('payload');
            $t->timestamp('received_at');
            $t->timestamps();
        });

        Schema::create('tickets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('event_id')->constrained()->restrictOnDelete();
            $t->foreignId('order_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('public_id')->unique();
            $t->string('secret_hash');
            $t->string('status')->default('valid');
            $t->timestamp('used_at')->nullable();
            $t->string('used_gate')->nullable();
            $t->timestamps();
            $t->index(['event_id', 'status']);
        });

        Schema::create('checkins', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('event_id')->constrained()->restrictOnDelete();
            $t->foreignId('ticket_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('verifier_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('gate')->nullable();
            $t->string('result');
            $t->string('token_fingerprint')->nullable();
            $t->timestamp('scanned_at');
            $t->timestamps();
            $t->index(['event_id', 'scanned_at']);
        });

        Schema::create('ledger_accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('code');
            $t->string('name');
            $t->string('type');
            $t->string('currency', 3)->default('TZS');
            $t->timestamps();
            $t->unique(['organization_id', 'code']);
        });

        Schema::create('ledger_transactions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('reference')->unique();
            $t->string('description');
            $t->timestamp('posted_at');
            $t->timestamps();
        });

        Schema::create('ledger_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('ledger_transaction_id')->constrained()->restrictOnDelete();
            $t->foreignId('ledger_account_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('amount_minor');
            $t->string('direction');
            $t->string('currency', 3)->default('TZS');
            $t->timestamps();
            $t->index(['ledger_transaction_id', 'direction']);
        });

        Schema::create('idempotency_keys', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('key');
            $t->string('operation');
            $t->unsignedSmallInteger('response_code')->nullable();
            $t->json('response_body')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'key', 'operation']);
        });
    }

    public function down(): void
    {
        foreach (['idempotency_keys', 'ledger_entries', 'ledger_transactions', 'ledger_accounts', 'checkins', 'contributions', 'campaigns', 'tickets', 'payment_events', 'payment_intents', 'order_items', 'orders', 'ticket_categories', 'events'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
