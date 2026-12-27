<?php

namespace Tests\Feature\Workflow;

use App\Enums\UserStatus;
use App\Models\LetterDocumentArtifact;
use App\Models\SuratPengantarPraktikIndustriApplication;
use App\Models\User;
use App\Services\LetterDocumentSourceHashService;
use App\Services\SuratPengantarPraktikIndustriDocumentGenerationService;
use App\Support\MagangGroupTableBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FinalTemplatePlaceholderContracts;
use Tests\Support\TemplatePlaceholderAssertions;
use Tests\TestCase;

class SuratPengantarPraktikIndustriGroupTest extends TestCase
{
    use RefreshDatabase;
    use WorkflowTestHelpers;

    private ?string $tempParafPath = null;

    protected function tearDown(): void
    {
        if ($this->tempParafPath && is_file($this->tempParafPath)) {
            @unlink($this->tempParafPath);
        }

        parent::tearDown();
    }

    public function test_migration_adds_columns_and_existing_rows_are_individual(): void
    {
        $this->assertTrue(Schema::hasColumns('surat_pengantar_praktik_industri_applications', ['jenis_pengajuan', 'anggota_kelompok']));

        $application = $this->praktikIndustriApplication();
        $fresh = SuratPengantarPraktikIndustriApplication::find($application->id);

        $this->assertSame(SuratPengantarPraktikIndustriApplication::JENIS_INDIVIDU, $fresh->jenis_pengajuan);
        $this->assertNull($fresh->anggota_kelompok);
        $this->assertFalse($fresh->isKelompok());
        $this->assertSame([], $fresh->anggotaKelompok());
    }

    public function test_lookup_returns_only_printable_fields(): void
    {
        [$applicant] = $this->completeMahasiswa([], ['nim' => '24/111111/SV/11111']);
        [$member] = $this->completeMahasiswa(['name' => 'Dea Aulia Fauzia', 'phone' => '08123'], ['nim' => '24/535235/SV/24177']);

        $response = $this->actingAs($applicant, 'sanctum')
            ->getJson('/api/mahasiswa/surat-pengantar-praktik-industri/lookup-nim?nim=' . urlencode(' 24/535235/sv/24177 '))
            ->assertOk()
            ->assertJsonPath('member.nama', 'Dea Aulia Fauzia')
            ->assertJsonPath('member.nim', '24/535235/SV/24177');

        $this->assertSame(['kode_prodi', 'nama', 'nim', 'prodi'], collect($response->json('member'))->keys()->sort()->values()->all());
        $this->assertStringNotContainsString($member->email, $response->getContent());
    }

    public function test_lookup_rejects_unknown_own_and_suspended_nim(): void
    {
        [$applicant] = $this->completeMahasiswa([], ['nim' => '24/111111/SV/11111']);
        $this->completeMahasiswa(['status' => UserStatus::Suspended], ['nim' => '24/222222/SV/22222']);

        $this->actingAs($applicant, 'sanctum')
            ->getJson('/api/mahasiswa/surat-pengantar-praktik-industri/lookup-nim?nim=24/999999/SV/99999')
            ->assertStatus(422)
            ->assertJsonPath('message', 'NIM 24/999999/SV/99999 tidak terdaftar sebagai mahasiswa.');

        $this->actingAs($applicant, 'sanctum')
            ->getJson('/api/mahasiswa/surat-pengantar-praktik-industri/lookup-nim?nim=24/111111/SV/11111')
            ->assertStatus(422);

        $this->actingAs($applicant, 'sanctum')
            ->getJson('/api/mahasiswa/surat-pengantar-praktik-industri/lookup-nim?nim=24/222222/SV/22222')
            ->assertStatus(422);
    }

    public function test_lookup_is_mahasiswa_only_and_throttled(): void
    {
        [$applicant] = $this->completeMahasiswa();
        $tendik = $this->tendikPersuratan([SuratPengantarPraktikIndustriApplication::LETTER_TYPE]);

        $this->actingAs($tendik, 'sanctum')
            ->getJson('/api/mahasiswa/surat-pengantar-praktik-industri/lookup-nim?nim=1')
            ->assertForbidden();

        for ($i = 0; $i < 20; $i++) {
            $this->actingAs($applicant, 'sanctum')
                ->getJson('/api/mahasiswa/surat-pengantar-praktik-industri/lookup-nim?nim=X' . $i)
                ->assertStatus(422);
        }

        $this->actingAs($applicant, 'sanctum')
            ->getJson('/api/mahasiswa/surat-pengantar-praktik-industri/lookup-nim?nim=X21')
            ->assertStatus(429);
    }

