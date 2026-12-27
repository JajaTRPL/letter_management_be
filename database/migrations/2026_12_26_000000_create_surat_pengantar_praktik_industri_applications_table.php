<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Surat Pengantar Praktik Industri (individu + kelompok). Adds one new table
 * only; no existing table or column is changed.
 */
return new class extends Migration
{
    private const TABLE = 'surat_pengantar_praktik_industri_applications';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            // The table name is long, so index names are given explicitly to
            // stay inside PostgreSQL's 63-character limit.
            $table->foreignId('user_id')->constrained(indexName: 'sppi_user_fk')->cascadeOnDelete();
            $table->foreignId('mahasiswa_profile_id')->nullable()->constrained('mahasiswa_profiles', indexName: 'sppi_mahasiswa_profile_fk')->nullOnDelete();

            $table->string('jenis_pengajuan', 20)->default('individu');
            $table->json('anggota_kelompok')->nullable();

            // Recipient (Kepada) block.
            $table->string('nama_penerima')->nullable();
            $table->string('jabatan_penerima')->nullable();
            $table->string('nama_perusahaan')->nullable();
            $table->text('alamat_jalan')->nullable();
            $table->string('alamat_kelurahan')->nullable();
            $table->string('alamat_kecamatan')->nullable();
            $table->string('alamat_kota_kabupaten')->nullable();
            $table->string('alamat_provinsi')->nullable();
            $table->string('kode_pos', 20)->nullable();

            // Praktik industri data.
            $table->string('peran')->nullable();
            $table->string('dosen_pembimbing_dpa')->nullable();
            $table->date('tgl_mulai')->nullable();
            $table->date('tgl_selesai')->nullable();

            // Letter number entered by Tendik at approval.
            $table->string('nomor_surat_pengantar')->nullable();

            $table->foreignId('assigned_to')->nullable()->constrained('users', indexName: 'sppi_assigned_to_fk')->nullOnDelete();
            $table->string('status')->default('Draft');
            $table->text('revision_note')->nullable();
            $table->text('rejection_reason')->nullable();

            // Workflow actor + timestamp columns.
            $table->timestamp('submitted_at')->nullable();
            foreach (['tendik_approved', 'kaprodi_approved', 'kadep_approved', 'revised', 'rejected'] as $action) {
                $table->timestamp("{$action}_at")->nullable();
                $table->foreignId("{$action}_by")->nullable()->constrained('users', indexName: "sppi_{$action}_by_fk")->nullOnDelete();
            }
            $table->timestamp('student_reviewed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index('status', 'sppi_status_idx');
            $table->index('submitted_at', 'sppi_submitted_at_idx');
            $table->index('assigned_to', 'sppi_assigned_to_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
