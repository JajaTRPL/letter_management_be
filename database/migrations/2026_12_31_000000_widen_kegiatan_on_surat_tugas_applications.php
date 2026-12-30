<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `kegiatan` accepts up to 1000 characters in the form and request rules, but
     * the column was varchar(255), so longer drafts failed with a server error.
     * Widening keeps every existing value as it is.
     */
    public function up(): void
    {
        Schema::table('surat_tugas_applications', function (Blueprint $table) {
            $table->string('kegiatan', 1000)->nullable()->change();
        });
    }

    /**
     * Left empty on purpose: narrowing back to 255 would fail, or cut data,
     * once longer values are stored.
     */
    public function down(): void
    {
    }
};
