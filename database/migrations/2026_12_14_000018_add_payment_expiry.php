<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_intents', function (Blueprint $t) {
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->index(['provider', 'status', 'expires_at'], 'payment_provider_expiry');
        });
    }

    public function down(): void
    {
        Schema::table('payment_intents', function (Blueprint $t) {
            $t->dropIndex('payment_provider_expiry');
            $t->dropColumn(['expires_at', 'confirmed_at']);
        });
    }
};
