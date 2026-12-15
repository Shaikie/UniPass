<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_waitlist', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('ticket_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20);
            $table->unsignedInteger('quantity');
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['ticket_category_id', 'status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_waitlist');
    }
};
