<?php

namespace Tests\Feature\Workflow;

use App\Models\LetterDocumentArtifact;
use App\Models\ScholarshipApplication;
use App\Models\SuratKeteranganAktifApplication;
use App\Services\LetterDocumentArtifactService;
use App\Services\LetterSupersededArtifactPruner;
use App\Services\SuratKeteranganAktifPreviewGenerationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Only the current generated letter stays on disk: once an application's
 * status change commits, older intermediate artifacts are deleted and marked
 * superseded. Final (mahasiswa_review) artifacts are never touched.
 */
class LetterSupersededArtifactPruneTest extends TestCase
{
    use RefreshDatabase;
    use WorkflowTestHelpers;

    /** @var array<string, int> */
    private array $versions = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00'));
        Storage::fake('local');
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_status_advance_deletes_previous_intermediate_and_keeps_current(): void
    {
        $application = $this->aktifApplication(null, ['status' => SuratKeteranganAktifApplication::STATUS_SUBMITTED]);
        $tendik = $this->artifact($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW);
        $prodi = $this->artifact($application, LetterDocumentArtifact::PHASE_PRODI_REVIEW);

        $application->update(['status' => SuratKeteranganAktifApplication::STATUS_APPROVED_TENDIK]);

        $this->assertFilesMissing($tendik);
        $this->assertSuperseded($tendik);
        $this->assertFilesPresent($prodi);
        $this->assertNull($prodi->fresh()->retention_deleted_at);
    }

    public function test_reaching_student_review_keeps_only_the_final_letter(): void
    {
        $application = $this->aktifApplication(null, ['status' => SuratKeteranganAktifApplication::STATUS_APPROVED_KAPRODI]);
        $tendik = $this->artifact($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW);
        $prodi = $this->artifact($application, LetterDocumentArtifact::PHASE_PRODI_REVIEW);
        $departemen = $this->artifact($application, LetterDocumentArtifact::PHASE_DEPARTEMEN_REVIEW);
        $final = $this->artifact($application, LetterDocumentArtifact::PHASE_MAHASISWA_REVIEW);

        $application->update(['status' => SuratKeteranganAktifApplication::STATUS_READY_FOR_STUDENT_REVIEW]);

        foreach ([$tendik, $prodi, $departemen] as $artifact) {
            $this->assertFilesMissing($artifact);
            $this->assertSuperseded($artifact);
        }
        $this->assertFilesPresent($final);
        $this->assertNull($final->fresh()->retention_deleted_at);

        $application->update(['status' => SuratKeteranganAktifApplication::STATUS_COMPLETED]);
        $this->assertFilesPresent($final);
        $this->assertNull($final->fresh()->retention_deleted_at);
    }

    public function test_failed_intermediate_leftovers_are_cleaned_up_too(): void
    {
        $application = $this->aktifApplication(null, ['status' => SuratKeteranganAktifApplication::STATUS_SUBMITTED]);
        $failed = $this->artifact($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW, LetterDocumentArtifact::STATUS_FAILED);
        $current = $this->artifact($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW);

        $application->update(['status' => SuratKeteranganAktifApplication::STATUS_SUBMITTED, 'nomor_surat' => 'X']);
        $this->assertFilesPresent($failed); // status unchanged: nothing happens

        $this->artifact($application, LetterDocumentArtifact::PHASE_PRODI_REVIEW);
        $application->update(['status' => SuratKeteranganAktifApplication::STATUS_APPROVED_TENDIK]);

        $this->assertFalse(Storage::disk('local')->exists($failed->docx_path));
        $this->assertSuperseded($failed);
        $this->assertSuperseded($current);
    }

    public function test_nothing_is_deleted_when_current_phase_file_is_missing(): void
    {
        $application = $this->aktifApplication(null, ['status' => SuratKeteranganAktifApplication::STATUS_SUBMITTED]);
        $tendik = $this->artifact($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW);
        $this->artifact($application, LetterDocumentArtifact::PHASE_PRODI_REVIEW, writeFiles: false);

        $application->update(['status' => SuratKeteranganAktifApplication::STATUS_APPROVED_TENDIK]);

        $this->assertFilesPresent($tendik);
        $this->assertNull($tendik->fresh()->retention_deleted_at);
    }

