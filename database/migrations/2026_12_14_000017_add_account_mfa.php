<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->text('mfa_secret')->nullable();
            $t->json('mfa_recovery_hashes')->nullable();
            $t->unsignedBigInteger('mfa_last_step')->nullable();
            $t->timestamp('mfa_enabled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['mfa_secret', 'mfa_recovery_hashes', 'mfa_last_step', 'mfa_enabled_at']));
    }
};
