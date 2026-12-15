<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contributions', function (Blueprint $table) {
            $table->unsignedBigInteger('refunded_principal_minor')->default(0);
        });
        Schema::table('refunds', function (Blueprint $table) {
            $table->string('request_key', 80)->nullable();
            $table->string('provider_reference', 120)->nullable()->unique();
            $table->unique(['payment_intent_id', 'request_key'], 'refund_payment_request_unique');
        });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropUnique('refund_payment_request_unique');
            $table->dropUnique(['provider_reference']);
            $table->dropColumn(['request_key', 'provider_reference']);
        });
        Schema::table('contributions', function (Blueprint $table) {
            $table->dropColumn('refunded_principal_minor');
        });
    }
};
