<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fee_rules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('operation', 24);
            $t->unsignedSmallInteger('basis_points');
            $t->unsignedInteger('minimum_minor')->default(0);
            $t->string('payer', 16)->default('buyer');
            $t->timestamps();
            $t->unique(['organization_id', 'operation']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_rules');
    }
};
