<?php

namespace App\Models;

use App\Models\Concerns\TrimsLetterApiRelations;
use App\Support\LetterWorkflowStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SuratPengantarMagangApplication extends Model
{
    use HasFactory;
    use TrimsLetterApiRelations;

    public const STATUS_DRAFT = LetterWorkflowStatus::DRAFT;
    public const STATUS_SUBMITTED = LetterWorkflowStatus::SUBMITTED;
    public const STATUS_REVISION = LetterWorkflowStatus::REVISION;
    public const STATUS_REJECTED = LetterWorkflowStatus::REJECTED;
    public const STATUS_APPROVED_TENDIK = LetterWorkflowStatus::APPROVED_TENDIK;
    public const STATUS_APPROVED_KAPRODI = LetterWorkflowStatus::APPROVED_KAPRODI;
    public const STATUS_READY_FOR_STUDENT_REVIEW = LetterWorkflowStatus::READY_FOR_STUDENT_REVIEW;
    public const STATUS_COMPLETED = LetterWorkflowStatus::COMPLETED;
    public const STATUS_CANCELLED = LetterWorkflowStatus::CANCELLED;
    public const LETTER_TYPE = 'surat-pengantar-magang';

    public const STATUSES = LetterWorkflowStatus::ALL;

    public const JENIS_INDIVIDU = 'individu';
    public const JENIS_KELOMPOK = 'kelompok';
    public const JENIS_PENGAJUAN = [self::JENIS_INDIVIDU, self::JENIS_KELOMPOK];

    /** Members added on top of the applicant (the applicant is always row 1). */
    public const MAX_ANGGOTA_TAMBAHAN = 10;

    protected $attributes = [
        'jenis_pengajuan' => self::JENIS_INDIVIDU,
    ];

    protected $fillable = [
        'user_id',
        'mahasiswa_profile_id',
        'jenis_pengajuan',
        'anggota_kelompok',
        'nama_penerima',
        'jabatan_penerima',
        'nama_perusahaan',
        'alamat_perusahaan',
        'alamat_jalan',
        'alamat_kelurahan',
        'alamat_kecamatan',
        'alamat_kota_kabupaten',
        'alamat_provinsi',
        'kode_pos',
        'peran',
        'rentang_tanggal',
        'tgl_mulai',
        'tgl_selesai',
        'dosen_pembimbing_dpa',
        'nomor_surat',
        'nomor_surat_pengantar',
        'nomor_surat_tugas',
        'assigned_to',
        'status',
        'revision_note',
        'rejection_reason',
        'submitted_at',
        'tendik_approved_at',
        'tendik_approved_by',
        'kaprodi_approved_at',
        'kaprodi_approved_by',
        'kadep_approved_at',
        'kadep_approved_by',
        'revised_at',
        'revised_by',
        'rejected_at',
        'rejected_by',
        'student_reviewed_at',
        'completed_at',
    ];

    protected $casts = [
        'anggota_kelompok' => 'array',
        'submitted_at' => 'datetime',
        'tgl_mulai' => 'date:Y-m-d',
        'tgl_selesai' => 'date:Y-m-d',
        'tendik_approved_at' => 'datetime',
        'kaprodi_approved_at' => 'datetime',
        'kadep_approved_at' => 'datetime',
        'revised_at' => 'datetime',
        'rejected_at' => 'datetime',
        'student_reviewed_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    /**
     * Address parts the letter template already separates with ", ".
     */
    public const ADDRESS_PART_FIELDS = [
        'alamat_jalan',
        'alamat_kelurahan',
        'alamat_kecamatan',
        'alamat_kota_kabupaten',
        'alamat_provinsi',
        'kode_pos',
    ];

    protected static function booted(): void
    {
        // Clean what users type on every save so the stored data, the detail
        // page and the letter all agree (no ",," or "Yth. Yth.").
        static::saving(function (self $application): void {
            foreach (self::ADDRESS_PART_FIELDS as $field) {
                if ($application->isDirty($field) && $application->getAttribute($field) !== null) {
                    $application->setAttribute($field, self::cleanAddressPart($application->getAttribute($field)));
                }
            }

            if ($application->isDirty('alamat_perusahaan') && $application->getAttribute('alamat_perusahaan') !== null) {
                $application->setAttribute(
                    'alamat_perusahaan',
                    self::cleanComposedAddress($application->getAttribute('alamat_perusahaan')),
                );
            }

            if ($application->isDirty('jabatan_penerima') && $application->getAttribute('jabatan_penerima') !== null) {
                $application->setAttribute(
                    'jabatan_penerima',
                    self::cleanJabatanPenerima($application->getAttribute('jabatan_penerima')),
                );
            }
        });
    }

    /**
     * The template already puts separators (", ") after each address part, so
     * strip separators typed at the end of a value ("Kec. Sukasari,").
     */
    public static function cleanAddressPart(mixed $value): string
    {
        return rtrim(trim((string) $value), " \t\n\r\0\x0B,;");
    }

    /**
     * Tidy the one-line company address: ",," -> ",", "Kec. Kec. X" -> "Kec. X",
     * "Kel. Kel. X" -> "Kel. X", no trailing comma. Mirrors
     * cleanComposedAddress in the frontend's shared/formatters.ts.
     */
    public static function cleanComposedAddress(mixed $value): string
    {
        $value = (string) $value;
        $value = (string) preg_replace('/\s*,(\s*,)+/u', ',', $value);
        $value = (string) preg_replace('/\bKec\.\s*(?=kec(amatan)?\b)/iu', '', $value);
        $value = (string) preg_replace('/\bKel\.\s*(?=(kel(urahan)?|desa|ds)\b)/iu', '', $value);
        $value = (string) preg_replace('/\s{2,}/u', ' ', $value);

        return rtrim(trim($value), " \t\n\r\0\x0B,;");
    }

    /**
     * The template already writes "Yth." before the recipient title, so drop a
     * "Yth." typed at the start ("Yth.Executive ..." / "Yth. Kepala ...").
     */
    public static function cleanJabatanPenerima(mixed $value): string
    {
        return trim((string) preg_replace('/^(yth\.?\s*)+/i', '', trim((string) $value)));
    }

    public function isKelompok(): bool
    {
        return $this->getAttribute('jenis_pengajuan') === self::JENIS_KELOMPOK;
    }

    /**
     * Snapshot of the extra group members (applicant excluded), in the order
     * they were added.
     *
     * @return list<array{nim: string, nama: string, prodi: string, kode_prodi?: string|null}>
     */
    public function anggotaKelompok(): array
    {
        if (!$this->isKelompok()) {
            return [];
        }

        $members = $this->getAttribute('anggota_kelompok');

        // Render/hash snapshots are built with newInstance($raw attributes),
        // which runs the stored JSON string through the array cast again and
        // double-encodes it. Unwrap until we reach the list.
        for ($i = 0; $i < 3 && is_string($members); $i++) {
            $members = json_decode($members, true);
        }

        return is_array($members) ? array_values(array_filter($members, 'is_array')) : [];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function mahasiswaProfile()
    {
        return $this->belongsTo(MahasiswaProfile::class);
    }

    public function assignedTendik()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function assignedUser()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function kaprodiApprover()
    {
        return $this->belongsTo(User::class, 'kaprodi_approved_by');
    }

    public function kadepApprover()
    {
        return $this->belongsTo(User::class, 'kadep_approved_by');
    }

    public function tendikApprover()
    {
        return $this->belongsTo(User::class, 'tendik_approved_by');
    }

    public function reviser()
    {
        return $this->belongsTo(User::class, 'revised_by');
    }

    public function rejector()
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }
}
