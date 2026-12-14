<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', fn (Blueprint $t) => $t->boolean('attendance_certificates')->default(false));
        Schema::create('attendance_certificates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('event_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('public_code', 64)->unique();
            $t->string('event_title');
            $t->string('recipient_name');
            $t->string('issuer_name');
            $t->timestamp('event_date');
            $t->timestamp('issued_at');
            $t->timestamp('revoked_at')->nullable();
            $t->unique(['event_id', 'user_id'], 'certificate_unique_attendee');
            $t->index(['organization_id', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_certificates');
        Schema::table('events', fn (Blueprint $t) => $t->dropColumn('attendance_certificates'));
    }
};