    public function test_draft_saves_group_snapshot_from_database_not_from_browser(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        [$applicant] = $this->completeMahasiswa([], ['nim' => '24/111111/SV/11111']);
        $this->completeMahasiswa(['name' => 'Nama Asli Dari Database'], ['nim' => '24/535235/SV/24177']);

        $this->actingAs($applicant, 'sanctum')
            ->post('/api/mahasiswa/surat-pengantar-praktik-industri/draft', array_merge($this->validDraftPayload(), [
                'proposal_kegiatan_praktik_industri' => UploadedFile::fake()->create('proposal.pdf', 100, 'application/pdf'),
                'jenis_pengajuan' => 'kelompok',
                'anggota_kelompok' => json_encode([['nim' => '24/535235/sv/24177', 'nama' => 'Nama Palsu']]),
            ]))
            ->assertOk()
            ->assertJsonPath('application.jenis_pengajuan', 'kelompok')
            ->assertJsonPath('application.anggota_kelompok.0.nama', 'Nama Asli Dari Database')
            ->assertJsonPath('application.anggota_kelompok.0.nim', '24/535235/SV/24177')
            ->assertJsonMissingPath('application.anggota_kelompok.0.user_id')
            ->assertJsonMissingPath('application.anggota_kelompok.0.mahasiswa_profile_id');

        // Switching back to individu clears the members.
        $this->actingAs($applicant, 'sanctum')
            ->post('/api/mahasiswa/surat-pengantar-praktik-industri/draft', array_merge($this->validDraftPayload(), [
                'jenis_pengajuan' => 'individu',
                'anggota_kelompok' => json_encode(['24/535235/SV/24177']),
            ]))
            ->assertOk()
            ->assertJsonPath('application.jenis_pengajuan', 'individu')
            ->assertJsonPath('application.anggota_kelompok', null);
    }

    public function test_draft_without_jenis_keeps_existing_group_data(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        [$applicant] = $this->completeMahasiswa();
        [, $memberProfile] = $this->completeMahasiswa();
        $this->praktikIndustriApplication($applicant, [
            'status' => SuratPengantarPraktikIndustriApplication::STATUS_DRAFT,
            'jenis_pengajuan' => 'kelompok',
            'anggota_kelompok' => [['nim' => $memberProfile->nim, 'nama' => 'X', 'prodi' => 'Y']],
        ]);
        $this->attachProposal($applicant);

        $this->actingAs($applicant, 'sanctum')
            ->post('/api/mahasiswa/surat-pengantar-praktik-industri/draft', $this->validDraftPayload())
            ->assertOk()
            ->assertJsonPath('application.jenis_pengajuan', 'kelompok');
    }

