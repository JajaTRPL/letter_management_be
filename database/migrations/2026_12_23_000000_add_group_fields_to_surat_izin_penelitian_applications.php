<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only: a Surat Izin Penelitian can now be filed for a group.
 * Existing rows become 'individu' with no members and no ethical clearance,
 * so their letters, previews and source hashes stay exactly as they were.
 */
return new class extends Migration
{
    private const TABLE = 'surat_izin_penelitian_applications';

    public function up(): void
    {
        Schema::table(self::TABLE, function (Blueprint $table) {
            if (!Schema::hasColumn(self::TABLE, 'jenis_pengajuan')) {
                $table->string('jenis_pengajuan', 20)->default('individu')->after('mahasiswa_profile_id');
            }
        });

        Schema::table(self::TABLE, function (Blueprint $table) {
            if (!Schema::hasColumn(self::TABLE, 'anggota_kelompok')) {
                $table->json('anggota_kelompok')->nullable()->after('jenis_pengajuan');
            }
        });

        Schema::table(self::TABLE, function (Blueprint $table) {
            if (!Schema::hasColumn(self::TABLE, 'ethical_clearance')) {
                $table->boolean('ethical_clearance')->default(false)->after('anggota_kelompok');
            }
        });
    }

    public function down(): void
    {
        Schema::table(self::TABLE, function (Blueprint $table) {
            $columns = array_values(array_filter(
                ['ethical_clearance', 'anggota_kelompok', 'jenis_pengajuan'],
                fn (string $column) => Schema::hasColumn(self::TABLE, $column),
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
