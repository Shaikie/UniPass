<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->char('event_key', 64)->nullable()->unique();
        });
        Schema::create('notice_email_outbox', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('notification_id')->constrained('notifications')->cascadeOnDelete()->unique();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->index(['delivered_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notice_email_outbox');
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropUnique(['event_key']);
            $table->dropColumn('event_key');
        });
    }
};
