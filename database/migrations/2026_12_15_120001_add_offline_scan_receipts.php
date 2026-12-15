<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('checkins', function (Blueprint $table) {
            $table->uuid('offline_scan_id')->nullable();
            $table->unique(['event_id', 'verifier_id', 'offline_scan_id'], 'checkin_offline_scan_unique');
        });
    }

    public function down(): void
    {
        Schema::table('checkins', function (Blueprint $table) {
            $table->dropUnique('checkin_offline_scan_unique');
            $table->dropColumn('offline_scan_id');
        });
    }
};