    public function test_revision_of_one_jenis_does_not_block_or_get_overwritten_by_the_other_jenis(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $this->tendikPersuratan([SuratPengantarPraktikIndustriApplication::LETTER_TYPE]);
        [$applicant] = $this->completeMahasiswa();
        [, $memberProfile] = $this->completeMahasiswa();
        $revision = $this->praktikIndustriApplication($applicant, [
            'status' => SuratPengantarPraktikIndustriApplication::STATUS_REVISION,
            'jenis_pengajuan' => 'individu',
            'nama_perusahaan' => 'PT Revisi Individu',
        ]);
        $this->attachRegistryDocument($revision, SuratPengantarPraktikIndustriApplication::LETTER_TYPE, 'proposal');

        // Picking Kelompok does not open the Individu revision.
        $this->actingAs($applicant, 'sanctum')
            ->getJson('/api/mahasiswa/surat-pengantar-praktik-industri/draft?jenis=kelompok')
            ->assertOk()
            ->assertJsonPath('application', null);

        // Saving a Kelompok draft creates a separate letter.
        $kelompokId = $this->actingAs($applicant, 'sanctum')
            ->post('/api/mahasiswa/surat-pengantar-praktik-industri/draft', array_merge($this->validDraftPayload(), [
                'nama_perusahaan' => 'PT Kelompok',
                'proposal_kegiatan_praktik_industri' => UploadedFile::fake()->create('proposal.pdf', 100, 'application/pdf'),
                'jenis_pengajuan' => 'kelompok',
                'anggota_kelompok' => json_encode([$memberProfile->nim]),
            ]))
            ->assertOk()
            ->assertJsonPath('application.jenis_pengajuan', 'kelompok')
            ->json('application.id');

        $this->assertNotSame($revision->id, $kelompokId);
        $revision->refresh();
        $this->assertSame(SuratPengantarPraktikIndustriApplication::STATUS_REVISION, $revision->status);
        $this->assertSame('individu', $revision->jenis_pengajuan);
        $this->assertSame('PT Revisi Individu', $revision->nama_perusahaan);

        // Each jenis reopens its own letter.
        $this->actingAs($applicant, 'sanctum')
            ->getJson('/api/mahasiswa/surat-pengantar-praktik-industri/draft?jenis=individu')
            ->assertOk()
            ->assertJsonPath('application.id', $revision->id);
        $this->actingAs($applicant, 'sanctum')
            ->getJson('/api/mahasiswa/surat-pengantar-praktik-industri/draft?jenis=kelompok')
            ->assertOk()
            ->assertJsonPath('application.id', $kelompokId);

        // Submitting the Individu revision leaves the Kelompok draft alone, and vice versa.
        $this->mockPraktikIndustriPreviewGenerationAlwaysReady();
        $this->actingAs($applicant, 'sanctum')
            ->postJson('/api/mahasiswa/surat-pengantar-praktik-industri/submit?jenis=individu')
            ->assertOk()
            ->assertJsonPath('application.id', $revision->id)
            ->assertJsonPath('application.status', SuratPengantarPraktikIndustriApplication::STATUS_SUBMITTED);
        $this->assertSame(
            SuratPengantarPraktikIndustriApplication::STATUS_DRAFT,
            SuratPengantarPraktikIndustriApplication::find($kelompokId)->status,
        );

        $this->actingAs($applicant, 'sanctum')
            ->postJson('/api/mahasiswa/surat-pengantar-praktik-industri/submit?jenis=kelompok')
            ->assertOk()
            ->assertJsonPath('application.id', $kelompokId)
            ->assertJsonPath('application.status', SuratPengantarPraktikIndustriApplication::STATUS_SUBMITTED);
    }

    public function test_plain_draft_still_follows_the_chosen_jenis(): void
    {
        [$applicant] = $this->completeMahasiswa();
        $draft = $this->praktikIndustriApplication($applicant, [
            'status' => SuratPengantarPraktikIndustriApplication::STATUS_DRAFT,
            'jenis_pengajuan' => 'individu',
        ]);

        $this->actingAs($applicant, 'sanctum')
            ->getJson('/api/mahasiswa/surat-pengantar-praktik-industri/draft?jenis=kelompok')
            ->assertOk()
            ->assertJsonPath('application.id', $draft->id);
    }

    public function test_group_validation_limits_duplicates_and_own_nim(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        [$applicant, $applicantProfile] = $this->completeMahasiswa();
        $nims = [];
        for ($i = 0; $i < 11; $i++) {
            [, $profile] = $this->completeMahasiswa();
            $nims[] = $profile->nim;
        }
        $this->praktikIndustriApplication($applicant, ['status' => SuratPengantarPraktikIndustriApplication::STATUS_DRAFT]);
        $this->attachProposal($applicant);

        $post = fn (array $members) => $this->actingAs($applicant, 'sanctum')
            ->post('/api/mahasiswa/surat-pengantar-praktik-industri/draft', array_merge($this->validDraftPayload(), [
                'jenis_pengajuan' => 'kelompok',
                'anggota_kelompok' => json_encode($members),
            ]));

        $post(array_slice($nims, 0, 10))->assertOk();
        $this->assertCount(10, SuratPengantarPraktikIndustriApplication::where('user_id', $applicant->id)->first()->anggotaKelompok());

        $post($nims)->assertStatus(422)->assertJsonPath('errors.anggota_kelompok.0', 'Anggota kelompok maksimal 10 orang (di luar pengaju).');
        $post([$nims[0], $nims[0]])->assertStatus(422);
        $post([$applicantProfile->nim])->assertStatus(422);
        $post(['bukan-nim-valid'])->assertStatus(422);

        $this->actingAs($applicant, 'sanctum')
            ->post('/api/mahasiswa/surat-pengantar-praktik-industri/draft', array_merge($this->validDraftPayload(), [
                'jenis_pengajuan' => 'rombongan',
            ]))
            ->assertStatus(422);
    }

