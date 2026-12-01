<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penghitung lamaran ulang tutor. Aditif saja: tidak ada kolom lama yang
 * diubah atau dihapus. Kolom teacher_rejection_streak dan
 * last_teacher_rejection_at sudah ada sejak 2026_07_27_000500 tetapi belum
 * pernah ditulis; migrasi ini tidak menduplikasinya.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'teacher_submission_count')) {
                $table->unsignedSmallInteger('teacher_submission_count')->default(1)->index();
            }
            if (! Schema::hasColumn('users', 'teacher_resubmitted_at')) {
                $table->timestamp('teacher_resubmitted_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'teacher_submission_count')) {
                $table->dropIndex(['teacher_submission_count']);
                $table->dropColumn('teacher_submission_count');
            }
            if (Schema::hasColumn('users', 'teacher_resubmitted_at')) {
                $table->dropColumn('teacher_resubmitted_at');
            }
        });
    }
};
