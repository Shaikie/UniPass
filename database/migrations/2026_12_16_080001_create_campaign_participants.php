<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaign_participants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('campaign_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('reference', 26)->unique();
            $table->timestamps();
            $table->unique(['organization_id', 'campaign_id', 'user_id'], 'campaign_participant_account');
        });
        Schema::table('contributions', function (Blueprint $table): void {
            $table->index(['organization_id', 'campaign_id', 'user_id', 'status', 'anonymous'], 'contribution_participant_totals');
        });
    }

    public function down(): void
    {
        Schema::table('contributions', function (Blueprint $table): void {
            $table->dropIndex('contribution_participant_totals');
        });
        Schema::dropIfExists('campaign_participants');
    }
};
