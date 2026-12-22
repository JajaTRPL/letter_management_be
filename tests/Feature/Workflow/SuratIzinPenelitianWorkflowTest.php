<?php

namespace Tests\Feature\Workflow;

use App\Models\LetterDocumentArtifact;
use App\Models\SuratIzinPenelitianApplication;
use App\Models\User;
use App\Services\DocumentConverter;
use App\Services\SuratIzinPenelitianDocumentGenerationService;
use App\Services\SuratIzinPenelitianPreviewGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Workflow\Support\SuratIzinPenelitianFakeDocumentGenerationService;
use Tests\Feature\Workflow\Support\SuratTugasFakeDocumentConverter;
use Tests\TestCase;

/**
 * Surat Izin Penelitian runtime: draft, validation and input cleaning, the
 * full Tendik → Prodi → Departemen → Mahasiswa-review → Completed flow,
 * revision / rejection / cancellation, access control, and dashboard feeds.
 */
class SuratIzinPenelitianWorkflowTest extends TestCase
{
    use RefreshDatabase;
    use WorkflowTestHelpers;

    private const BASE = '/api/mahasiswa/surat-izin-penelitian';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-22 09:10:20'));
        Cache::flush();
        Storage::fake('local');
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Cache::flush();
        parent::tearDown();
    }

    public function test_save_draft_stores_letter_fields_and_returns_plain_dates(): void
    {
        [$student] = $this->completeMahasiswa();

        $this->actingAs($student, 'sanctum')
            ->postJson(self::BASE . '/draft', $this->validPayload())
            ->assertOk()
            ->assertJsonPath('application.status', SuratIzinPenelitianApplication::STATUS_DRAFT)
            ->assertJsonPath('application.nama_instansi', 'Suitmedia Digital Agency')
            ->assertJsonPath('application.tgl_mulai', '2026-10-01')
            ->assertJsonPath('application.tgl_selesai', '2027-02-10');

        $this->actingAs($student, 'sanctum')
            ->getJson(self::BASE . '/draft')
            ->assertOk()
            ->assertJsonPath('application.judul_proyek_akhir', 'Analisis dan Perancangan Kebutuhan Sistem Website');
    }

    public function test_draft_accepts_partial_data_but_submit_requires_every_field(): void
    {
        [$student] = $this->completeMahasiswa();

        $this->actingAs($student, 'sanctum')
            ->postJson(self::BASE . '/draft', ['nama_instansi' => 'PT Sebagian'])
            ->assertOk();

        $this->actingAs($student, 'sanctum')
            ->postJson(self::BASE . '/submit')
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'nama_penerima',
                'jabatan_penerima',
                'alamat_jalan',
                'alamat_kelurahan',
                'alamat_kecamatan',
                'alamat_kota_kabupaten',
                'alamat_provinsi',
                'kode_pos',
                'objek_penelitian',
                'judul_proyek_akhir',
                'dosen_pembimbing',
                'tgl_mulai',
                'tgl_selesai',
                'data_dibutuhkan',
            ]);

        $this->assertSame(
            SuratIzinPenelitianApplication::STATUS_DRAFT,
            SuratIzinPenelitianApplication::where('user_id', $student->id)->latest()->firstOrFail()->status,
        );
    }

    public function test_draft_rejects_end_date_before_start_and_overlong_fields(): void
    {
        [$student] = $this->completeMahasiswa();

        $this->actingAs($student, 'sanctum')
            ->postJson(self::BASE . '/draft', array_merge($this->validPayload(), [
                'tgl_mulai' => '2027-02-10',
                'tgl_selesai' => '2026-10-01',
                'judul_proyek_akhir' => str_repeat('a', 301),
                'data_dibutuhkan' => str_repeat('b', 601),
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tgl_selesai', 'judul_proyek_akhir', 'data_dibutuhkan']);
    }

    public function test_input_is_cleaned_so_the_letter_reads_correctly(): void
    {
        [$student] = $this->completeMahasiswa();

        $this->actingAs($student, 'sanctum')
            ->postJson(self::BASE . '/draft', array_merge($this->validPayload(), [
                'nama_penerima' => 'Yth. Bapak   Maristya',
                'alamat_jalan' => 'Jl. Contoh No. 12,',
                'alamat_provinsi' => 'DKI Jakarta ;',
                'objek_penelitian' => 'proyek Rejuvenasi Corporate Website,',
                'judul_proyek_akhir' => '"Analisis Sistem"',
                'data_dibutuhkan' => 'business process, system requirements.',
            ]))
            ->assertOk();

        $application = SuratIzinPenelitianApplication::where('user_id', $student->id)->latest()->firstOrFail();
        $this->assertSame('Bapak Maristya', $application->nama_penerima);
        $this->assertSame('Jl. Contoh No. 12', $application->alamat_jalan);
        $this->assertSame('DKI Jakarta', $application->alamat_provinsi);
        $this->assertSame('proyek Rejuvenasi Corporate Website', $application->objek_penelitian);
        $this->assertSame('Analisis Sistem', $application->judul_proyek_akhir);
        $this->assertSame('business process, system requirements', $application->data_dibutuhkan);
    }

    public function test_full_workflow_draft_through_completed_and_final_download(): void
    {
        $this->bindPreviewStack();

        $tendik = $this->tendikPersuratan([SuratIzinPenelitianApplication::LETTER_TYPE]);
        $kaprodi = $this->akademik('kaprodi');
        $kadep = $this->akademik('kadep');
        [$student] = $this->completeMahasiswa();

        $this->actingAs($student, 'sanctum')
            ->postJson(self::BASE . '/draft', $this->validPayload())
            ->assertOk();
        $application = SuratIzinPenelitianApplication::where('user_id', $student->id)->latest()->firstOrFail();

        $this->actingAs($student, 'sanctum')
            ->postJson(self::BASE . '/submit')
            ->assertOk()
            ->assertJsonPath('application.status', SuratIzinPenelitianApplication::STATUS_SUBMITTED)
            ->assertJsonPath('assigned_to', $tendik->name);

        // Tendik must enter the letter number.
        $this->actingAs($tendik, 'sanctum')
            ->patchJson("/api/tendik/surat-izin-penelitian/{$application->id}/approve", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['nomor_surat']);

        $this->actingAs($tendik, 'sanctum')
            ->patchJson("/api/tendik/surat-izin-penelitian/{$application->id}/approve", [
                'nomor_surat' => '26394/UN1/SV.2.6/DTEDI/PK.01.06/2026',
            ])
            ->assertOk()
            ->assertJsonPath('application.status', SuratIzinPenelitianApplication::STATUS_APPROVED_TENDIK);
        $this->assertSame('26394/UN1/SV.2.6/DTEDI/PK.01.06/2026', $application->fresh()->nomor_surat);

        $this->actingAs($kaprodi, 'sanctum')
            ->patchJson("/api/akademik/surat-izin-penelitian/{$application->id}/approve")
            ->assertOk()
            ->assertJsonPath('application.status', SuratIzinPenelitianApplication::STATUS_APPROVED_KAPRODI);

        $this->actingAs($kadep, 'sanctum')
            ->patchJson("/api/akademik/surat-izin-penelitian/{$application->id}/approve")
            ->assertOk()
            ->assertJsonPath('application.status', SuratIzinPenelitianApplication::STATUS_READY_FOR_STUDENT_REVIEW);

        // Each stage produced its own private preview artifact.
        foreach ([
            LetterDocumentArtifact::PHASE_TENDIK_REVIEW,
            LetterDocumentArtifact::PHASE_PRODI_REVIEW,
            LetterDocumentArtifact::PHASE_DEPARTEMEN_REVIEW,
            LetterDocumentArtifact::PHASE_MAHASISWA_REVIEW,
        ] as $phase) {
            $this->assertDatabaseHas('letter_document_artifacts', [
                'letter_type' => SuratIzinPenelitianApplication::LETTER_TYPE,
                'application_id' => $application->id,
                'phase' => $phase,
                'status' => LetterDocumentArtifact::STATUS_READY,
            ]);
        }

        $this->actingAs($student, 'sanctum')
            ->get(self::BASE . "/{$application->id}/generated-preview")
            ->assertOk();

        $this->actingAs($student, 'sanctum')
            ->postJson(self::BASE . "/{$application->id}/complete")
            ->assertOk()
            ->assertJsonPath('application.status', SuratIzinPenelitianApplication::STATUS_COMPLETED);

        $fresh = $application->fresh();
        $this->assertNotNull($fresh->completed_at);
        $this->assertNotNull($fresh->student_reviewed_at);
        $this->assertSame($tendik->id, $fresh->tendik_approved_by);
        $this->assertSame($kaprodi->id, $fresh->kaprodi_approved_by);
        $this->assertSame($kadep->id, $fresh->kadep_approved_by);

        $response = $this->actingAs($student, 'sanctum')
            ->get(self::BASE . "/{$application->id}/final-download");
        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $this->actingAs($student, 'sanctum')
            ->getJson(self::BASE . '/applications')
            ->assertOk()
            ->assertJsonPath('applications.0.id', $application->id)
            ->assertJsonPath('applications.0.status', SuratIzinPenelitianApplication::STATUS_COMPLETED);

        // No letter artifact on the public disk.
        $this->assertSame([], array_values(array_filter(
            Storage::disk('public')->allFiles(),
            fn (string $path) => !str_starts_with($path, 'profiles/signatures/'),
        )));
    }

    public function test_tendik_revision_lets_the_student_fix_and_resubmit(): void
    {
        $this->bindPreviewStack();
        $tendik = $this->tendikPersuratan([SuratIzinPenelitianApplication::LETTER_TYPE]);
        [$student, $application] = $this->submittedApplication();

        $this->actingAs($tendik, 'sanctum')
            ->patchJson("/api/tendik/surat-izin-penelitian/{$application->id}/revise", ['note' => 'Perbaiki alamat instansi'])
            ->assertOk()
            ->assertJsonPath('application.status', SuratIzinPenelitianApplication::STATUS_REVISION);

        $this->actingAs($student, 'sanctum')
            ->getJson(self::BASE . '/draft')
            ->assertOk()
            ->assertJsonPath('application.id', $application->id)
            ->assertJsonPath('application.revision_note', 'Perbaiki alamat instansi');

        $this->actingAs($student, 'sanctum')
            ->postJson(self::BASE . '/draft', ['alamat_jalan' => 'Jl. Baru No. 1'])
            ->assertOk();

        $this->actingAs($student, 'sanctum')
            ->postJson(self::BASE . '/submit')
            ->assertOk()
            ->assertJsonPath('application.status', SuratIzinPenelitianApplication::STATUS_SUBMITTED)
            ->assertJsonPath('application.revision_note', null);

        $this->assertSame('Jl. Baru No. 1', $application->fresh()->alamat_jalan);
        $this->assertSame(1, SuratIzinPenelitianApplication::where('user_id', $student->id)->count());
    }

    public function test_akademik_rejection_is_terminal(): void
    {
        $this->bindPreviewStack();
        $tendik = $this->tendikPersuratan([SuratIzinPenelitianApplication::LETTER_TYPE]);
        $kaprodi = $this->akademik('kaprodi');
        [, $application] = $this->submittedApplication();

        $this->actingAs($tendik, 'sanctum')
            ->patchJson("/api/tendik/surat-izin-penelitian/{$application->id}/approve", ['nomor_surat' => 'NO/1'])
            ->assertOk();

        $this->actingAs($kaprodi, 'sanctum')
            ->patchJson("/api/akademik/surat-izin-penelitian/{$application->id}/reject", ['reason' => 'Bukan untuk proyek akhir'])
            ->assertOk()
            ->assertJsonPath('application.status', SuratIzinPenelitianApplication::STATUS_REJECTED);

        $this->actingAs($kaprodi, 'sanctum')
            ->patchJson("/api/akademik/surat-izin-penelitian/{$application->id}/approve")
            ->assertStatus(422);
    }

    public function test_student_can_cancel_a_letter_in_revision(): void
    {
        $this->bindPreviewStack();
        $tendik = $this->tendikPersuratan([SuratIzinPenelitianApplication::LETTER_TYPE]);
        [$student, $application] = $this->submittedApplication();

        $this->actingAs($tendik, 'sanctum')
            ->patchJson("/api/tendik/surat-izin-penelitian/{$application->id}/revise", ['note' => 'Lengkapi data'])
            ->assertOk();

        $this->actingAs($student, 'sanctum')
            ->postJson("/api/mahasiswa/letters/surat-izin-penelitian/{$application->id}/cancel-revision")
            ->assertOk()
            ->assertJsonPath('application.status', SuratIzinPenelitianApplication::STATUS_CANCELLED);

        // A cancelled letter frees the student to start a new one.
        $this->actingAs($student, 'sanctum')
            ->getJson(self::BASE . '/draft')
            ->assertOk()
            ->assertJsonPath('application', null);
    }

    public function test_other_students_and_unassigned_tendik_are_refused(): void
    {
        $this->bindPreviewStack();
        $otherTendik = $this->tendikPersuratan([SuratIzinPenelitianApplication::LETTER_TYPE]);
        [, $application] = $this->submittedApplication();
        [$otherStudent] = $this->completeMahasiswa();
        $unassignedTendik = $this->tendikPersuratan(['surat-tugas']);

        $this->actingAs($otherStudent, 'sanctum')
            ->getJson(self::BASE . "/{$application->id}")
            ->assertForbidden();

        $this->actingAs($otherStudent, 'sanctum')
            ->get(self::BASE . "/{$application->id}/final-download")
            ->assertStatus(403);

        $this->actingAs($unassignedTendik, 'sanctum')
            ->patchJson("/api/tendik/surat-izin-penelitian/{$application->id}/approve", ['nomor_surat' => 'NO/1'])
            ->assertForbidden();

        $this->assertSame(SuratIzinPenelitianApplication::STATUS_SUBMITTED, $application->fresh()->status);
        $this->assertNotNull($otherTendik);
    }

    public function test_letter_shows_up_in_tendik_and_akademik_dashboards(): void
    {
        $this->bindPreviewStack();
        $tendik = $this->tendikPersuratan([SuratIzinPenelitianApplication::LETTER_TYPE]);
        $kaprodi = $this->akademik('kaprodi');
        [, $application] = $this->submittedApplication();

        $tendikRow = collect($this->actingAs($tendik, 'sanctum')
            ->getJson('/api/tendik/dashboard/tasks')
            ->assertOk()
            ->json('tasks'))
            ->firstWhere('letter_type', SuratIzinPenelitianApplication::LETTER_TYPE);
        $this->assertNotNull($tendikRow, 'Tendik dashboard should list the letter.');
        $this->assertSame($application->id, $tendikRow['id']);
        $this->assertSame('Surat Izin Penelitian', $tendikRow['letter_label']);

        $this->actingAs($tendik, 'sanctum')
            ->patchJson("/api/tendik/surat-izin-penelitian/{$application->id}/approve", ['nomor_surat' => 'NO/9'])
            ->assertOk();

        $akademikRow = collect($this->actingAs($kaprodi, 'sanctum')
            ->getJson('/api/akademik/dashboard/tasks')
            ->assertOk()
            ->json('tasks'))
            ->firstWhere('letter_type', SuratIzinPenelitianApplication::LETTER_TYPE);
        $this->assertNotNull($akademikRow, 'Kaprodi dashboard should list the letter.');
        $this->assertSame('NO/9', $akademikRow['nomor_surat']);
    }

    public function test_reviewer_detail_returns_the_letter_and_student_summary(): void
    {
        $this->bindPreviewStack();
        $tendik = $this->tendikPersuratan([SuratIzinPenelitianApplication::LETTER_TYPE]);
        [, $application] = $this->submittedApplication();

        $this->actingAs($tendik, 'sanctum')
            ->getJson("/api/tendik/surat-izin-penelitian/{$application->id}")
            ->assertOk()
            ->assertJsonPath('application.id', $application->id)
            ->assertJsonPath('application.dosen_pembimbing', 'Divi Galih Prasetyo Putri, S.Kom., M.Kom.')
            ->assertJsonPath('application.supporting_documents', []);

        $this->actingAs($tendik, 'sanctum')
            ->get("/api/tendik/surat-izin-penelitian/{$application->id}/generated-preview")
            ->assertOk();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * @return array<string, string>
     */
    private function validPayload(): array
    {
        return [
            'nama_penerima' => 'Bapak Maristya Yoga Pratama',
            'jabatan_penerima' => 'Human Resources Manager',
            'nama_instansi' => 'Suitmedia Digital Agency',
            'alamat_jalan' => 'Jl. Contoh No. 12',
            'alamat_kelurahan' => 'Kel. Contoh',
            'alamat_kecamatan' => 'Kec. Contoh',
            'alamat_kota_kabupaten' => 'Kota Contoh',
            'alamat_provinsi' => 'Provinsi Contoh',
            'kode_pos' => '12345',
            'objek_penelitian' => 'salah satu proyek Rejuvenasi Corporate Website milik Suitmedia Digital Agency',
            'judul_proyek_akhir' => 'Analisis dan Perancangan Kebutuhan Sistem Website',
            'dosen_pembimbing' => 'Divi Galih Prasetyo Putri, S.Kom., M.Kom.',
            'tgl_mulai' => '2026-10-01',
            'tgl_selesai' => '2027-02-10',
            'data_dibutuhkan' => 'stakeholder requirements, business process, system requirements',
        ];
    }

    /**
     * @return array{0: User, 1: SuratIzinPenelitianApplication}
     */
    private function submittedApplication(): array
    {
        [$student] = $this->completeMahasiswa();

        $this->actingAs($student, 'sanctum')
            ->postJson(self::BASE . '/draft', $this->validPayload())
            ->assertOk();
        $this->actingAs($student, 'sanctum')
            ->postJson(self::BASE . '/submit')
            ->assertOk();

        return [$student, SuratIzinPenelitianApplication::where('user_id', $student->id)->latest()->firstOrFail()];
    }

    private function bindPreviewStack(): void
    {
        $this->app->instance(SuratIzinPenelitianDocumentGenerationService::class, new SuratIzinPenelitianFakeDocumentGenerationService());
        $this->app->instance(DocumentConverter::class, new SuratTugasFakeDocumentConverter());
        $this->app->forgetInstance(SuratIzinPenelitianPreviewGenerationService::class);
    }
}
