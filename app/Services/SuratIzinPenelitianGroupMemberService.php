<?php

namespace App\Services;

use App\Models\SuratIzinPenelitianApplication;
use App\Models\User;

/**
 * Group members of a Surat Izin Penelitian. NIM lookup and the database
 * snapshot are shared with Magang; on top of that every member has their own
 * judul, and all members must be in the applicant's study program because the
 * letter names one prodi and is approved by that prodi only.
 */
class SuratIzinPenelitianGroupMemberService
{
    public function __construct(private MagangGroupMemberService $memberService)
    {
    }

    /**
     * @return array{ok: true, member: array<string, mixed>}|array{ok: false, message: string}
     */
    public function lookup(mixed $nim, User $applicant): array
    {
        $result = $this->memberService->lookup($nim, $applicant);
        if ($result['ok'] && !$this->sameProdi($result['member'], $applicant)) {
            return ['ok' => false, 'message' => $this->prodiMessage($result['member']['nim'])];
        }

        return $result;
    }

    /**
     * @param mixed $entries list of {nim, judul}
     * @param bool $complete submission: at least one member, every judul filled
     * @return array{members: list<array<string, mixed>>, errors: list<string>}
     */
    public function resolve(mixed $entries, User $applicant, bool $complete): array
    {
        $entries = ($entries === null || $entries === '') ? [] : $entries;
        if (!is_array($entries)) {
            return ['members' => [], 'errors' => ['Format anggota kelompok tidak valid.']];
        }

        $titles = [];
        foreach ($entries as $entry) {
            $judul = is_array($entry) ? ($entry['judul'] ?? '') : '';
            $nim = is_array($entry) ? ($entry['nim'] ?? null) : $entry;
            if (!is_scalar($judul) || !is_scalar($nim)) {
                return ['members' => [], 'errors' => ['Format anggota kelompok tidak valid.']];
            }
            $titles[MagangGroupMemberService::normalizeNim($nim)] = SuratIzinPenelitianApplication::cleanJudul($judul);
        }

        $resolved = $this->memberService->resolve(
            $entries,
            $applicant,
            $complete,
            SuratIzinPenelitianApplication::MAX_ANGGOTA_TAMBAHAN,
        );
        if ($resolved['errors'] !== []) {
            return $resolved;
        }

        $errors = [];
        $members = [];
        $maxJudul = SuratIzinPenelitianApplication::FIELD_MAX_LENGTHS['judul_proyek_akhir'];
        foreach ($resolved['members'] as $member) {
            $judul = $titles[MagangGroupMemberService::normalizeNim($member['nim'])] ?? '';
            if (!$this->sameProdi($member, $applicant)) {
                $errors[] = $this->prodiMessage($member['nim']);
            }
            if ($complete && $judul === '') {
                $errors[] = "Judul penelitian {$member['nama']} wajib diisi.";
            }
            if (mb_strlen($judul) > $maxJudul) {
                $errors[] = "Judul penelitian {$member['nama']} maksimal {$maxJudul} karakter.";
            }
            $members[] = $member + ['judul' => $judul];
        }

        return ['members' => $errors === [] ? $members : [], 'errors' => $errors];
    }

    /**
     * @param array<string, mixed> $member
     */
    private function sameProdi(array $member, User $applicant): bool
    {
        $own = $this->memberService->snapshotFor($applicant);
        $key = fn (mixed $value): string => mb_strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $value)));

        if (!empty($own['kode_prodi']) && !empty($member['kode_prodi'])) {
            return $key($own['kode_prodi']) === $key($member['kode_prodi']);
        }

        return $key($own['prodi']) === $key($member['prodi']);
    }

    private function prodiMessage(string $nim): string
    {
        return "Mahasiswa dengan NIM {$nim} berbeda program studi. Anggota kelompok harus dari program studi yang sama dengan pengaju.";
    }
}
