<?php

namespace App\Services;

use App\Models\LetterDocumentArtifact;
use App\Models\ProsesLuarNegeriApplication;
use App\Models\ScholarshipApplication;
use App\Models\SuratKeteranganAktifApplication;
use App\Models\SuratPengantarMagangApplication;
use App\Models\SuratTugasApplication;
use App\Support\LetterWorkflowStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Keeps at most one intermediate (non-final) generated letter on disk per
 * application. Once an application's status has been committed and the
 * artifact for its current phase is ready on disk, every other intermediate
 * artifact of that application is superseded: its DOCX/PDF files are deleted
 * and the row is marked retention_deleted_at / retention_status=superseded so
 * the retention job skips it and artifact lookups ignore it.
 *
 * Safety rules:
 * - Rejected (terminal): every generated letter of the application is deleted,
 *   final included, and marked retention_status=rejected_cleanup.
 * - Otherwise runs only for statuses that map to a phase (Revision/Draft keep
 *   everything, because the Revision preview falls back to the latest ready one).
 * - Does nothing unless the current phase's newest ready artifact exists on
 *   disk, so a preview is never left without a file.
 * - Outside Rejected, never touches mahasiswa_review (final) artifacts.
 * - Never touches archived artifacts or rows that are still generating.
 * - Never deletes a path that the kept artifact also references.
 */
class LetterSupersededArtifactPruner
{
    public const RETENTION_STATUS = 'superseded';
    public const RETENTION_STATUS_REJECTED = 'rejected_cleanup';

    /** @var array<class-string<Model>, class-string> */
    private const PHASE_RESOLVERS = [
        SuratKeteranganAktifApplication::class => SuratKeteranganAktifPhaseResolver::class,
        SuratPengantarMagangApplication::class => SuratPengantarMagangPhaseResolver::class,
        ProsesLuarNegeriApplication::class => ProsesLuarNegeriPhaseResolver::class,
        SuratTugasApplication::class => SuratTugasPhaseResolver::class,
        ScholarshipApplication::class => BeasiswaPhaseResolver::class,
    ];

    public function __construct(private LetterDocumentArtifactService $artifacts)
    {
    }

    /**
     * @return int Number of superseded artifacts cleaned up.
     */
    public function pruneFor(Model $application): int
    {
        $resolverClass = self::PHASE_RESOLVERS[get_class($application)] ?? null;
        if ($resolverClass === null) {
            return 0;
        }

        $letterType = $application::LETTER_TYPE;
        $applicationId = (int) $application->getKey();

        // Rejected is terminal: no letter will ever be issued, so every
        // generated letter (intermediate or would-be final) is dropped now.
        if ($application->getAttribute('status') === LetterWorkflowStatus::REJECTED) {
            return $this->pruneAll($letterType, $applicationId);
        }

        $phase = app($resolverClass)->phaseFor($application);
        if ($phase === null) {
            return 0;
        }

        $current = $this->artifacts->latestReadyArtifact($letterType, $applicationId, $phase);
        if (!$current || !$this->ownsReadablePdf($current)) {
            return 0;
        }

        $protectedPaths = array_values(array_filter([
            $this->normalizePath($current->pdf_path),
            $this->normalizePath($current->docx_path),
        ]));

        $candidates = LetterDocumentArtifact::query()
            ->forApplication($letterType, $applicationId)
            ->where('phase', '!=', LetterDocumentArtifact::PHASE_MAHASISWA_REVIEW)
            ->whereIn('status', [LetterDocumentArtifact::STATUS_READY, LetterDocumentArtifact::STATUS_FAILED])
            ->whereNull('retention_deleted_at')
            ->whereNull('archived_at')
            ->whereKeyNot($current->getKey())
            ->orderBy('id')
            ->get();

        $pruned = 0;
        foreach ($candidates as $artifact) {
            if ($this->pruneArtifact($artifact, $protectedPaths)) {
                $pruned++;
            }
        }

        return $pruned;
    }

    private function pruneAll(string $letterType, int $applicationId): int
    {
        $candidates = LetterDocumentArtifact::query()
            ->forApplication($letterType, $applicationId)
            ->whereIn('status', [LetterDocumentArtifact::STATUS_READY, LetterDocumentArtifact::STATUS_FAILED])
            ->whereNull('retention_deleted_at')
            ->whereNull('archived_at')
            ->orderBy('id')
            ->get();

        $pruned = 0;
        foreach ($candidates as $artifact) {
            if ($this->pruneArtifact($artifact, [], self::RETENTION_STATUS_REJECTED)) {
                $pruned++;
            }
        }

        return $pruned;
    }

    /**
     * @param list<string> $protectedPaths
     */
    private function pruneArtifact(
        LetterDocumentArtifact $artifact,
        array $protectedPaths,
        string $retentionStatus = self::RETENTION_STATUS,
    ): bool
    {
        $disk = Storage::disk('local');

        foreach ([$artifact->pdf_path, $artifact->docx_path] as $stored) {
            $path = $this->normalizePath($stored);
            if ($path === null || in_array($path, $protectedPaths, true) || !$this->isArtifactPath($artifact, $path)) {
                continue;
            }

            try {
                if ($disk->exists($path) && !$disk->delete($path)) {
                    Log::warning('Superseded letter artifact file could not be deleted.', [
                        'artifact_id' => $artifact->getKey(),
                        'path_hash' => hash('sha256', $path),
                    ]);

                    return false;
                }
            } catch (Throwable $exception) {
                report($exception);

                return false;
            }
        }

        $artifact->forceFill([
            'retention_deleted_at' => Carbon::now(),
            'retention_status' => $retentionStatus,
        ])->save();

        return true;
    }

    private function ownsReadablePdf(LetterDocumentArtifact $artifact): bool
    {
        $path = $this->normalizePath($artifact->pdf_path);

        return $path !== null
            && $this->isArtifactPath($artifact, $path)
            && Storage::disk('local')->exists($path);
    }

    private function isArtifactPath(LetterDocumentArtifact $artifact, string $path): bool
    {
        $lower = strtolower($path);

        return str_starts_with(
            $path,
            'letter-document-artifacts/' . $artifact->letter_type . '/' . $artifact->application_id . '/',
        ) && (str_ends_with($lower, '.pdf') || str_ends_with($lower, '.docx'));
    }

    private function normalizePath(?string $stored): ?string
    {
        if (!is_string($stored) || trim($stored) === '') {
            return null;
        }

        $path = str_replace('\\', '/', trim($stored, '/'));
        $segments = array_values(array_filter(explode('/', $path), 'strlen'));

        if (
            $path === ''
            || str_contains($path, "\0")
            || preg_match('/^[a-z][a-z0-9+.-]*:/i', $path) === 1
            || in_array('.', $segments, true)
            || in_array('..', $segments, true)
        ) {
            return null;
        }

        return $path;
    }
}
