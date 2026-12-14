<?php

namespace Tests\Feature\Workflow;

use App\Models\AppNotification;
use App\Models\LetterDocumentArtifact;
use App\Models\ProsesLuarNegeriApplication;
use App\Models\ScholarshipApplication;
use App\Models\SuratKeteranganAktifApplication;
use App\Models\SuratPengantarMagangApplication;
use App\Models\SuratTugasApplication;
use App\Services\LetterSupersededArtifactPruner;
use App\Support\LetterWorkflowStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A student who does not want to continue a revision cancels the letter: it
 * becomes Cancelled (kept in history), its generated letters and supporting
 * documents are deleted, and the same letter type can be filed again.
 */
class LetterRevisionCancellationTest extends TestCase
{
    use RefreshDatabase;
    use WorkflowTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
    }

    public function test_owner_cancels_a_revision_and_its_files_are_deleted(): void
    {
        [$student] = $this->completeMahasiswa();
        $application = $this->magangApplication($student, [
            'status' => SuratPengantarMagangApplication::STATUS_REVISION,
            'revision_note' => 'Perbaiki alamat',
        ]);
        $attachment = $this->attachRegistryDocument($application, SuratPengantarMagangApplication::LETTER_TYPE, 'proposal');
        $artifact = $this->readyArtifact($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW);

        $this->actingAs($student, 'sanctum')
            ->postJson($this->url(SuratPengantarMagangApplication::LETTER_TYPE, $application->id))
            ->assertOk()
            ->assertJsonPath('application.status', LetterWorkflowStatus::CANCELLED);

        $application->refresh();
        $this->assertSame(LetterWorkflowStatus::CANCELLED, $application->status);
        // Kept as a record: the note and the row stay.
        $this->assertSame('Perbaiki alamat', $application->revision_note);

        $this->assertFalse(Storage::disk($attachment->storage_disk)->exists($attachment->storage_path));
        $this->assertSame(LetterSupersededArtifactPruner::RETENTION_STATUS_CANCELLED, $attachment->fresh()->retention_status);
        $this->assertFalse(Storage::disk('local')->exists($artifact->pdf_path));
        $this->assertFalse(Storage::disk('local')->exists($artifact->docx_path));
        $this->assertSame(LetterSupersededArtifactPruner::RETENTION_STATUS_CANCELLED, $artifact->fresh()->retention_status);

        // Still listed in the student's history.
        $this->actingAs($student, 'sanctum')
            ->getJson('/api/mahasiswa/surat-pengantar-magang/applications')
            ->assertOk()
            ->assertJsonPath('applications.0.id', $application->id)
            ->assertJsonPath('applications.0.status', LetterWorkflowStatus::CANCELLED);
    }

    public function test_student_can_file_the_same_letter_again_after_cancelling(): void
    {
        [$student] = $this->completeMahasiswa();
        $application = $this->magangApplication($student, [
            'status' => SuratPengantarMagangApplication::STATUS_REVISION,
        ]);

        $this->actingAs($student, 'sanctum')
            ->postJson($this->url(SuratPengantarMagangApplication::LETTER_TYPE, $application->id))
            ->assertOk();

        // The cancelled letter is no longer opened as the editable draft.
        $this->actingAs($student, 'sanctum')
            ->getJson('/api/mahasiswa/surat-pengantar-magang/draft')
            ->assertOk()
            ->assertJsonPath('application', null);

        $newId = $this->actingAs($student, 'sanctum')
            ->post('/api/mahasiswa/surat-pengantar-magang/draft', [
                'nama_penerima' => 'HR Department',
                'jabatan_penerima' => 'Kepala Divisi Teknologi',
                'nama_perusahaan' => 'PT Baru',
                'alamat_perusahaan' => 'Jl. Test',
                'alamat_jalan' => 'Jl. Test No. 1',
                'alamat_kelurahan' => 'Caturtunggal',
                'alamat_kecamatan' => 'Depok',
                'alamat_kota_kabupaten' => 'Sleman',
                'alamat_provinsi' => 'Daerah Istimewa Yogyakarta',
                'kode_pos' => '55281',
                'peran' => 'Software Engineer Intern',
                'rentang_tanggal' => '1 Juni 2026 - 31 Agustus 2026',
                'tgl_mulai' => '2026-06-01',
                'tgl_selesai' => '2026-08-31',
                'dosen_pembimbing_dpa' => 'Dr. Test',
                'proposal_kegiatan_magang' => UploadedFile::fake()->create('proposal.pdf', 100, 'application/pdf'),
            ])
            ->assertOk()
            ->json('application.id');

        $this->assertNotNull($newId);
        $this->assertNotSame($application->id, $newId);
        $this->assertSame(SuratPengantarMagangApplication::STATUS_DRAFT, SuratPengantarMagangApplication::find($newId)->status);
        $this->assertSame(LetterWorkflowStatus::CANCELLED, $application->fresh()->status);
    }

    public function test_every_letter_type_can_be_cancelled_from_revision(): void
    {
        [$student] = $this->completeMahasiswa();
        $applications = [
            SuratPengantarMagangApplication::LETTER_TYPE => $this->magangApplication($student, ['status' => LetterWorkflowStatus::REVISION]),
            SuratTugasApplication::LETTER_TYPE => $this->suratTugasApplication($student, ['status' => LetterWorkflowStatus::REVISION]),
            SuratKeteranganAktifApplication::LETTER_TYPE => $this->aktifApplication($student, ['status' => LetterWorkflowStatus::REVISION]),
            ProsesLuarNegeriApplication::LETTER_TYPE => $this->prosesLuarNegeriApplication($student, ['status' => LetterWorkflowStatus::REVISION]),
            ScholarshipApplication::LETTER_TYPE => $this->scholarshipApplication($student, ['status' => LetterWorkflowStatus::REVISION]),
        ];

        foreach ($applications as $letterType => $application) {
            $this->actingAs($student, 'sanctum')
                ->postJson($this->url($letterType, $application->getKey()))
                ->assertOk()
                ->assertJsonPath('application.letter_type', $letterType);

            $this->assertSame(LetterWorkflowStatus::CANCELLED, $application->fresh()->status, $letterType);
        }
    }

    public function test_only_a_letter_in_revision_can_be_cancelled(): void
    {
        [$student] = $this->completeMahasiswa();

        foreach ([
            LetterWorkflowStatus::DRAFT,
            LetterWorkflowStatus::SUBMITTED,
            LetterWorkflowStatus::APPROVED_TENDIK,
            LetterWorkflowStatus::READY_FOR_STUDENT_REVIEW,
            LetterWorkflowStatus::COMPLETED,
            LetterWorkflowStatus::REJECTED,
            LetterWorkflowStatus::CANCELLED,
        ] as $status) {
            $application = $this->magangApplication($student, ['status' => $status]);
            $attachment = $this->attachRegistryDocument($application, SuratPengantarMagangApplication::LETTER_TYPE, 'proposal');

            $this->actingAs($student, 'sanctum')
                ->postJson($this->url(SuratPengantarMagangApplication::LETTER_TYPE, $application->id))
                ->assertStatus(409);

            $this->assertSame($status, $application->fresh()->status);
            if ($status !== LetterWorkflowStatus::REJECTED && $status !== LetterWorkflowStatus::CANCELLED) {
                $this->assertTrue(Storage::disk($attachment->storage_disk)->exists($attachment->storage_path), $status);
            }
        }
    }

    public function test_another_student_cannot_cancel(): void
    {
        [$owner] = $this->completeMahasiswa();
        [$other] = $this->completeMahasiswa();
        $application = $this->magangApplication($owner, ['status' => LetterWorkflowStatus::REVISION]);

        $this->actingAs($other, 'sanctum')
            ->postJson($this->url(SuratPengantarMagangApplication::LETTER_TYPE, $application->id))
            ->assertForbidden();

        $this->assertSame(LetterWorkflowStatus::REVISION, $application->fresh()->status);
    }

    public function test_staff_cannot_use_the_student_endpoint(): void
    {
        [$student] = $this->completeMahasiswa();
        $application = $this->magangApplication($student, ['status' => LetterWorkflowStatus::REVISION]);
        $tendik = $this->tendikPersuratan([SuratPengantarMagangApplication::LETTER_TYPE]);

        $this->actingAs($tendik, 'sanctum')
            ->postJson($this->url(SuratPengantarMagangApplication::LETTER_TYPE, $application->id))
            ->assertForbidden();

        $this->assertSame(LetterWorkflowStatus::REVISION, $application->fresh()->status);
    }

    public function test_unknown_letter_type_or_application_is_not_found(): void
    {
        [$student] = $this->completeMahasiswa();
        $application = $this->magangApplication($student, ['status' => LetterWorkflowStatus::REVISION]);

        $this->actingAs($student, 'sanctum')
            ->postJson($this->url('surat-palsu', $application->id))
            ->assertNotFound();

        $this->actingAs($student, 'sanctum')
            ->postJson($this->url(SuratPengantarMagangApplication::LETTER_TYPE, 999999))
            ->assertNotFound();

        // Right id, wrong letter type: a different table, so not found either.
        $this->actingAs($student, 'sanctum')
            ->postJson($this->url(SuratTugasApplication::LETTER_TYPE, $application->id + 1000))
            ->assertNotFound();

        $this->assertSame(LetterWorkflowStatus::REVISION, $application->fresh()->status);
    }

    public function test_cancelling_retires_the_students_revision_notification(): void
    {
        [$student] = $this->completeMahasiswa();
        $application = $this->magangApplication($student, ['status' => LetterWorkflowStatus::SUBMITTED]);
        $application->update(['status' => LetterWorkflowStatus::REVISION, 'revision_note' => 'Perbaiki']);

        $open = fn () => AppNotification::query()
            ->where('recipient_user_id', $student->id)
            ->where('event_type', 'letter_revision_requested')
            ->whereNull('resolved_at')
            ->count();
        $this->assertSame(1, $open());

        $this->actingAs($student, 'sanctum')
            ->postJson($this->url(SuratPengantarMagangApplication::LETTER_TYPE, $application->id))
            ->assertOk();

        $this->assertSame(0, $open());
    }

    public function test_cancelled_letter_stays_visible_in_tendik_riwayat(): void
    {
        $tendik = $this->tendikPersuratan([
            SuratPengantarMagangApplication::LETTER_TYPE,
            ScholarshipApplication::LETTER_TYPE,
        ]);
        [$student] = $this->completeMahasiswa();
        $magang = $this->magangApplication($student, [
            'assigned_to' => $tendik->id,
            'status' => LetterWorkflowStatus::REVISION,
        ]);
        $beasiswa = $this->scholarshipApplication($student, [
            'assigned_to' => $tendik->id,
            'status' => LetterWorkflowStatus::REVISION,
        ]);

        foreach ([[SuratPengantarMagangApplication::LETTER_TYPE, $magang], [ScholarshipApplication::LETTER_TYPE, $beasiswa]] as [$type, $app]) {
            $this->actingAs($student, 'sanctum')->postJson($this->url($type, $app->id))->assertOk();
        }

        $riwayat = collect($this->actingAs($tendik, 'sanctum')
            ->getJson('/api/tendik/riwayat')
            ->assertOk()
            ->json('tasks'));

        foreach ([[SuratPengantarMagangApplication::LETTER_TYPE, $magang], [ScholarshipApplication::LETTER_TYPE, $beasiswa]] as [$type, $app]) {
            $this->assertTrue(
                $riwayat->contains(fn (array $row): bool => $row['letter_type'] === $type && $row['id'] === $app->id),
                "Expected cancelled {$type} {$app->id} in Tendik riwayat.",
            );
        }
    }

    private function url(string $letterType, int|string $id): string
    {
        return "/api/mahasiswa/letters/{$letterType}/{$id}/cancel-revision";
    }

    private function readyArtifact(Model $application, string $phase): LetterDocumentArtifact
    {
        $base = 'letter-document-artifacts/' . $application::LETTER_TYPE . '/' . $application->getKey() . '/' . $phase;
        Storage::disk('local')->put($base . '/source_1.docx', 'docx');
        Storage::disk('local')->put($base . '/preview_1.pdf', "%PDF-1.4\n");

        return LetterDocumentArtifact::create([
            'letter_type' => $application::LETTER_TYPE,
            'application_id' => $application->getKey(),
            'phase' => $phase,
            'version' => 1,
            'docx_path' => $base . '/source_1.docx',
            'pdf_path' => $base . '/preview_1.pdf',
            'source_hash' => hash('sha256', $base),
            'status' => LetterDocumentArtifact::STATUS_READY,
            'generated_at' => Carbon::now(),
        ]);
    }
}
