<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', fn (Blueprint $table) => $table->json('branding')->nullable());
        Schema::create('academic_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('programme')->nullable();
            $table->text('study_year')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('academic_profiles')->exists() || DB::table('organizations')->whereNotNull('branding')->exists()) {
            throw new RuntimeException('Restore a reviewed backup rather than discarding branding or academic profile records.');
        }
        Schema::dropIfExists('academic_profiles');
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn('branding'));
    }
};
