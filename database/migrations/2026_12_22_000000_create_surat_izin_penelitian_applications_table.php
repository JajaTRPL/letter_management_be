<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Surat Permohonan Izin Penelitian dan Pengambilan Data untuk Proyek Akhir.
 *
 * Creates ONE new table and touches no existing table: no ALTER, no data
 * change. Foreign keys only point from this table to users and
 * mahasiswa_profiles. down() drops only this table.
 */
return new class extends Migration
{
    private const TABLE = 'surat_izin_penelitian_applications';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mahasiswa_profile_id')->nullable()->constrained('mahasiswa_profiles')->nullOnDelete();

            // Recipient (Kepada) block.
            $table->string('nama_penerima')->nullable();
            $table->string('jabatan_penerima')->nullable();
            $table->string('nama_instansi')->nullable();
            $table->text('alamat_jalan')->nullable();
            $table->string('alamat_kelurahan')->nullable();
            $table->string('alamat_kecamatan')->nullable();
            $table->string('alamat_kota_kabupaten')->nullable();
            $table->string('alamat_provinsi')->nullable();
            $table->string('kode_pos', 20)->nullable();

            // Research / proyek akhir data.
            $table->text('objek_penelitian')->nullable();
            $table->text('judul_proyek_akhir')->nullable();
            $table->string('dosen_pembimbing')->nullable();
            $table->date('tgl_mulai')->nullable();
            $table->date('tgl_selesai')->nullable();
            $table->text('data_dibutuhkan')->nullable();

            // Letter number entered by Tendik at approval.
            $table->string('nomor_surat')->nullable();

            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status')->default('Draft');
            $table->text('revision_note')->nullable();
            $table->text('rejection_reason')->nullable();

            // Workflow actor + timestamp columns (same as Surat Tugas).
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('tendik_approved_at')->nullable();
            $table->foreignId('tendik_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('kaprodi_approved_at')->nullable();
            $table->foreignId('kaprodi_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('kadep_approved_at')->nullable();
            $table->foreignId('kadep_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revised_at')->nullable();
            $table->foreignId('revised_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('student_reviewed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('submitted_at');
            $table->index('assigned_to');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
