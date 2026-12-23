<?php

namespace App\Services;

use App\Enums\UserStatus;
use App\Models\MahasiswaProfile;
use App\Models\SuratPengantarMagangApplication;
use App\Models\User;

/**
 * Resolves group members of a Surat Pengantar Magang by NIM.
 *
 * Names and study programs always come from the database, never from what the
 * browser sent, and are stored as a snapshot on the application so a later
 * profile edit does not silently change a letter that is already in review.
 */
class MagangGroupMemberService
{
    public function __construct(private MahasiswaProfileDataService $profileDataService)
    {
    }

    public static function normalizeNim(mixed $nim): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', (string) $nim));
    }

    /**
     * Looks up one student for the "Tambahkan anggota" form.
     *
     * @return array{ok: true, member: array<string, mixed>}|array{ok: false, message: string}
     */
    public function lookup(mixed $nim, User $applicant): array
    {
        $normalized = self::normalizeNim($nim);
        if ($normalized === '') {
            return ['ok' => false, 'message' => 'NIM wajib diisi.'];
        }

        if ($normalized === self::normalizeNim($this->nimOf($applicant))) {
            return ['ok' => false, 'message' => 'NIM tersebut adalah NIM Anda sendiri. Pengaju otomatis menjadi anggota pertama.'];
        }

        $user = $this->findStudentByNim($normalized);
        if (!$user) {
            return ['ok' => false, 'message' => "NIM {$normalized} tidak terdaftar sebagai mahasiswa."];
        }

        if ($this->statusOf($user) === UserStatus::Suspended->value) {
            return ['ok' => false, 'message' => "Akun mahasiswa dengan NIM {$normalized} sedang tidak aktif."];
        }

        if ((int) $user->getKey() === (int) $applicant->getKey()) {
            return ['ok' => false, 'message' => 'NIM tersebut adalah NIM Anda sendiri. Pengaju otomatis menjadi anggota pertama.'];
        }

        $member = $this->snapshotFor($user);
        if ($member['nama'] === '' || $member['prodi'] === '') {
            return ['ok' => false, 'message' => "Profil mahasiswa dengan NIM {$normalized} belum lengkap (nama atau program studi kosong)."];
        }

        return ['ok' => true, 'member' => $member];
    }

    /**
     * Validates a list of NIMs and returns the member snapshot, or a list of
     * error messages (Bahasa Indonesia).
     *
     * @return array{members: list<array<string, mixed>>, errors: list<string>}
     */
    public function resolve(
        mixed $nims,
        User $applicant,
        bool $requireAtLeastOne,
        int $maxMembers = SuratPengantarMagangApplication::MAX_ANGGOTA_TAMBAHAN,
    ): array {
        if ($nims === null || $nims === '') {
            $nims = [];
        }

        if (!is_array($nims)) {
            return ['members' => [], 'errors' => ['Format anggota kelompok tidak valid.']];
        }

        $errors = [];
        $members = [];
        $seen = [];
        $normalizedList = [];

        foreach ($nims as $nim) {
            if (is_array($nim)) {
                $nim = $nim['nim'] ?? null;
            }
            if (!is_scalar($nim)) {
                $errors[] = 'Format anggota kelompok tidak valid.';
                continue;
            }

            $normalized = self::normalizeNim($nim);
            if ($normalized === '') {
                continue;
            }
            $normalizedList[] = $normalized;
        }

        if ($requireAtLeastOne && $normalizedList === []) {
            $errors[] = 'Surat kelompok wajib memiliki minimal 1 anggota selain pengaju.';
        }

        if (count($normalizedList) > $maxMembers) {
            $errors[] = 'Anggota kelompok maksimal ' . $maxMembers . ' orang (di luar pengaju).';

            return ['members' => [], 'errors' => $errors];
        }

        foreach ($normalizedList as $normalized) {
            if (isset($seen[$normalized])) {
                $errors[] = "NIM {$normalized} dimasukkan lebih dari sekali.";
                continue;
            }
            $seen[$normalized] = true;

            $result = $this->lookup($normalized, $applicant);
            if (!$result['ok']) {
                $errors[] = $result['message'];
                continue;
            }

            $members[] = $result['member'];
        }

        return ['members' => $errors === [] ? $members : [], 'errors' => array_values(array_unique($errors))];
    }

    /**
     * Only what the letter prints. No internal ids: this snapshot is returned
     * to the applicant in the application payload.
     *
     * @return array{nim: string, nama: string, prodi: string, kode_prodi: string|null}
     */
    public function snapshotFor(User $user): array
    {
        $data = $this->profileDataService->forUser($user);

        return [
            'nim' => $this->displayValue($data['nim'] ?? null),
            'nama' => $this->displayValue($data['name'] ?? null),
            'prodi' => $this->displayValue($data['program_studi_display'] ?? null),
            'kode_prodi' => $this->displayValue($data['study_program_code'] ?? null) ?: null,
        ];
    }

    private function findStudentByNim(string $normalized): ?User
    {
        $profile = MahasiswaProfile::query()
            ->whereNotNull('nim')
            ->whereRaw("UPPER(REPLACE(nim, ' ', '')) = ?", [$normalized])
            ->whereHas('user', fn ($query) => $query->where('role', 'mahasiswa'))
            ->with('user')
            ->first();

        return $profile?->getRelationValue('user');
    }

    private function nimOf(User $user): ?string
    {
        $user->loadMissing('mahasiswaProfile');

        return $user->getRelationValue('mahasiswaProfile')?->nim;
    }

    private function statusOf(User $user): ?string
    {
        $status = $user->getAttribute('status');

        return $status instanceof UserStatus ? $status->value : ($status === null ? null : (string) $status);
    }

    private function displayValue(mixed $value): string
    {
        $value = trim((string) $value);

        return $value === '-' ? '' : $value;
    }
}
