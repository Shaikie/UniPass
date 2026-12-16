<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', fn (Blueprint $t) => $t->string('fee_type', 40)->default('general'));
        Schema::table('campaigns', fn (Blueprint $t) => $t->string('fee_type', 40)->default('general'));
        Schema::create('fee_rule_overrides', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('operation', 24);
            $t->string('scope', 20);
            $t->string('scope_code', 60);
            $t->unsignedSmallInteger('basis_points');
            $t->unsignedInteger('minimum_minor')->default(0);
            $t->string('payer', 16)->default('buyer');
            $t->timestamps();
            $t->unique(['organization_id', 'operation', 'scope', 'scope_code'], 'fee_override_match');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_rule_overrides');
        Schema::table('campaigns', fn (Blueprint $t) => $t->dropColumn('fee_type'));
        Schema::table('events', fn (Blueprint $t) => $t->dropColumn('fee_type'));
    }
};
