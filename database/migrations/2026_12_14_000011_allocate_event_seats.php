<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seat_holds', function (Blueprint $table) {
            $table->index(['event_seat_id', 'status', 'expires_at'], 'seat_holds_expiry_index');
        });
        Schema::table('seat_holds', function (Blueprint $table) {
            $table->dropUnique(['event_seat_id', 'status']);
        });
        Schema::table('event_seats', function (Blueprint $table) {
            $table->foreignId('ticket_id')->nullable()->unique()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('event_seats', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ticket_id');
        });
        // Preserve historical holds rather than restoring the old uniqueness rule.
    }
};
