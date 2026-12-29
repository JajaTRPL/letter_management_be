<?php

namespace Tests\Feature\Workflow;

use App\Models\LetterDocumentArtifact;
use App\Models\SuratIzinPenelitianApplication;
use App\Models\User;
use App\Services\LetterDocumentSourceHashService;
use App\Services\SuratIzinPenelitianDocumentGenerationService;
use App\Services\SuratIzinPenelitianPhaseResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\FinalTemplatePlaceholderContracts;
use Tests\Support\TemplatePlaceholderAssertions;
use Tests\TestCase;

/**
 * Renders the real Surat Izin Penelitian template (tests/Fixtures copy of the
 * Google Docs template) and checks the letter text, the phase gates and that
 * no placeholder is left behind.
 */
class SuratIzinPenelitianDocumentGenerationTest extends TestCase
{
    use RefreshDatabase;
    use WorkflowTestHelpers;

    private ?string $tempParafPath = null;
    private ?string $tempTemplatePath = null;

    protected function setUp(): void
    {
        parent::setUp();

        $fixture = base_path('tests/Fixtures/templates/surat_izin_penelitian_template.docx');
        $this->tempTemplatePath = tempnam(sys_get_temp_dir(), 'sip_tpl_') . '.docx';
        copy($fixture, $this->tempTemplatePath);
        config(['surat.template_surat_izin_penelitian_cache_path' => $this->tempTemplatePath]);
    }

    protected function tearDown(): void
    {
        foreach ([$this->tempParafPath, $this->tempTemplatePath] as $path) {
            if ($path && is_file($path)) {
                @unlink($path);
            }
        }
        parent::tearDown();
    }

    public function test_template_matches_the_final_placeholder_contract(): void
    {
        $analysis = TemplatePlaceholderAssertions::analyzeDocx($this->tempTemplatePath);
        $this->assertSame([], $analysis['syntax_errors']);

        $violations = TemplatePlaceholderAssertions::contractViolations(
            $analysis['placeholders'],
            FinalTemplatePlaceholderContracts::SURAT_IZIN_PENELITIAN,
            FinalTemplatePlaceholderContracts::SURAT_IZIN_PENELITIAN,
            FinalTemplatePlaceholderContracts::FORBIDDEN_FINAL_PLACEHOLDERS,
        );

        $this->assertSame(['unknown' => [], 'missing' => [], 'forbidden' => []], $violations);
    }

    public function test_prodi_phase_renders_the_full_letter_with_number(): void
    {
        [$application, $kadep] = $this->phaseApplication();

        $path = $this->service()->generateDocumentForPhase($application->fresh(), LetterDocumentArtifact::PHASE_PRODI_REVIEW, [
            'nomor_surat' => '26394/UN1/SV.2.6/DTEDI/PK.01.06/2026',
            'tanggal_surat' => '2026-11-10',
            'official_kadep' => $kadep,
        ]);

        $this->assertStringStartsWith(
            'letter-document-artifacts/surat-izin-penelitian/' . $application->id . '/' . LetterDocumentArtifact::PHASE_PRODI_REVIEW . '/source_',
            $path,
        );

        $xml = $this->docxXml($path);
        $text = $this->plainText($xml);
        foreach ([
            '26394/UN1/SV.2.6/DTEDI/PK.01.06/2026',
            '10 November 2026',
            'Yth. Bapak Maristya Yoga Pratama',
            'Human Resources Manager',
            'Suitmedia Digital Agency',
            'Jl. Contoh No. 12, Kel. Contoh, Kec. Contoh,',
            'Kota Contoh, Provinsi Contoh 12345',
            'dengan memanfaatkan salah satu proyek Rejuvenasi Corporate Website milik Suitmedia Digital Agency, bagi mahasiswa',
            'Assifa Khairu Nisa',
            '23/513234/SV/22202',
            'Teknologi Rekayasa Perangkat Lunak',
            'Teknik Elektro dan Informatika',
            'Divi Galih Prasetyo Putri, S.Kom., M.Kom.',
            "\u{201C}Analisis dan Perancangan Kebutuhan Sistem Website\u{201D}",
            '01 Oktober 2026',
            '10 Februari 2027',
            'meliputi : stakeholder requirements, business process.',
            'Ketua Program Studi TRPL',
            'Kadep Penelitian',
            '196501011990031001',
        ] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }

        $this->assertSame([], TemplatePlaceholderAssertions::unresolvedPlaceholdersInXml($xml));
        $this->assertDatabaseCount('letter_document_artifacts', 0);
    }

