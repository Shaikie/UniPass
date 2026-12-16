<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seats', function (Blueprint $table): void {
            $table->string('row_code', 32)->nullable();
            $table->unsignedSmallInteger('row_position')->nullable();
            $table->unique(['venue_layout_id', 'row_code', 'row_position'], 'seat_layout_row_position');
        });
        Schema::table('seat_holds', function (Blueprint $table): void {
            $table->unique(['reservation_id', 'event_seat_id'], 'reservation_seat_pair');
        });
        Schema::table('seat_holds', function (Blueprint $table): void {
            $table->dropUnique(['reservation_id']);
        });
    }

    public function down(): void
    {
        // Roll back only after all multi-seat reservations have been migrated or archived.
        Schema::table('seat_holds', function (Blueprint $table): void {
            $table->unique(['reservation_id']);
        });
        Schema::table('seat_holds', function (Blueprint $table): void {
            $table->dropUnique('reservation_seat_pair');
        });
        Schema::table('seats', function (Blueprint $table): void {
            $table->dropUnique('seat_layout_row_position');
            $table->dropColumn(['row_code', 'row_position']);
        });
    }
};
