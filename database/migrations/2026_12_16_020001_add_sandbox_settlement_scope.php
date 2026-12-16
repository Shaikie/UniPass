<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sandbox_checkout_settlements', function (Blueprint $table) {
            $table->string('scope', 16)->default('checkout');
            $table->index(['organization_id', 'scope', 'status', 'from_date', 'to_date'], 'sandbox_settlement_scope_idx');
        });
    }

    public function down(): void
    {
        Schema::table('sandbox_checkout_settlements', function (Blueprint $table) {
            $table->dropIndex('sandbox_settlement_scope_idx');
            $table->dropColumn('scope');
        });
    }
};