    public function test_tendik_phase_has_no_number_and_needs_no_signature(): void
    {
        [$application, $kadep] = $this->phaseApplication(['signature_path' => null]);

        $path = $this->service()->generateDocumentForPhase($application->fresh(), LetterDocumentArtifact::PHASE_TENDIK_REVIEW, [
            'nomor_surat' => 'TIDAK/BOLEH/TAMPIL',
            'tanggal_surat' => '2026-11-09',
            'official_kadep' => $kadep,
        ]);

        $xml = $this->docxXml($path);
        $this->assertStringNotContainsString('TIDAK/BOLEH/TAMPIL', $this->plainText($xml));
        $this->assertSame([], TemplatePlaceholderAssertions::unresolvedPlaceholdersInXml($xml));
    }

    public function test_mahasiswa_phase_embeds_signature_and_requires_it(): void
    {
        [$application, $kadep] = $this->phaseApplication();

        $path = $this->service()->generateDocumentForPhase($application->fresh(), LetterDocumentArtifact::PHASE_MAHASISWA_REVIEW, [
            'nomor_surat' => 'NO/FINAL/1',
            'tanggal_surat' => '2026-11-10',
            'official_kadep' => $kadep,
        ]);
        $xml = $this->docxXml($path);
        $this->assertStringContainsString('NO/FINAL/1', $this->plainText($xml));
        $this->assertStringContainsString('<w:drawing', $xml, 'Kadep TTD / paraf images should be embedded.');
        $this->assertSame([], TemplatePlaceholderAssertions::unresolvedPlaceholdersInXml($xml));

        $kadep->forceFill(['signature_path' => null])->save();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('tanda tangan Kadep belum tersedia');
        $this->service()->generateDocumentForPhase($application->fresh(), LetterDocumentArtifact::PHASE_MAHASISWA_REVIEW, [
            'nomor_surat' => 'NO/FINAL/2',
            'tanggal_surat' => '2026-11-10',
            'official_kadep' => $kadep->fresh(),
        ]);
    }

    public function test_missing_letter_data_is_refused_instead_of_printing_blanks(): void
    {
        [$application, $kadep] = $this->phaseApplication();
        $application->forceFill(['nama_instansi' => null])->saveQuietly();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('nama instansi wajib tersedia');

        $this->service()->generateDocumentForPhase($application->fresh(), LetterDocumentArtifact::PHASE_TENDIK_REVIEW, [
            'tanggal_surat' => '2026-11-09',
            'official_kadep' => $kadep,
        ]);
    }

    public function test_source_hash_follows_rendered_fields_only(): void
    {
        [$application] = $this->phaseApplication();
        $hashes = $this->app->make(LetterDocumentSourceHashService::class);
        $resolver = $this->app->make(SuratIzinPenelitianPhaseResolver::class);
        $phase = LetterDocumentArtifact::PHASE_PRODI_REVIEW;
        $flags = $resolver->phaseFlagsFor($application, $phase);
        $hash = fn (SuratIzinPenelitianApplication $app) => $hashes->hashForSuratIzinPenelitian($app, $phase, $flags, ['tanggal_surat' => '2026-11-10']);

        $original = $hash($application->fresh());
        $this->assertSame($original, $hash($application->fresh()), 'Same inputs must give the same hash.');

        $application->forceFill(['revision_note' => 'catatan', 'assigned_to' => null])->saveQuietly();
        $this->assertSame($original, $hash($application->fresh()), 'Workflow metadata must not change the hash.');

        $application->forceFill(['judul_proyek_akhir' => 'Judul Lain'])->saveQuietly();
        $this->assertNotSame($original, $hash($application->fresh()), 'A rendered field must change the hash.');
    }

