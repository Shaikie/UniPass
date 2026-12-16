<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Require a working application key before alteration or backfill.
        Crypt::encryptString('registration-number-upgrade');
        if (Schema::hasIndex('student_verifications', ['institution', 'student_number'])) {
            Schema::table('student_verifications', fn (Blueprint $table) => $table->dropIndex(['institution', 'student_number']));
        }
        Schema::table('student_verifications', fn (Blueprint $table) => $table->text('student_number')->change());
        DB::transaction(function (): void {
            foreach (DB::table('student_verifications')->select(['id', 'student_number'])->lazyById(200) as $row) {
                $value = (string) $row->student_number;
                try {
                    // Laravel may not have recorded the migration after an interrupted deploy.
                    Crypt::decryptString($value);
                } catch (DecryptException) {
                    if (mb_strlen($value, 'UTF-8') > 120) {
                        throw new RuntimeException('Could not read an existing encrypted registration number. Check the application key before retrying.');
                    }
                    DB::table('student_verifications')->where('id', $row->id)->update(['student_number' => Crypt::encryptString($value)]);
                }
            }
        });
    }

    public function down(): void
    {
        if (DB::table('student_verifications')->exists()) {
            throw new RuntimeException('Restore a reviewed backup instead of writing private registration numbers as plaintext.');
        }
        Schema::table('student_verifications', fn (Blueprint $table) => $table->string('student_number', 120)->change());
        Schema::table('student_verifications', fn (Blueprint $table) => $table->index(['institution', 'student_number']));
    }
};