    public function test_revision_keeps_every_file_for_fallback_preview(): void
    {
        $application = $this->aktifApplication(null, ['status' => SuratKeteranganAktifApplication::STATUS_APPROVED_TENDIK]);
        $tendik = $this->artifact($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW);
        $prodi = $this->artifact($application, LetterDocumentArtifact::PHASE_PRODI_REVIEW);

        $application->update(['status' => SuratKeteranganAktifApplication::STATUS_REVISION]);

        $this->assertFilesPresent($tendik);
        $this->assertFilesPresent($prodi);
    }

    public function test_rejected_deletes_every_generated_letter_including_final(): void
    {
        $application = $this->aktifApplication(null, ['status' => SuratKeteranganAktifApplication::STATUS_READY_FOR_STUDENT_REVIEW]);
        $tendik = $this->artifact($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW, writeFiles: true);
        $failed = $this->artifact($application, LetterDocumentArtifact::PHASE_PRODI_REVIEW, LetterDocumentArtifact::STATUS_FAILED);
        $final = $this->artifact($application, LetterDocumentArtifact::PHASE_MAHASISWA_REVIEW);

        $application->update(['status' => SuratKeteranganAktifApplication::STATUS_REJECTED]);

        foreach ([$tendik, $failed, $final] as $artifact) {
            $this->assertFilesMissing($artifact);
            $fresh = $artifact->fresh();
            $this->assertNotNull($fresh->retention_deleted_at);
            $this->assertSame(LetterSupersededArtifactPruner::RETENTION_STATUS_REJECTED, $fresh->retention_status);
        }
    }