    public function test_ampersand_and_angle_brackets_are_printed_and_keep_the_docx_valid(): void
    {
        [$application, $kadep] = $this->phaseApplication();
        $application->update([
            'nama_instansi' => 'Suitmedia R&D',
            'objek_penelitian' => 'proyek <Website> & Aplikasi',
            'data_dibutuhkan' => 'proses bisnis & nilai > 3',
        ]);

        $path = $this->service()->generateDocumentForPhase(
            $application->fresh(),
            LetterDocumentArtifact::PHASE_TENDIK_REVIEW,
            ['tanggal_surat' => '2026-05-20', 'official_kadep' => $kadep],
        );

        foreach (TemplatePlaceholderAssertions::wordXmlEntries(Storage::disk('local')->path($path)) as $entry => $entryXml) {
            $this->assertTrue((new \DOMDocument())->loadXML($entryXml), "{$entry} must stay well-formed");
        }
        $text = $this->plainText($this->docxXml($path));
        $this->assertStringContainsString('Suitmedia R&D', $text);
        $this->assertStringContainsString('proyek <Website> & Aplikasi', $text);
        $this->assertStringContainsString('proses bisnis & nilai > 3', $text);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * @return array{0: SuratIzinPenelitianApplication, 1: User}
     */
    private function phaseApplication(array $kadepAttributes = []): array
    {
        Storage::fake('local');
        Storage::fake('public');

        Storage::disk('public')->put('profiles/signatures/sip-kadep.png', $this->pngBytes());
        $this->tempParafPath = tempnam(sys_get_temp_dir(), 'sip_paraf_') . '.png';
        file_put_contents($this->tempParafPath, $this->pngBytes());
        config(['surat.global_paraf_path' => $this->tempParafPath]);

        $department = $this->department(['name' => 'Departemen Teknik Elektro dan Informatika']);
        $department->faculty()->update(['name' => 'Sekolah Vokasi UGM']);
        $program = $this->studyProgram($department, [
            'name' => 'Teknologi Rekayasa Perangkat Lunak',
            'code' => 'TRPL',
        ]);
        [$student] = $this->completeMahasiswa(['name' => 'Assifa Khairu Nisa'], [
            'nim' => '23/513234/SV/22202',
            'nama_lengkap' => 'Assifa Khairu Nisa',
        ], $program);

        $this->akademik('kaprodi', ['study_program_id' => $program->id]);
        $kadep = $this->akademik('kadep', array_merge([
            'department_id' => $department->id,
            'name' => 'Kadep Penelitian',
            'nip' => '196501011990031001',
            'signature_path' => 'profiles/signatures/sip-kadep.png',
        ], $kadepAttributes));

        $application = SuratIzinPenelitianApplication::create([
            'user_id' => $student->id,
            'mahasiswa_profile_id' => $student->mahasiswaProfile?->id,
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
            'data_dibutuhkan' => 'stakeholder requirements, business process',
            'status' => SuratIzinPenelitianApplication::STATUS_SUBMITTED,
            'submitted_at' => '2026-11-09 09:00:00',
        ]);

        return [$application, $kadep];
    }

    private function service(): SuratIzinPenelitianDocumentGenerationService
    {
        return $this->app->make(SuratIzinPenelitianDocumentGenerationService::class);
    }

    private function pngBytes(): string
    {
        return base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
            true,
        );
    }

    private function docxXml(string $localPath): string
    {
        return implode("\n", TemplatePlaceholderAssertions::wordXmlEntries(Storage::disk('local')->path($localPath)));
    }

    private function plainText(string $xml): string
    {
        $xml = (string) preg_replace('/<w:tab\/>/', "\t", $xml);

        return html_entity_decode((string) preg_replace('/<[^>]+>/', '', $xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
