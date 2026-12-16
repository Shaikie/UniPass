<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', fn (Blueprint $table) => $table->unsignedTinyInteger('required_approvals')->default(1));
        Schema::table('expense_approvals', fn (Blueprint $table) => $table->unsignedTinyInteger('stage')->default(1));
    }

    public function down(): void
    {
        if (DB::table('expenses')->where('required_approvals', '>', 1)->exists()
            || DB::table('expense_approvals')->where('stage', '>', 1)->exists()) {
            throw new RuntimeException('Restore a verified backup instead of dropping two-stage expense approval history.');
        }
        Schema::table('expense_approvals', fn (Blueprint $table) => $table->dropColumn('stage'));
        Schema::table('expenses', fn (Blueprint $table) => $table->dropColumn('required_approvals'));
    }
};
