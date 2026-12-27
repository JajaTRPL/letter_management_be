<?php

namespace App\Services;

use App\Models\LetterApplicationAttachment;
use App\Models\LetterDocumentArtifact;
use App\Models\ProsesLuarNegeriApplication;
use App\Models\ScholarshipApplication;
use App\Models\SuratKeteranganAktifApplication;
use App\Models\SuratPengantarMagangApplication;
use App\Models\SuratTugasApplication;
use App\Models\SuratIzinPenelitianApplication;
use App\Models\SuratPengantarPraktikIndustriApplication;
use App\Support\LetterAttachmentDefinitionRegistry;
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
 *   final included, and so are its uploaded supporting documents; all are
 *   marked retention_status=rejected_cleanup.
 * - Cancelled (terminal, the student abandoned a revision): same cleanup as
 *   Rejected, marked retention_status=cancelled_cleanup.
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
    public const RETENTION_STATUS_CANCELLED = 'cancelled_cleanup';

    /** @var array<class-string<Model>, class-string> */
    private const PHASE_RESOLVERS = [
        SuratKeteranganAktifApplication::class => SuratKeteranganAktifPhaseResolver::class,
        SuratPengantarMagangApplication::class => SuratPengantarMagangPhaseResolver::class,
        ProsesLuarNegeriApplication::class => ProsesLuarNegeriPhaseResolver::class,
        SuratTugasApplication::class => SuratTugasPhaseResolver::class,
        SuratIzinPenelitianApplication::class => SuratIzinPenelitianPhaseResolver::class,
        SuratPengantarPraktikIndustriApplication::class => SuratPengantarPraktikIndustriPhaseResolver::class,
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
            return $this->pruneAll($letterType, $applicationId)
                + $this->pruneRejectedAttachments($letterType, $applicationId);
        }

        // Cancelled (student abandoned a revision) is terminal too: same cleanup.
        if ($application->getAttribute('status') === LetterWorkflowStatus::CANCELLED) {
            return $this->pruneAll($letterType, $applicationId, self::RETENTION_STATUS_CANCELLED)
                + $this->pruneRejectedAttachments($letterType, $applicationId, self::RETENTION_STATUS_CANCELLED);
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

    /**
     * @return list<class-string<Model>>
     */
    public function supportedModels(): array
    {
        return array_keys(self::PHASE_RESOLVERS);
    }

    /**
     * Artifacts that pruneFor() would delete for a Rejected application.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, LetterDocumentArtifact>
     */
    public function rejectedCandidates(string $letterType, int $applicationId)
    {
        return LetterDocumentArtifact::query()
            ->forApplication($letterType, $applicationId)
            ->whereIn('status', [LetterDocumentArtifact::STATUS_READY, LetterDocumentArtifact::STATUS_FAILED])
            ->whereNull('retention_deleted_at')
            ->whereNull('archived_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * Files of this artifact that pruning would delete and that exist on disk.
     *
     * @return list<string>
     */
    public function deletableFiles(LetterDocumentArtifact $artifact): array
    {
        $files = [];
        foreach ([$artifact->pdf_path, $artifact->docx_path] as $stored) {
            $path = $this->normalizePath($stored);
            if ($path !== null && $this->isArtifactPath($artifact, $path) && Storage::disk('local')->exists($path)) {
                $files[] = $path;
            }
        }

        return $files;
    }

    private function pruneAll(
        string $letterType,
        int $applicationId,
        string $retentionStatus = self::RETENTION_STATUS_REJECTED,
    ): int {
        $candidates = $this->rejectedCandidates($letterType, $applicationId);

        $pruned = 0;
        foreach ($candidates as $artifact) {
            if ($this->pruneArtifact($artifact, [], $retentionStatus)) {
                $pruned++;
            }
        }

        return $pruned;
    }

    /**
     * Delete the supporting documents (uploaded attachments) of a Rejected
     * application, with the same guards the retention job uses: the file must
     * sit on the registry disk under the document's private prefix, and its
     * checksum must match the stored one. Legacy column files are not touched.
     */
    private function pruneRejectedAttachments(
        string $letterType,
        int $applicationId,
        string $retentionStatus = self::RETENTION_STATUS_REJECTED,
    ): int {
        $attachments = LetterApplicationAttachment::query()
            ->where('letter_type', $letterType)
            ->where('application_id', $applicationId)
            ->whereNull('retention_deleted_at')
            ->orderBy('id')
            ->get();

        $pruned = 0;
        foreach ($attachments as $attachment) {
            try {
                if ($this->pruneAttachment($attachment, $retentionStatus)) {
                    $pruned++;
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $pruned;
    }

    private function pruneAttachment(
        LetterApplicationAttachment $attachment,
        string $retentionStatus = self::RETENTION_STATUS_REJECTED,
    ): bool {
        $definition = LetterAttachmentDefinitionRegistry::document($attachment->letter_type, $attachment->document_key);
        $diskName = is_array($definition) ? ($definition['storage_disk'] ?? null) : null;
        $prefix = is_array($definition) ? ($definition['storage_prefix'] ?? null) : null;
        $path = $this->normalizePath($attachment->storage_path);

        if (
            !is_string($diskName)
            || !is_string($prefix)
            || $attachment->storage_disk !== $diskName
            || $path === null
            || !str_starts_with($path, rtrim($prefix, '/') . '/')
        ) {
            return false;
        }

        $sharedElsewhere = LetterApplicationAttachment::query()
            ->whereKeyNot($attachment->getKey())
            ->where('storage_disk', $diskName)
            ->where('storage_path', $attachment->storage_path)
            ->whereNull('retention_deleted_at')
            ->exists();
        if ($sharedElsewhere) {
            return false;
        }

        $disk = Storage::disk($diskName);
        if ($disk->exists($path)) {
            $expected = $attachment->checksum_sha256;
            if (is_string($expected) && $expected !== '') {
                $contents = $disk->get($path);
                if (!is_string($contents) || !hash_equals($expected, hash('sha256', $contents))) {
                    return false;
                }
            }

            if (!$disk->delete($path)) {
                return false;
            }
        }

        $attachment->forceFill([
            'retention_deleted_at' => Carbon::now(),
            'retention_status' => $retentionStatus,
        ])->save();

        return true;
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
