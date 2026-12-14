<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_keys', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('public_id', 26)->unique();
            $t->string('label', 120);
            $t->string('secret_hash', 64);
            $t->timestamp('created_at');
            $t->timestamp('expires_at');
            $t->timestamp('revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_keys');
    }
};