    public function test_group_submit_requires_a_member_and_refreshes_snapshot(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $this->tendikPersuratan([SuratPengantarPraktikIndustriApplication::LETTER_TYPE]);
        [$applicant] = $this->completeMahasiswa();
        [$member, $memberProfile] = $this->completeMahasiswa(['name' => 'Nama Lama']);
        $application = $this->praktikIndustriApplication($applicant, [
            'status' => SuratPengantarPraktikIndustriApplication::STATUS_DRAFT,
            'jenis_pengajuan' => 'kelompok',
            'anggota_kelompok' => [],
        ]);
        $this->attachProposal($applicant);
        $this->mockPraktikIndustriPreviewGenerationAlwaysReady();

        $this->actingAs($applicant, 'sanctum')
            ->postJson('/api/mahasiswa/surat-pengantar-praktik-industri/submit')
            ->assertStatus(422)
            ->assertJsonPath('errors.anggota_kelompok.0', 'Surat kelompok wajib memiliki minimal 1 anggota selain pengaju.');

        $application->update(['anggota_kelompok' => [['nim' => $memberProfile->nim, 'nama' => 'Nama Lama', 'prodi' => 'X']]]);
        $member->update(['name' => 'Nama Baru']);

        $this->actingAs($applicant, 'sanctum')
            ->postJson('/api/mahasiswa/surat-pengantar-praktik-industri/submit')
            ->assertOk()
            ->assertJsonPath('application.status', SuratPengantarPraktikIndustriApplication::STATUS_SUBMITTED)
            ->assertJsonPath('application.anggota_kelompok.0.nama', 'Nama Baru');
    }

    public function test_individual_hash_payload_has_no_group_data(): void
    {
        $application = $this->praktikIndustriApplication();
        $payload = $this->app->make(LetterDocumentSourceHashService::class)->canonicalPraktikIndustriPayload(
            $application->fresh(),
            LetterDocumentArtifact::PHASE_TENDIK_REVIEW,
            ['include_nomor_pengantar' => false, 'include_paraf_pengantar' => false, 'include_kadep_ttd_pengantar' => false],
            ['tanggal_surat' => '2026-05-20'],
        );

        $this->assertArrayNotHasKey('group', $payload);
        $this->assertStringNotContainsString('jenis_pengajuan', json_encode($payload));
    }

    public function test_group_hash_changes_when_members_change(): void
    {
        [$applicant] = $this->completeMahasiswa();
        $application = $this->praktikIndustriApplication($applicant, [
            'jenis_pengajuan' => 'kelompok',
            'anggota_kelompok' => [['nim' => '1', 'nama' => 'A', 'prodi' => 'P']],
        ]);
        $service = $this->app->make(LetterDocumentSourceHashService::class);
        $flags = ['include_nomor_pengantar' => false, 'include_paraf_pengantar' => false, 'include_kadep_ttd_pengantar' => false];

        $before = $service->hashForPraktikIndustri($application->fresh(), LetterDocumentArtifact::PHASE_TENDIK_REVIEW, $flags, ['tanggal_surat' => '2026-05-20']);
        $application->update(['anggota_kelompok' => [['nim' => '2', 'nama' => 'B', 'prodi' => 'P']]]);
        $after = $service->hashForPraktikIndustri($application->fresh(), LetterDocumentArtifact::PHASE_TENDIK_REVIEW, $flags, ['tanggal_surat' => '2026-05-20']);

        $this->assertNotSame($before, $after);
    }

