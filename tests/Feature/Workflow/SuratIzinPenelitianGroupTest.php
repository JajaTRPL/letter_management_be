<?php

namespace Tests\Feature\Workflow;

use App\Models\LetterDocumentArtifact;
use App\Models\SuratIzinPenelitianApplication;
use App\Models\User;
use App\Services\DocumentConverter;
use App\Services\LetterDocumentSourceHashService;
use App\Services\SuratIzinPenelitianDocumentGenerationService;
use App\Services\SuratIzinPenelitianPreviewGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Feature\Workflow\Support\SuratIzinPenelitianFakeDocumentGenerationService;
use Tests\Feature\Workflow\Support\SuratTugasFakeDocumentConverter;
use Tests\Support\FinalTemplatePlaceholderContracts;
use Tests\Support\TemplatePlaceholderAssertions;
use Tests\TestCase;
use ZipArchive;

/**
 * Surat Izin Penelitian (Kelompok): members by NIM, one judul per student,
 * one prodi per letter, and a letterhead that repeats on every page.
 */
class SuratIzinPenelitianGroupTest extends TestCase
{
    use RefreshDatabase;
    use WorkflowTestHelpers;

    private const BASE = '/api/mahasiswa/surat-izin-penelitian';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        config([
            'surat.template_surat_izin_penelitian_cache_path' => base_path('tests/Fixtures/templates/surat_izin_penelitian_template.docx'),
            'surat.template_surat_izin_penelitian_kelompok_cache_path' => $this->templateFixture(),
        ]);
    }

    public function test_existing_style_rows_are_individual(): void
    {
        [$student] = $this->completeMahasiswa();
        $application = SuratIzinPenelitianApplication::create(['user_id' => $student->id])->fresh();

        $this->assertSame('individu', $application->jenis_pengajuan);
        $this->assertFalse($application->isKelompok());
        $this->assertFalse($application->ethical_clearance);
        $this->assertSame([], $application->anggotaKelompok());
    }

    public function test_lookup_returns_member_and_refuses_another_prodi(): void
    {
        [$applicant] = $this->completeMahasiswa();
        [, $member] = $this->completeMahasiswa(['name' => 'Rizky Bachtiar']);
        $otherProgram = $this->studyProgram(null, ['name' => 'Prodi Lain', 'code' => 'LAIN']);
        [, $other] = $this->completeMahasiswa([], [], $otherProgram);

        $response = $this->actingAs($applicant, 'sanctum')
            ->getJson(self::BASE . '/lookup-nim?nim=' . $member->nim)
            ->assertOk()
            ->assertJsonPath('member.nama', 'Rizky Bachtiar');
        $this->assertEqualsCanonicalizing(['nim', 'nama', 'prodi', 'kode_prodi'], array_keys($response->json('member')));

        $this->actingAs($applicant, 'sanctum')
            ->getJson(self::BASE . '/lookup-nim?nim=' . $other->nim)
            ->assertStatus(422);
        $this->actingAs($applicant, 'sanctum')
            ->postJson(self::BASE . '/draft', $this->groupPayload([$other->nim => 'Judul']))
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['anggota_kelompok']]);
    }

    public function test_draft_takes_names_from_database_and_judul_from_student(): void
    {
        [$applicant] = $this->completeMahasiswa();
        [, $member] = $this->completeMahasiswa(['name' => 'Nama Asli']);

        $this->actingAs($applicant, 'sanctum')
            ->postJson(self::BASE . '/draft', array_merge($this->groupPayload(), [
                'anggota_kelompok' => json_encode([['nim' => $member->nim, 'nama' => 'Nama Palsu', 'judul' => ' "Judul  Anggota" ']]),
                'ethical_clearance' => '1',
            ]))
            ->assertOk()
            ->assertJsonPath('application.jenis_pengajuan', 'kelompok')
            ->assertJsonPath('application.ethical_clearance', true)
            ->assertJsonPath('application.anggota_kelompok.0.nama', 'Nama Asli')
            ->assertJsonPath('application.anggota_kelompok.0.judul', 'Judul Anggota');

        $this->actingAs($applicant, 'sanctum')
            ->postJson(self::BASE . '/draft', ['jenis_pengajuan' => 'individu', 'ethical_clearance' => '1'])
            ->assertOk()
            ->assertJsonPath('application.anggota_kelompok', null)
            ->assertJsonPath('application.ethical_clearance', false);
    }

    public function test_group_is_limited_to_ten_members_besides_the_applicant(): void
    {
        [$applicant] = $this->completeMahasiswa();
        $members = [];
        for ($i = 0; $i < 11; $i++) {
            [, $profile] = $this->completeMahasiswa([], ['nim' => 'M' . $i]);
            $members[$profile->nim] = 'Judul ' . $i;
        }

        $this->actingAs($applicant, 'sanctum')
            ->postJson(self::BASE . '/draft', $this->groupPayload($members))
            ->assertStatus(422)
            ->assertJsonPath('errors.anggota_kelompok.0', 'Anggota kelompok maksimal 10 orang (di luar pengaju).');

        array_pop($members);
        $this->actingAs($applicant, 'sanctum')
            ->postJson(self::BASE . '/draft', $this->groupPayload($members))
            ->assertOk()
            ->assertJsonCount(10, 'application.anggota_kelompok');
    }

    public function test_submit_needs_a_member_and_every_judul_but_not_data_dibutuhkan(): void
    {
        $this->bindPreviewStack();
        $this->tendikPersuratan([SuratIzinPenelitianApplication::LETTER_TYPE]);
        [$applicant] = $this->completeMahasiswa();
        [, $member] = $this->completeMahasiswa(['name' => 'Anggota Satu']);

        $save = fn (array $members) => $this->actingAs($applicant, 'sanctum')
            ->postJson(self::BASE . '/draft', $this->groupPayload($members))->assertOk();
        $submit = fn () => $this->actingAs($applicant, 'sanctum')->postJson(self::BASE . '/submit?jenis=kelompok');

        $save([]);
        $submit()->assertStatus(422)->assertJsonStructure(['errors' => ['anggota_kelompok']]);

        $save([$member->nim => '']);
        $submit()->assertStatus(422)
            ->assertJsonPath('errors.anggota_kelompok.0', 'Judul penelitian Anggota Satu wajib diisi.');

        $save([$member->nim => 'Judul Anggota Satu']);
        $submit()->assertOk()->assertJsonPath('application.status', SuratIzinPenelitianApplication::STATUS_SUBMITTED);
    }

    public function test_individu_revision_and_kelompok_draft_do_not_overwrite_each_other(): void
    {
        [$applicant] = $this->completeMahasiswa();
        [, $member] = $this->completeMahasiswa();
        $revision = SuratIzinPenelitianApplication::create([
            'user_id' => $applicant->id,
            'status' => SuratIzinPenelitianApplication::STATUS_REVISION,
            'nama_instansi' => 'Instansi Revisi',
        ]);

        $this->actingAs($applicant, 'sanctum')
            ->getJson(self::BASE . '/draft?jenis=kelompok')
            ->assertOk()
            ->assertJsonPath('application', null);
        $kelompokId = $this->actingAs($applicant, 'sanctum')
            ->postJson(self::BASE . '/draft', $this->groupPayload([$member->nim => 'Judul']))
            ->assertOk()
            ->json('application.id');

        $this->assertNotSame($revision->id, $kelompokId);
        $this->assertSame('Instansi Revisi', $revision->fresh()->nama_instansi);
        $this->actingAs($applicant, 'sanctum')
            ->getJson(self::BASE . '/draft?jenis=individu')
            ->assertJsonPath('application.id', $revision->id);
    }

    public function test_tendik_list_labels_group_letters(): void
    {
        $tendik = $this->tendikPersuratan([SuratIzinPenelitianApplication::LETTER_TYPE]);
        [$application] = $this->groupApplication();
        $application->update(['assigned_to' => $tendik->id]);

        $response = $this->actingAs($tendik, 'sanctum')->getJson('/api/tendik/dashboard/tasks')->assertOk();
        $this->assertStringContainsString('Surat Izin Penelitian (Kelompok)', $response->getContent());
    }

    public function test_group_template_contract_and_letterhead_in_page_header(): void
    {
        $analysis = TemplatePlaceholderAssertions::analyzeDocx($this->templateFixture());
        $this->assertSame([], $analysis['syntax_errors']);
        $this->assertSame(
            ['unknown' => [], 'missing' => [], 'forbidden' => []],
            TemplatePlaceholderAssertions::contractViolations(
                $analysis['placeholders'],
                FinalTemplatePlaceholderContracts::SURAT_IZIN_PENELITIAN_KELOMPOK,
                FinalTemplatePlaceholderContracts::SURAT_IZIN_PENELITIAN_KELOMPOK,
                FinalTemplatePlaceholderContracts::FORBIDDEN_FINAL_PLACEHOLDERS,
            ),
        );

        // A header image repeats on every page; a body image would not.
        $this->assertStringContainsString('<w:drawing>', $this->zipEntry($this->templateFixture(), 'word/header1.xml'));
        $body = $this->zipEntry($this->templateFixture(), 'word/document.xml');
        $this->assertStringContainsString('<w:headerReference', $body);
        $this->assertStringNotContainsString('<w:titlePg', $body);
        $this->assertStringNotContainsString('image1.jpg', $body);
    }

    public function test_group_document_lists_every_student_with_their_own_judul(): void
    {
        [$application] = $this->groupApplication();
        $path = $this->generate($application, LetterDocumentArtifact::PHASE_PRODI_REVIEW, ['nomor_surat' => '28504/UN1/2026']);
        $file = Storage::disk('local')->path($path);
        $xml = $this->zipEntry($file, 'word/document.xml');
        $text = html_entity_decode((string) preg_replace('/<[^>]+>/', ' ', $xml), ENT_QUOTES | ENT_XML1);

        foreach (['Judul Penelitian', 'Khalishah Auliya', 'Analisis Koordinasi Proteksi', 'Anggota & Rekan', 'Analisis <Keandalan>', '28504/UN1/2026'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        $this->assertStringContainsString('Permohonan Izin Penelitian dan Pengambilan Data</w:t><w:br/><w:t>Untuk Proyek Akhir', $xml);
        $this->assertStringNotContainsString('Ethical Clearance', $text);
        $this->assertStringContainsString('<w:tblHeader/>', $xml);
        $this->assertStringContainsString('<w:drawing>', $this->zipEntry($file, 'word/header1.xml'));

        $application->update(['ethical_clearance' => true]);
        $path = $this->generate($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW);
        $xml = $this->zipEntry(Storage::disk('local')->path($path), 'word/document.xml');
        $text = strip_tags($xml);
        $this->assertStringContainsString('Permohonan Izin Penelitian, Pengambilan Data</w:t><w:br/><w:t>dan Ethical Clearance Untuk Proyek Akhir', $xml);
        $this->assertStringContainsString('izin penelitian, pengambilan data dan Ethical Clearance untuk proyek akhir di RSA UGM, bagi mahasiswa', $text);
        // The address keeps the plain institution name.
        $this->assertSame(1, substr_count($text, 'Rumah Sakit Akademik Universitas Gadjah Mada'));
    }

    public function test_group_letter_uses_the_compact_layout(): void
    {
        [$application] = $this->groupApplication();
        $path = $this->generate($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW);
        $xml = $this->zipEntry(Storage::disk('local')->path($path), 'word/document.xml');

        $this->assertStringContainsString('<w:sz w:val="22"/>', $xml);
        $this->assertStringNotContainsString('<w:sz w:val="24"/>', $xml);
        // Spacer lines above "Kepada" and "a.n." lose their extra space, text keeps its own.
        $this->assertStringNotContainsString('w:before="140"', $xml);
        $this->assertStringContainsString('w:before="184"', $xml);

        $application->update(['jenis_pengajuan' => 'individu', 'data_dibutuhkan' => 'data beban']);
        $path = $this->generate($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW);
        $xml = $this->zipEntry(Storage::disk('local')->path($path), 'word/document.xml');
        $this->assertStringContainsString('<w:sz w:val="24"/>', $xml);
        $this->assertStringContainsString('w:before="140"', $xml);
    }

    public function test_missing_group_template_or_judul_fails_clearly(): void
    {
        [$application] = $this->groupApplication();
        $members = $application->anggota_kelompok;
        $members[0]['judul'] = '';
        $application->update(['anggota_kelompok' => $members]);
        try {
            $this->generate($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW);
            $this->fail('A missing judul must not render.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('judul penelitian setiap anggota', $exception->getMessage());
        }

        config(['surat.template_surat_izin_penelitian_kelompok_cache_path' => storage_path('missing.docx')]);
        $this->expectExceptionMessage('Surat Izin Penelitian (Kelompok) tidak tersedia');
        $this->generate($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW);
    }

    public function test_hash_payload_has_group_data_only_for_group_letters(): void
    {
        [$application] = $this->groupApplication();
        $hash = $this->app->make(LetterDocumentSourceHashService::class);
        $payload = fn () => $hash->canonicalSuratIzinPenelitianPayload($application, LetterDocumentArtifact::PHASE_TENDIK_REVIEW, []);

        $before = $payload();
        $this->assertCount(1, $before['group']['anggota']);
        $members = $application->anggota_kelompok;
        $members[0]['judul'] = 'Judul Baru';
        $application->update(['anggota_kelompok' => $members]);
        $this->assertNotSame($before, $payload());

        $application->update(['jenis_pengajuan' => 'individu']);
        $this->assertArrayNotHasKey('group', $payload());
        $this->assertArrayHasKey('objek_penelitian', $payload()['application']);
    }

    /**
     * @param array<string, string> $members nim => judul
     * @return array<string, mixed>
     */
    private function groupPayload(array $members = []): array
    {
        return $this->letterFields() + [
            'jenis_pengajuan' => 'kelompok',
            'anggota_kelompok' => json_encode(array_map(
                fn ($nim, $judul) => ['nim' => (string) $nim, 'judul' => $judul],
                array_keys($members),
                $members,
            )),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function letterFields(): array
    {
        return [
            'nama_penerima' => 'Direktur Utama',
            'jabatan_penerima' => 'Direktur Utama',
            'nama_instansi' => 'Rumah Sakit Akademik Universitas Gadjah Mada',
            'alamat_jalan' => 'Jl. Kabupaten, Kranggahan I',
            'alamat_kelurahan' => 'Trihanggo',
            'alamat_kecamatan' => 'Gamping',
            'alamat_kota_kabupaten' => 'Sleman',
            'alamat_provinsi' => 'Daerah Istimewa Yogyakarta',
            'kode_pos' => '55291',
            'objek_penelitian' => 'di RSA UGM',
            'judul_proyek_akhir' => 'Analisis Koordinasi Proteksi Sistem Distribusi',
            'dosen_pembimbing' => "Ir. Ma'un Budiyanto, S.T., M.T., IPU",
            'tgl_mulai' => '2026-12-10',
            'tgl_selesai' => '2027-02-10',
        ];
    }

    /**
     * @return array{0: SuratIzinPenelitianApplication, 1: User}
     */
    private function groupApplication(): array
    {
        $department = $this->department(['name' => 'Departemen Teknik Elektro dan Informatika']);
        $program = $this->studyProgram($department, ['name' => 'Teknologi Rekayasa Elektro', 'code' => 'TRE']);
        [$student] = $this->completeMahasiswa(['name' => 'Khalishah Auliya'], [
            'nim' => '23/522858/SV/23796',
            'nama_lengkap' => 'Khalishah Auliya',
        ], $program);
        $this->akademik('kaprodi', ['study_program_id' => $program->id]);
        $this->akademik('kadep', ['department_id' => $department->id, 'name' => 'Kadep Penelitian', 'nip' => '196501011990031001']);

        $application = SuratIzinPenelitianApplication::create($this->letterFields() + [
            'user_id' => $student->id,
            'mahasiswa_profile_id' => $student->mahasiswaProfile?->id,
            'jenis_pengajuan' => 'kelompok',
            'anggota_kelompok' => [[
                'nim' => '23/523160/SV/23866',
                'nama' => 'Anggota & Rekan',
                'prodi' => 'Teknologi Rekayasa Elektro',
                'kode_prodi' => 'TRE',
                'judul' => 'Analisis <Keandalan>',
            ]],
            'status' => SuratIzinPenelitianApplication::STATUS_SUBMITTED,
            'submitted_at' => '2026-12-03 09:00:00',
        ]);

        return [$application, $student];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function generate(SuratIzinPenelitianApplication $application, string $phase, array $overrides = []): string
    {
        return $this->app->make(SuratIzinPenelitianDocumentGenerationService::class)
            ->generateDocumentForPhase($application->fresh(), $phase, $overrides + ['tanggal_surat' => '2026-12-03']);
    }

    private function bindPreviewStack(): void
    {
        $this->app->instance(SuratIzinPenelitianDocumentGenerationService::class, new SuratIzinPenelitianFakeDocumentGenerationService());
        $this->app->instance(DocumentConverter::class, new SuratTugasFakeDocumentConverter());
        $this->app->forgetInstance(SuratIzinPenelitianPreviewGenerationService::class);
    }

    private function templateFixture(): string
    {
        return base_path('tests/Fixtures/templates/surat_izin_penelitian_kelompok_template.docx');
    }

    private function zipEntry(string $path, string $entry): string
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path));
        $content = $zip->getFromName($entry);
        $zip->close();
        $this->assertIsString($content, "{$entry} missing");

        return $content;
    }
}
