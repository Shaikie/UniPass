<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permissions', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('guard_name');
            $t->timestamps();
            $t->unique(['name', 'guard_name']);
        });
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->string('name');
            $t->string('guard_name');
            $t->timestamps();
            $t->unique(['organization_id', 'name', 'guard_name']);
            $t->unique(['organization_id', 'id']);
        });
        Schema::create('role_has_permissions', function (Blueprint $t) {
            $t->foreignId('role_id')->constrained()->cascadeOnDelete();
            $t->foreignId('permission_id')->constrained()->cascadeOnDelete();
            $t->primary(['role_id', 'permission_id']);
        });
        Schema::create('role_assignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('role_id');
            $t->unsignedBigInteger('term_id')->nullable();
            $t->timestamp('starts_at');
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
            $t->foreign(['organization_id', 'role_id'])->references(['organization_id', 'id'])->on('roles')->restrictOnDelete();
            $t->foreign(['organization_id', 'term_id'])->references(['organization_id', 'id'])->on('leadership_terms')->restrictOnDelete();
            $t->index(['organization_id', 'user_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        foreach (['role_assignments', 'role_has_permissions', 'roles', 'permissions'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
