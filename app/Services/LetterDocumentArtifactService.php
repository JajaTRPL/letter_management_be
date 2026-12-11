<?php

namespace App\Services;

use App\Models\LetterDocumentArtifact;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Foundation operations for the letter_document_artifacts ledger.
 *
 * Phase 1 scope: read-side resolution + write-side state-machine helpers.
 * This service does NOT call any DocumentConverter, does NOT mutate workflow
 * status, and is not invoked by any controller in this phase. Wiring lands
 * in Phase 2.
 */
class LetterDocumentArtifactService
{
    /**
     * Highest-version READY artifact for a given (letter, application, phase),
     * or null if none yet exists in that state.
     */
    public function latestReadyArtifact(string $letterType, int $applicationId, string $phase): ?LetterDocumentArtifact
    {
        return LetterDocumentArtifact::query()
            ->forApplication($letterType, $applicationId)
            ->forPhase($phase)
            ->ready()
            ->whereNull('retention_deleted_at')
            ->orderByDesc('version')
            ->first();
    }

    /**
     * Highest-version artifact for a (letter, application, phase) regardless of
     * status. Useful for resuming an in-progress attempt or surfacing the most
     * recent failure to operators. Status MUST be inspected by the caller.
     */
    public function latestArtifact(string $letterType, int $applicationId, string $phase): ?LetterDocumentArtifact
    {
        return LetterDocumentArtifact::query()
            ->forApplication($letterType, $applicationId)
            ->forPhase($phase)
            ->whereNull('retention_deleted_at')
            ->orderByDesc('version')
            ->first();
    }

    /**
     * Idempotency lookup: return a READY artifact whose source_hash matches the
     * supplied input — used by callers that want to skip a re-conversion when
     * the canonical inputs have not changed. Returns the highest-version
     * matching row in case of ties.
     */
    public function findReadyBySourceHash(
        string $letterType,
        int $applicationId,
        string $phase,
        string $sourceHash,
    ): ?LetterDocumentArtifact {
        return LetterDocumentArtifact::query()
            ->forApplication($letterType, $applicationId)
            ->forPhase($phase)
            ->ready()
            ->whereNull('retention_deleted_at')
            ->where('source_hash', $sourceHash)
            ->orderByDesc('version')
            ->first();
    }

    /**
     * Next monotonic version for a (letter, application, phase). Returns 1 when
     * no prior row exists, otherwise (max(version) + 1). The caller is expected
     * to take a per-application lock before reading + inserting to avoid races.
     */
    public function nextVersion(string $letterType, int $applicationId, string $phase): int
    {
        $max = LetterDocumentArtifact::query()
            ->forApplication($letterType, $applicationId)
            ->forPhase($phase)
            ->max('version');

        return (int) ($max ?? 0) + 1;
    }

    /**
     * Persist a new artifact row with status=generating. docx_path/pdf_path are
     * typically null at this point — they will be filled in by markReady once
     * the converter writes the file.
     */
    public function createGenerating(
        string $letterType,
        int $applicationId,
        string $phase,
        string $sourceHash,
        ?int $generatedBy = null,
        ?string $docxPath = null,
    ): LetterDocumentArtifact {
        return LetterDocumentArtifact::create([
            'letter_type' => $letterType,
            'application_id' => $applicationId,
            'phase' => $phase,
            'version' => $this->nextVersion($letterType, $applicationId, $phase),
            'docx_path' => $docxPath,
            'pdf_path' => null,
            'source_hash' => $sourceHash,
            'status' => LetterDocumentArtifact::STATUS_GENERATING,
            'error_message' => null,
            'generated_by' => $generatedBy,
            'generated_at' => null,
        ]);
    }

    /**
     * Promote a generating artifact to ready and record paths. Returns the
     * freshly-refreshed model.
     */
    public function markReady(
        LetterDocumentArtifact $artifact,
        string $pdfPath,
        ?string $docxPath = null,
        ?Carbon $generatedAt = null,
    ): LetterDocumentArtifact {
        $attributes = [
            'status' => LetterDocumentArtifact::STATUS_READY,
            'pdf_path' => $pdfPath,
            'error_message' => null,
            'generated_at' => $generatedAt ?? Carbon::now(),
        ];
        if ($docxPath !== null) {
            $attributes['docx_path'] = $docxPath;
        }
        $artifact->update($attributes);
        $this->discardSourceDocx($artifact);

        return $artifact->refresh();
    }

    /**
     * The DOCX is only the converter's input: once the PDF is ready nothing
     * reads it again (previews, downloads, archive and restore all use the PDF,
     * and a re-render writes a fresh DOCX). Delete it right away. Failed
     * artifacts keep theirs for debugging. Best effort: never fails markReady.
     */
    private function discardSourceDocx(LetterDocumentArtifact $artifact): void
    {
        if (config('letter_retention.keep_generated_docx', false)) {
            return;
        }

        $stored = $artifact->docx_path;
        if (!is_string($stored) || trim($stored) === '') {
            return;
        }

        $path = str_replace('\\', '/', trim($stored, '/'));
        $prefix = 'letter-document-artifacts/' . $artifact->letter_type . '/' . $artifact->application_id . '/';
        if (
            !str_starts_with($path, $prefix)
            || !str_ends_with(strtolower($path), '.docx')
            || str_contains($path, '..')
            || $path === str_replace('\\', '/', trim((string) $artifact->pdf_path, '/'))
        ) {
            return;
        }

        try {
            $disk = Storage::disk('local');
            if ($disk->exists($path)) {
                $disk->delete($path);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Mark a generating artifact as failed, preserving an operator-readable
     * error message. The pdf_path is intentionally NOT cleared on failure so
     * if a converter wrote a partial file the operator can inspect it; the
     * caller is expected to clean up partial files separately.
     */
    public function markFailed(LetterDocumentArtifact $artifact, string $errorMessage): LetterDocumentArtifact
    {
        $artifact->update([
            'status' => LetterDocumentArtifact::STATUS_FAILED,
            'error_message' => $errorMessage,
            'generated_at' => Carbon::now(),
        ]);

        return $artifact->refresh();
    }
}