    public function test_table_orders_applicant_prodi_first_and_merges_same_prodi(): void
    {
        $rows = MagangGroupTableBuilder::orderRows(
            ['nama' => 'Pengaju', 'nim' => '1', 'prodi' => 'TRIK'],
            [
                ['nama' => 'Lain 1', 'nim' => '2', 'prodi' => 'TRPL'],
                ['nama' => 'Sama 1', 'nim' => '3', 'prodi' => 'TRIK'],
                ['nama' => 'Lain 2', 'nim' => '4', 'prodi' => 'TRPL'],
            ],
        );

        $this->assertSame(['Pengaju', 'Sama 1', 'Lain 1', 'Lain 2'], array_column($rows, 'nama'));

        $xml = MagangGroupTableBuilder::tableXml($rows);
        $this->assertSame(2, substr_count($xml, '<w:vMerge w:val="restart"/>'));
        $this->assertSame(2, substr_count($xml, '<w:vMerge/>'));
        $this->assertSame(1, substr_count($xml, '>TRIK<'));
        $this->assertSame(1, substr_count($xml, '>TRPL<'));
    }

    public function test_table_escapes_names(): void
    {
        $xml = MagangGroupTableBuilder::tableXml([['nama' => 'A & B <x>', 'nim' => '1', 'prodi' => 'P']]);

        $this->assertStringContainsString('A &amp; B &lt;x&gt;', $xml);
        $this->assertStringNotContainsString('vMerge', $xml);
    }

    public function test_group_template_has_individual_placeholders_except_student_lines(): void
    {
        $analysis = TemplatePlaceholderAssertions::analyzeDocx($this->groupTemplateFixture());
        $expected = array_values(array_diff(
            FinalTemplatePlaceholderContracts::MAGANG,
            ['nama', 'nim', 'prodi'],
        ));
        $expected[] = 'tabel_anggota';
        sort($expected);
        $actual = $analysis['placeholders'];
        sort($actual);

        $this->assertSame([], $analysis['syntax_errors']);
        $this->assertSame($expected, array_values(array_unique($actual)));
    }

