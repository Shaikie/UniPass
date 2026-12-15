<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contribution_schedules', function (Blueprint $table) {
            $table->unsignedBigInteger('sandbox_auto_limit_minor')->nullable();
        });
        Schema::table('contribution_installments', function (Blueprint $table) {
            $table->index(['due_on', 'id'], 'contribution_due_date_idx');
        });
    }

    public function down(): void
    {
        Schema::table('contribution_installments', function (Blueprint $table) {
            $table->dropIndex('contribution_due_date_idx');
        });
        Schema::table('contribution_schedules', function (Blueprint $table) {
            $table->dropColumn('sandbox_auto_limit_minor');
        });
    }
};
