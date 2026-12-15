<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leadership_positions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('leadership_term_id')->constrained()->restrictOnDelete();
            $table->foreignId('holder_id')->constrained('users')->restrictOnDelete();
            $table->string('name', 120);
            $table->timestamps();
            $table->unique(['organization_id', 'leadership_term_id', 'name'], 'unique_term_position');
        });
        Schema::create('formal_handovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('leadership_position_id')->constrained()->restrictOnDelete();
            $table->foreignId('from_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('to_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('status', 24);
            $table->text('transition_summary');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'leadership_position_id', 'status'], 'formal_handover_state');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('formal_handovers');
        Schema::dropIfExists('leadership_positions');
    }
};