    public function test_missing_group_template_fails_clearly_instead_of_using_individual(): void
    {
        [$application, $kadep] = $this->groupPhaseApplication();
        config(['surat.template_surat_pengantar_praktik_industri_kelompok_cache_path' => storage_path('app/testing/missing-kelompok.docx')]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('template cache Surat Pengantar Praktik Industri (Kelompok) tidak tersedia');

        $this->app->make(SuratPengantarPraktikIndustriDocumentGenerationService::class)->generateDocumentForPhase(
            $application->fresh(),
            LetterDocumentArtifact::PHASE_TENDIK_REVIEW,
            ['tanggal_surat' => '2026-05-20', 'official_kadep' => $kadep],
        );
    }

    public function test_group_document_replaces_identity_lines_with_member_table(): void
    {
        [$application, $kadep] = $this->groupPhaseApplication();

        $path = $this->app->make(SuratPengantarPraktikIndustriDocumentGenerationService::class)->generateDocumentForPhase(
            $application->fresh(),
            LetterDocumentArtifact::PHASE_MAHASISWA_REVIEW,
            [
                'nomor_surat_pengantar' => 'MAG/001',
                'tanggal_surat' => '2026-05-21',
                'official_kadep' => $kadep,
            ],
        );

        $xml = implode("\n", TemplatePlaceholderAssertions::wordXmlEntries(Storage::disk('local')->path($path)));
        $text = html_entity_decode((string) preg_replace('/<[^>]+>/', ' ', $xml), ENT_QUOTES | ENT_XML1, 'UTF-8');

        $this->assertSame([], TemplatePlaceholderAssertions::unresolvedPlaceholdersInXml($xml));
        $this->assertSame(1, substr_count($xml, '<w:tbl>'));
        // Applicant, same-prodi member, other-prodi member: 3 data rows + header.
        $this->assertSame(4, substr_count($xml, '<w:tr>'));
        $this->assertSame(1, substr_count($xml, '<w:vMerge w:val="restart"/>'));
        foreach (['Pengaju Kelompok', 'Anggota Satu Prodi', 'Anggota Beda Prodi', '22/000001/SV/00001', '22/000002/SV/00002', '22/000003/SV/00003'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        $this->assertStringNotContainsString('Program Studi :', preg_replace('/\s+/', ' ', $text));
        // Wording of the group letters, not of the individual template.
        $this->assertStringContainsString('Demikian permohonan ini, atas perhatian dan kerjasamanya', $text);
        $this->assertStringContainsString('SV UGM', $text);
        // Signature block still names the department.
        $this->assertStringContainsString('Teknik Elektro dan Informatika', $text);
        $this->assertLessThan(strpos($text, 'Anggota Satu Prodi'), strpos($text, 'Pengaju Kelompok'));
        $this->assertLessThan(strpos($text, 'Anggota Beda Prodi'), strpos($text, 'Anggota Satu Prodi'));
    }

    public function test_group_document_refuses_to_render_without_members(): void
    {
        [$application, $kadep] = $this->groupPhaseApplication();
        $application->update(['anggota_kelompok' => []]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('anggota kelompok belum diisi');

        $this->app->make(SuratPengantarPraktikIndustriDocumentGenerationService::class)->generateDocumentForPhase(
            $application->fresh(),
            LetterDocumentArtifact::PHASE_TENDIK_REVIEW,
            ['tanggal_surat' => '2026-05-20', 'official_kadep' => $kadep],
        );
    }

    /**
     * @return array{0: SuratPengantarPraktikIndustriApplication, 1: User}
     */
    private function groupPhaseApplication(): array
    {
        Storage::fake('local');
        Storage::fake('public');
        config(['surat.template_surat_pengantar_praktik_industri_kelompok_cache_path' => $this->groupTemplateFixture()]);
        Storage::disk('public')->put('profiles/signatures/group-kadep.png', $this->pngBytes());
        $this->tempParafPath = tempnam(sys_get_temp_dir(), 'pi_paraf_') . '.png';
        file_put_contents($this->tempParafPath, $this->pngBytes());
        config(['surat.global_paraf_path' => $this->tempParafPath]);

        $department = $this->department(['name' => 'Departemen Teknik Elektro dan Informatika']);
        $trik = $this->studyProgram($department, ['name' => 'Teknologi Rekayasa Instrumentasi dan Kontrol', 'code' => 'TRIK']);
        $trpl = $this->studyProgram($department, ['name' => 'Teknologi Rekayasa Perangkat Lunak', 'code' => 'TRPL']);

        [$applicant] = $this->completeMahasiswa(['name' => 'Pengaju Kelompok'], ['nim' => '22/000001/SV/00001'], $trik);
        $this->akademik('kaprodi', ['study_program_id' => $trik->id]);
        $kadep = $this->akademik('kadep', [
            'department_id' => $department->id,
            'name' => 'Kadep Kelompok',
            'nip' => '196501011990031001',
            'signature_path' => 'profiles/signatures/group-kadep.png',
        ]);

        $application = $this->praktikIndustriApplication($applicant, [
            'jenis_pengajuan' => 'kelompok',
            'anggota_kelompok' => [
                ['nim' => '22/000003/SV/00003', 'nama' => 'Anggota Beda Prodi', 'prodi' => $trpl->name],
                ['nim' => '22/000002/SV/00002', 'nama' => 'Anggota Satu Prodi', 'prodi' => $trik->name],
            ],
            'submitted_at' => '2026-05-20 09:00:00',
        ]);

        return [$application, $kadep];
    }

    private function attachProposal(User $student): void
    {
        $application = SuratPengantarPraktikIndustriApplication::where('user_id', $student->id)->latest()->firstOrFail();
        $this->attachRegistryDocument($application, SuratPengantarPraktikIndustriApplication::LETTER_TYPE, 'proposal');
    }

    /**
     * @return array<string, string>
     */
    private function validDraftPayload(): array
    {
        return [
            'nama_penerima' => 'HR Department',
            'jabatan_penerima' => 'Kepala Divisi Teknologi',
            'nama_perusahaan' => 'PT Test',
            'alamat_jalan' => 'Jl. Test No. 1',
            'alamat_kelurahan' => 'Caturtunggal',
            'alamat_kecamatan' => 'Depok',
            'alamat_kota_kabupaten' => 'Sleman',
            'alamat_provinsi' => 'Daerah Istimewa Yogyakarta',
            'kode_pos' => '55281',
            'peran' => 'Software Engineer Intern',
            'tgl_mulai' => '2026-06-01',
            'tgl_selesai' => '2026-08-31',
            'dosen_pembimbing_dpa' => 'Dr. Test',
        ];
    }

    /** Committed copy of the group template (the live cache is not in git). */
    private function groupTemplateFixture(): string
    {
        return base_path('tests/Fixtures/templates/surat_pengantar_praktik_industri_kelompok_template.docx');
    }

    private function pngBytes(): string
    {
        return base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
            true,
        );
    }
}
