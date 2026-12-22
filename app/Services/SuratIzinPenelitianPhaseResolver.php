<?php

namespace App\Services;

use App\Models\LetterDocumentArtifact;
use App\Models\SuratIzinPenelitianApplication;

/**
 * Maps a Surat Izin Penelitian application's status to its artifact phase, and
 * the phase to the document gates: letter number from Prodi review on, paraf
 * from Departemen review on, Kadep TTD at mahasiswa review — the same
 * progression Surat Tugas uses.
 */
class SuratIzinPenelitianPhaseResolver
{
    public function phaseFor(SuratIzinPenelitianApplication $application): ?string
    {
        return match ($application->getAttribute('status')) {
            SuratIzinPenelitianApplication::STATUS_SUBMITTED => LetterDocumentArtifact::PHASE_TENDIK_REVIEW,
            SuratIzinPenelitianApplication::STATUS_APPROVED_TENDIK => LetterDocumentArtifact::PHASE_PRODI_REVIEW,
            SuratIzinPenelitianApplication::STATUS_APPROVED_KAPRODI => LetterDocumentArtifact::PHASE_DEPARTEMEN_REVIEW,
            SuratIzinPenelitianApplication::STATUS_READY_FOR_STUDENT_REVIEW => LetterDocumentArtifact::PHASE_MAHASISWA_REVIEW,
            SuratIzinPenelitianApplication::STATUS_COMPLETED => LetterDocumentArtifact::PHASE_MAHASISWA_REVIEW,
            default => null,
        };
    }

    /**
     * @return array{
     *     include_nomor_penelitian: bool,
     *     include_paraf_penelitian: bool,
     *     include_kadep_ttd_penelitian: bool
     * }
     */
    public function phaseFlagsFor(SuratIzinPenelitianApplication $application, string $phase): array
    {
        return match ($phase) {
            LetterDocumentArtifact::PHASE_PRODI_REVIEW => [
                'include_nomor_penelitian' => true,
                'include_paraf_penelitian' => false,
                'include_kadep_ttd_penelitian' => false,
            ],
            LetterDocumentArtifact::PHASE_DEPARTEMEN_REVIEW => [
                'include_nomor_penelitian' => true,
                'include_paraf_penelitian' => true,
                'include_kadep_ttd_penelitian' => false,
            ],
            LetterDocumentArtifact::PHASE_MAHASISWA_REVIEW => [
                'include_nomor_penelitian' => true,
                'include_paraf_penelitian' => true,
                'include_kadep_ttd_penelitian' => true,
            ],
            default => [
                'include_nomor_penelitian' => false,
                'include_paraf_penelitian' => false,
                'include_kadep_ttd_penelitian' => false,
            ],
        };
    }
}
