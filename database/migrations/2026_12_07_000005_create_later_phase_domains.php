<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('venue_layouts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('name');
            $t->string('venue');
            $t->json('layout');
            $t->timestamps();
        });
        Schema::create('seats', function (Blueprint $t) {
            $t->id();
            $t->foreignId('venue_layout_id')->constrained()->restrictOnDelete();
            $t->string('label');
            $t->string('section')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['venue_layout_id', 'label']);
        });
        Schema::create('reservations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('event_id')->constrained()->restrictOnDelete();
            $t->foreignId('ticket_category_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('status')->default('held');
            $t->unsignedInteger('quantity');
            $t->string('hold_key')->unique();
            $t->timestamp('expires_at');
            $t->timestamps();
            $t->index(['event_id', 'status', 'expires_at']);
        });
        Schema::create('refunds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('payment_intent_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('amount_minor');
            $t->string('currency', 3)->default('TZS');
            $t->string('status')->default('requested');
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('expenses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->string('description');
            $t->unsignedBigInteger('amount_minor');
            $t->string('currency', 3)->default('TZS');
            $t->string('status')->default('draft');
            $t->timestamps();
        });
        Schema::create('expense_approvals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('expense_id')->constrained()->restrictOnDelete();
            $t->foreignId('approver_id')->constrained('users')->restrictOnDelete();
            $t->string('decision');
            $t->text('note')->nullable();
            $t->timestamp('decided_at');
            $t->timestamps();
            $t->unique(['expense_id', 'approver_id']);
        });
        Schema::create('settlements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('provider');
            $t->string('reference')->unique();
            $t->unsignedBigInteger('amount_minor');
            $t->string('currency', 3)->default('TZS');
            $t->string('status')->default('pending');
            $t->timestamp('settled_at')->nullable();
            $t->timestamps();
        });
        Schema::create('handovers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('from_user_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('to_user_id')->constrained('users')->restrictOnDelete();
            $t->string('status')->default('draft');
            $t->json('payload')->nullable();
            $t->timestamp('accepted_at')->nullable();
            $t->timestamps();
        });
        Schema::create('notification_preferences', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('channel');
            $t->boolean('enabled')->default(true);
            $t->timestamps();
            $t->unique(['user_id', 'channel']);
        });
        Schema::create('documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('path');
            $t->string('mime');
            $t->unsignedBigInteger('size');
            $t->string('sha256', 64);
            $t->timestamps();
        });
        Schema::create('plans', function (Blueprint $t) {
            $t->id();
            $t->string('code')->unique();
            $t->string('name');
            $t->json('features');
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('subscriptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('plan_id')->constrained()->restrictOnDelete();
            $t->string('status')->default('active');
            $t->timestamp('starts_at');
            $t->timestamp('ends_at')->nullable();
            $t->timestamps();
        });
        Schema::create('usage_metrics', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('metric');
            $t->unsignedBigInteger('value')->default(0);
            $t->date('period');
            $t->timestamps();
            $t->unique(['organization_id', 'metric', 'period']);
        });
    }

    public function down(): void
    {
        foreach (['usage_metrics', 'subscriptions', 'plans', 'documents', 'notification_preferences', 'handovers', 'settlements', 'expense_approvals', 'expenses', 'refunds', 'reservations', 'seats', 'venue_layouts'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
