<?php

namespace App\Services;

use App\Models\LetterDocumentArtifact;
use App\Models\SuratPengantarPraktikIndustriApplication;

/**
 * Maps a Praktik Industri application's status to its document phase. Draft/Revision/Rejected have no current phase.
 */
class SuratPengantarPraktikIndustriPhaseResolver
{
    public function phaseFor(SuratPengantarPraktikIndustriApplication $application): ?string
    {
        return match ($application->getAttribute('status')) {
            SuratPengantarPraktikIndustriApplication::STATUS_SUBMITTED => LetterDocumentArtifact::PHASE_TENDIK_REVIEW,
            SuratPengantarPraktikIndustriApplication::STATUS_APPROVED_TENDIK => LetterDocumentArtifact::PHASE_PRODI_REVIEW,
            SuratPengantarPraktikIndustriApplication::STATUS_APPROVED_KAPRODI => LetterDocumentArtifact::PHASE_DEPARTEMEN_REVIEW,
            SuratPengantarPraktikIndustriApplication::STATUS_READY_FOR_STUDENT_REVIEW => LetterDocumentArtifact::PHASE_MAHASISWA_REVIEW,
            SuratPengantarPraktikIndustriApplication::STATUS_COMPLETED => LetterDocumentArtifact::PHASE_MAHASISWA_REVIEW,
            default => null,
        };
    }

    /**
     * @return array{
     *     include_nomor_pengantar: bool,
     *     include_paraf_pengantar: bool,
     *     include_kadep_ttd_pengantar: bool
     * }
     */
    public function phaseFlagsFor(SuratPengantarPraktikIndustriApplication $application, string $phase): array
    {
        return match ($phase) {
            LetterDocumentArtifact::PHASE_PRODI_REVIEW => [
                'include_nomor_pengantar' => true,
                'include_paraf_pengantar' => false,
                'include_kadep_ttd_pengantar' => false,
            ],
            LetterDocumentArtifact::PHASE_DEPARTEMEN_REVIEW => [
                'include_nomor_pengantar' => true,
                'include_paraf_pengantar' => true,
                'include_kadep_ttd_pengantar' => false,
            ],
            LetterDocumentArtifact::PHASE_MAHASISWA_REVIEW => [
                'include_nomor_pengantar' => true,
                'include_paraf_pengantar' => true,
                'include_kadep_ttd_pengantar' => true,
            ],
            default => [
                'include_nomor_pengantar' => false,
                'include_paraf_pengantar' => false,
                'include_kadep_ttd_pengantar' => false,
            ],
        };
    }
}