    public function test_rejected_preview_reports_unavailable_instead_of_erroring(): void
    {
        [$student] = $this->completeMahasiswa();
        $application = $this->aktifApplication($student, ['status' => SuratKeteranganAktifApplication::STATUS_APPROVED_TENDIK]);
        $this->artifact($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW);
        $this->artifact($application, LetterDocumentArtifact::PHASE_PRODI_REVIEW);

        $application->update(['status' => SuratKeteranganAktifApplication::STATUS_REJECTED]);

        $this->actingAs($student, 'sanctum')
            ->get("/api/mahasiswa/surat-keterangan-aktif/{$application->id}/generated-preview")
            ->assertNotFound();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_rolled_back_status_change_deletes_nothing(): void
    {
        $application = $this->aktifApplication(null, ['status' => SuratKeteranganAktifApplication::STATUS_SUBMITTED]);
        $tendik = $this->artifact($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW);
        $this->artifact($application, LetterDocumentArtifact::PHASE_PRODI_REVIEW);

        try {
            DB::transaction(function () use ($application) {
                $application->update(['status' => SuratKeteranganAktifApplication::STATUS_APPROVED_TENDIK]);

                throw new RuntimeException('simulated failure after status update');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(SuratKeteranganAktifApplication::STATUS_SUBMITTED, $application->fresh()->status);
        $this->assertFilesPresent($tendik);
        $this->assertNull($tendik->fresh()->retention_deleted_at);
    }

    public function test_superseded_artifacts_are_ignored_by_lookups_so_resubmit_regenerates(): void
    {
        $application = $this->aktifApplication(null, ['status' => SuratKeteranganAktifApplication::STATUS_SUBMITTED]);
        $tendik = $this->artifact($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW);
        $this->artifact($application, LetterDocumentArtifact::PHASE_PRODI_REVIEW);
        $application->update(['status' => SuratKeteranganAktifApplication::STATUS_APPROVED_TENDIK]);

        $service = $this->app->make(LetterDocumentArtifactService::class);
        $type = SuratKeteranganAktifApplication::LETTER_TYPE;
        $phase = LetterDocumentArtifact::PHASE_TENDIK_REVIEW;

        $this->assertNull($service->findReadyBySourceHash($type, $application->id, $phase, $tendik->source_hash));
        $this->assertNull($service->latestReadyArtifact($type, $application->id, $phase));
        $this->assertNull($service->latestArtifact($type, $application->id, $phase));
        $this->assertSame(2, $service->nextVersion($type, $application->id, $phase));
    }

    public function test_works_for_other_letter_types(): void
    {
        $application = $this->scholarshipApplication(null, ['status' => ScholarshipApplication::STATUS_SUBMITTED]);
        $tendik = $this->artifact($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW);
        $prodi = $this->artifact($application, LetterDocumentArtifact::PHASE_PRODI_REVIEW);

        $application->update(['status' => ScholarshipApplication::STATUS_APPROVED_TENDIK]);

        $this->assertFilesMissing($tendik);
        $this->assertSuperseded($tendik);
        $this->assertFilesPresent($prodi);
    }

    public function test_tendik_approve_end_to_end_keeps_preview_working(): void
    {
        $tendikUser = $this->tendikPersuratan([SuratKeteranganAktifApplication::LETTER_TYPE]);
        $application = $this->aktifApplication(null, [
            'assigned_to' => $tendikUser->id,
            'status' => SuratKeteranganAktifApplication::STATUS_SUBMITTED,
        ]);
        $tendik = $this->artifact($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW);

        $this->mock(SuratKeteranganAktifPreviewGenerationService::class)
            ->shouldReceive('generateForPhase')
            ->once()
            ->andReturnUsing(fn ($app, string $phase) => $this->artifact($app, $phase));

        $this->actingAs($tendikUser, 'sanctum')
            ->patchJson("/api/tendik/surat-keterangan-aktif/{$application->id}/approve", [
                'nomor_surat' => 'AKT-PRUNE-001',
            ])
            ->assertOk();

        $this->assertFilesMissing($tendik);
        $this->assertSuperseded($tendik);

        $response = $this->actingAs($tendikUser, 'sanctum')
            ->get("/api/tendik/surat-keterangan-aktif/{$application->id}/generated-preview");
        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString(
            LetterDocumentArtifact::PHASE_PRODI_REVIEW,
            (string) $response->headers->get('Content-Disposition'),
        );
    }

    public function test_pruner_ignores_unknown_models(): void
    {
        $user = $this->tendikPersuratan([]);

        $this->assertSame(0, $this->app->make(LetterSupersededArtifactPruner::class)->pruneFor($user));
    }

    private function artifact(
        Model $application,
        string $phase,
        string $status = LetterDocumentArtifact::STATUS_READY,
        bool $writeFiles = true,
    ): LetterDocumentArtifact {
        $type = $application::LETTER_TYPE;
        $key = $type . '|' . $application->getKey() . '|' . $phase;
        $version = ($this->versions[$key] ?? 0) + 1;
        $this->versions[$key] = $version;

        $base = 'letter-document-artifacts/' . $type . '/' . $application->getKey() . '/' . $phase;
        $docxPath = $base . '/source_' . $version . '.docx';
        $pdfPath = $status === LetterDocumentArtifact::STATUS_READY ? $base . '/preview_' . $version . '.pdf' : null;

        if ($writeFiles) {
            Storage::disk('local')->put($docxPath, 'docx');
            if ($pdfPath) {
                Storage::disk('local')->put($pdfPath, "%PDF-1.4\n{$phase}");
            }
        }

        return LetterDocumentArtifact::create([
            'letter_type' => $type,
            'application_id' => $application->getKey(),
            'phase' => $phase,
            'version' => $version,
            'docx_path' => $docxPath,
            'pdf_path' => $pdfPath,
            'source_hash' => hash('sha256', $key . '|' . $version),
            'status' => $status,
            'generated_at' => Carbon::now(),
        ]);
    }

    private function assertFilesMissing(LetterDocumentArtifact $artifact): void
    {
        $this->assertFalse(Storage::disk('local')->exists($artifact->docx_path), 'DOCX should be deleted');
        if ($artifact->pdf_path) {
            $this->assertFalse(Storage::disk('local')->exists($artifact->pdf_path), 'PDF should be deleted');
        }
    }

    private function assertFilesPresent(LetterDocumentArtifact $artifact): void
    {
        $this->assertTrue(Storage::disk('local')->exists($artifact->docx_path), 'DOCX should be kept');
        if ($artifact->pdf_path) {
            $this->assertTrue(Storage::disk('local')->exists($artifact->pdf_path), 'PDF should be kept');
        }
    }

    private function assertSuperseded(LetterDocumentArtifact $artifact): void
    {
        $fresh = $artifact->fresh();
        $this->assertNotNull($fresh->retention_deleted_at);
        $this->assertSame(LetterSupersededArtifactPruner::RETENTION_STATUS, $fresh->retention_status);
    }
}
