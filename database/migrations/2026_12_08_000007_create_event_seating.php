<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_seats', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->constrained()->restrictOnDelete();
            $t->foreignId('seat_id')->constrained()->restrictOnDelete();
            $t->string('status')->default('available');
            $t->timestamps();
            $t->unique(['event_id', 'seat_id']);
            $t->index(['event_id', 'status']);
        });
        Schema::create('seat_holds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->constrained()->restrictOnDelete();
            $t->foreignId('event_seat_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('hold_key')->unique();
            $t->string('status')->default('held');
            $t->timestamp('expires_at');
            $t->timestamps();
            $t->unique(['event_seat_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seat_holds');
        Schema::dropIfExists('event_seats');
    }
};
