<?php

namespace App\Models;

use App\Models\Concerns\TrimsLetterApiRelations;
use App\Support\LetterWorkflowStatus;
use Illuminate\Database\Eloquent\Model;

/**
 * Surat Permohonan Izin Penelitian dan Pengambilan Data untuk Proyek Akhir.
 * For one student or a group (kelompok); same Tendik → Kaprodi → Kadep → mahasiswa workflow as
 * Surat Tugas. Address fields follow Surat Pengantar Magang.
 */
class SuratIzinPenelitianApplication extends Model
{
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
    public const LETTER_TYPE = 'surat-izin-penelitian';

    public const STATUSES = LetterWorkflowStatus::ALL;

    public const JENIS_INDIVIDU = 'individu';
    public const JENIS_KELOMPOK = 'kelompok';
    public const JENIS_PENGAJUAN = [self::JENIS_INDIVIDU, self::JENIS_KELOMPOK];

    /** Members added on top of the applicant (the applicant is always row 1). */
    public const MAX_ANGGOTA_TAMBAHAN = 10;

    /**
     * Printed on individual letters only; a group letter does not ask for
     * them. objek_penelitian is used by both: on a group letter it completes
     * "untuk proyek akhir ...", connecting word ("di", "pada") included.
     */
    public const INDIVIDU_ONLY_FIELDS = ['data_dibutuhkan'];

    /**
     * Letter data the student fills in. Lengths keep the letter on one page.
     *
     * @var array<string, int>
     */
    public const FIELD_MAX_LENGTHS = [
        'nama_penerima' => 150,
        'jabatan_penerima' => 150,
        'nama_instansi' => 150,
        'alamat_jalan' => 200,
        'alamat_kelurahan' => 100,
        'alamat_kecamatan' => 100,
        'alamat_kota_kabupaten' => 100,
        'alamat_provinsi' => 100,
        'kode_pos' => 10,
        'objek_penelitian' => 300,
        'judul_proyek_akhir' => 300,
        'dosen_pembimbing' => 150,
        'data_dibutuhkan' => 600,
    ];

    public const ADDRESS_PART_FIELDS = [
        'alamat_jalan',
        'alamat_kelurahan',
        'alamat_kecamatan',
        'alamat_kota_kabupaten',
        'alamat_provinsi',
        'kode_pos',
    ];

    protected $table = 'surat_izin_penelitian_applications';

    protected $attributes = [
        'jenis_pengajuan' => self::JENIS_INDIVIDU,
        'ethical_clearance' => false,
    ];

    protected $fillable = [
        'user_id',
        'mahasiswa_profile_id',
        'jenis_pengajuan',
        'anggota_kelompok',
        'ethical_clearance',
        'nama_penerima',
        'jabatan_penerima',
        'nama_instansi',
        'alamat_jalan',
        'alamat_kelurahan',
        'alamat_kecamatan',
        'alamat_kota_kabupaten',
        'alamat_provinsi',
        'kode_pos',
        'objek_penelitian',
        'judul_proyek_akhir',
        'dosen_pembimbing',
        'tgl_mulai',
        'tgl_selesai',
        'data_dibutuhkan',
        'nomor_surat',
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
        'ethical_clearance' => 'boolean',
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

    protected static function booted(): void
    {
        // Clean what students type on save so the stored data, the detail
        // page and the letter agree (no ",," / "Yth. Yth." / "..").
        static::saving(function (self $application): void {
            foreach (self::ADDRESS_PART_FIELDS as $field) {
                if ($application->isDirty($field) && $application->getAttribute($field) !== null) {
                    $application->setAttribute($field, self::cleanAddressPart($application->getAttribute($field)));
                }
            }

            $cleaners = [
                'nama_penerima' => fn ($value) => self::cleanNamaPenerima($value),
                'jabatan_penerima' => fn ($value) => self::cleanPlainText($value),
                'nama_instansi' => fn ($value) => self::cleanPlainText($value),
                'dosen_pembimbing' => fn ($value) => self::cleanPlainText($value),
                'objek_penelitian' => fn ($value) => self::cleanSentenceFragment($value),
                'data_dibutuhkan' => fn ($value) => self::cleanSentenceFragment($value),
                'judul_proyek_akhir' => fn ($value) => self::cleanJudul($value),
            ];

            foreach ($cleaners as $field => $cleaner) {
                if ($application->isDirty($field) && $application->getAttribute($field) !== null) {
                    $application->setAttribute($field, $cleaner($application->getAttribute($field)));
                }
            }
        });
    }

    public function isKelompok(): bool
    {
        return $this->getAttribute('jenis_pengajuan') === self::JENIS_KELOMPOK;
    }

    /**
     * Snapshot of the extra group members (applicant excluded), in the order
     * they were added.
     *
     * @return list<array{nim: string, nama: string, prodi: string, kode_prodi?: string|null, judul?: string}>
     */
    public function anggotaKelompok(): array
    {
        if (!$this->isKelompok()) {
            return [];
        }

        $members = $this->getAttribute('anggota_kelompok');

        // Render/hash snapshots are built with newInstance($raw attributes),
        // which double-encodes the stored JSON. Unwrap until we reach the list.
        for ($i = 0; $i < 3 && is_string($members); $i++) {
            $members = json_decode($members, true);
        }

        return is_array($members) ? array_values(array_filter($members, 'is_array')) : [];
    }

    /**
     * The template writes ", " after each address part.
     */
    public static function cleanAddressPart(mixed $value): string
    {
        return rtrim(self::collapseWhitespace($value), " \t\n\r\0\x0B,;");
    }

    /**
     * The template already writes "Yth." before the name.
     */
    public static function cleanNamaPenerima(mixed $value): string
    {
        return trim((string) preg_replace('/^(yth\.?\s*)+/i', '', self::collapseWhitespace($value)));
    }

    public static function cleanPlainText(mixed $value): string
    {
        return self::collapseWhitespace($value);
    }

    /**
     * The template continues the sentence after these values (", bagi ..."
     * and the closing "."), so trailing punctuation would double up.
     */
    public static function cleanSentenceFragment(mixed $value): string
    {
        return rtrim(self::collapseWhitespace($value), " \t\n\r\0\x0B,;.:");
    }

    /**
     * The template wraps the title in quotes.
     */
    public static function cleanJudul(mixed $value): string
    {
        return trim(self::collapseWhitespace($value), " \t\n\r\0\x0B\"'“”‘’");
    }

    private static function collapseWhitespace(mixed $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $value));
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
