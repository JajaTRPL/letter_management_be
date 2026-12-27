<?php

namespace App\Services;

use App\Models\LetterDocumentArtifact;
use App\Models\SuratPengantarPraktikIndustriApplication;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * Read-only access and phase resolution for Praktik Industri generated-preview PDFs.
 * Generation remains owned by workflow transitions.
 */
class SuratPengantarPraktikIndustriGeneratedPreviewAccessService
{
    public const AUDIENCE_TENDIK = 'tendik';
    public const AUDIENCE_AKADEMIK = 'akademik';
    public const AUDIENCE_MAHASISWA = 'mahasiswa';

    private const FALLBACK_PHASES = [
        LetterDocumentArtifact::PHASE_MAHASISWA_REVIEW,
        LetterDocumentArtifact::PHASE_DEPARTEMEN_REVIEW,
        LetterDocumentArtifact::PHASE_PRODI_REVIEW,
        LetterDocumentArtifact::PHASE_TENDIK_REVIEW,
    ];

    private const MAHASISWA_ALLOWED_STATUSES = [
        SuratPengantarPraktikIndustriApplication::STATUS_DRAFT,
        SuratPengantarPraktikIndustriApplication::STATUS_REVISION,
        SuratPengantarPraktikIndustriApplication::STATUS_REJECTED,
        SuratPengantarPraktikIndustriApplication::STATUS_READY_FOR_STUDENT_REVIEW,
        SuratPengantarPraktikIndustriApplication::STATUS_COMPLETED,
    ];

    public function __construct(
        private SuratPengantarPraktikIndustriPhaseResolver $phaseResolver,
        private LetterDocumentArtifactService $artifactService,
        private LetterAssignmentService $assignmentService,
        private AcademicRoutingService $academicRoutingService,
    ) {
    }

    public function canAccess(User $user, SuratPengantarPraktikIndustriApplication $application, string $audience): bool
    {
        return match ($audience) {
            self::AUDIENCE_TENDIK => $user->role === 'tendik'
                && $this->assignmentService->canView($user, SuratPengantarPraktikIndustriApplication::LETTER_TYPE),
            self::AUDIENCE_AKADEMIK => $user->role === 'akademik'
                && $this->academicRoutingService->canViewDetail($user, $application),
            self::AUDIENCE_MAHASISWA => $user->role === 'mahasiswa'
                && (int) $application->user_id === (int) $user->id
                && in_array($application->status, self::MAHASISWA_ALLOWED_STATUSES, true),
            default => false,
        };
    }

    public function resolve(SuratPengantarPraktikIndustriApplication $application): SuratPengantarPraktikIndustriGeneratedPreviewResult
    {
        $phase = $this->phaseResolver->phaseFor($application);
        if ($phase) {
            return $this->resolveCurrentPhase($application, $phase);
        }

        if (in_array($application->status, [
            SuratPengantarPraktikIndustriApplication::STATUS_REVISION,
            SuratPengantarPraktikIndustriApplication::STATUS_REJECTED,
        ], true)) {
            return $this->resolveFallbackPhase($application);
        }

        return $this->unavailable();
    }

    private function resolveCurrentPhase(
        SuratPengantarPraktikIndustriApplication $application,
        string $phase,
    ): SuratPengantarPraktikIndustriGeneratedPreviewResult {
        $artifact = $this->artifactService->latestArtifact(
            SuratPengantarPraktikIndustriApplication::LETTER_TYPE,
            (int) $application->getKey(),
            $phase,
        );

        if (!$artifact) {
            return $this->unavailable($phase);
        }

        return $this->resultForArtifact($artifact, $phase);
    }

    private function resolveFallbackPhase(
        SuratPengantarPraktikIndustriApplication $application,
    ): SuratPengantarPraktikIndustriGeneratedPreviewResult {
        foreach (self::FALLBACK_PHASES as $phase) {
            $artifact = $this->artifactService->latestReadyArtifact(
                SuratPengantarPraktikIndustriApplication::LETTER_TYPE,
                (int) $application->getKey(),
                $phase,
            );

            if ($artifact) {
                return $this->resultForArtifact($artifact, $phase);
            }
        }

        foreach (self::FALLBACK_PHASES as $phase) {
            $artifact = $this->artifactService->latestArtifact(
                SuratPengantarPraktikIndustriApplication::LETTER_TYPE,
                (int) $application->getKey(),
                $phase,
            );

            if ($artifact) {
                return $this->resultForArtifact($artifact, $phase);
            }
        }

        return $this->unavailable();
    }

    private function resultForArtifact(
        LetterDocumentArtifact $artifact,
        string $phase,
    ): SuratPengantarPraktikIndustriGeneratedPreviewResult {
        if ($artifact->status === LetterDocumentArtifact::STATUS_GENERATING) {
            return new SuratPengantarPraktikIndustriGeneratedPreviewResult(
                SuratPengantarPraktikIndustriGeneratedPreviewResult::STATE_GENERATING,
                409,
                'Dokumen pratinjau masih sedang dibuat. Silakan coba lagi beberapa saat.',
                'artifact_generating',
                $phase,
                $artifact,
            );
        }

        if ($artifact->status === LetterDocumentArtifact::STATUS_FAILED) {
            return new SuratPengantarPraktikIndustriGeneratedPreviewResult(
                SuratPengantarPraktikIndustriGeneratedPreviewResult::STATE_FAILED,
                503,
                'Dokumen pratinjau belum dapat tersedia karena proses pembuatan terakhir gagal. Silakan coba lagi nanti.',
                'artifact_failed',
                $phase,
                $artifact,
            );
        }

        if ($artifact->status !== LetterDocumentArtifact::STATUS_READY || !$artifact->pdf_path) {
            return $this->unavailable($phase, $artifact);
        }

        if (!Storage::disk('local')->exists($artifact->pdf_path)) {
            return $this->unavailable($phase, $artifact);
        }

        return new SuratPengantarPraktikIndustriGeneratedPreviewResult(
            SuratPengantarPraktikIndustriGeneratedPreviewResult::STATE_READY,
            200,
            '',
            'artifact_ready',
            $phase,
            $artifact,
            Storage::disk('local')->path($artifact->pdf_path),
        );
    }

    private function unavailable(
        ?string $phase = null,
        ?LetterDocumentArtifact $artifact = null,
    ): SuratPengantarPraktikIndustriGeneratedPreviewResult {
        return new SuratPengantarPraktikIndustriGeneratedPreviewResult(
            SuratPengantarPraktikIndustriGeneratedPreviewResult::STATE_UNAVAILABLE,
            404,
            'Dokumen pratinjau belum tersedia.',
            'artifact_unavailable',
            $phase,
            $artifact,
        );
    }
}
