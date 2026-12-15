<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contribution_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('campaign_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20);
            $table->string('currency', 3);
            $table->char('request_hash', 64);
            $table->char('request_fingerprint', 64);
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'user_id', 'request_hash'], 'contribution_schedule_request');
            $table->index(['user_id', 'id']);
        });
        Schema::create('contribution_installments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('contribution_schedule_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3);
            $table->date('due_on');
            $table->unique(['contribution_schedule_id', 'sequence'], 'contribution_installment_sequence');
        });
        Schema::create('contribution_installment_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('contribution_installment_id')->constrained(indexName: 'contrib_attempt_installment_fk')->restrictOnDelete();
            $table->foreignId('contribution_id')->constrained()->restrictOnDelete()->unique();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contribution_installment_attempts');
        Schema::dropIfExists('contribution_installments');
        Schema::dropIfExists('contribution_schedules');
    }
};
