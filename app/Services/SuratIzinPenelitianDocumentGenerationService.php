<?php

namespace App\Services;

use App\Models\LetterDocumentArtifact;
use App\Models\SuratIzinPenelitianApplication;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use App\Support\FloatingImageTemplateProcessor;
use App\Support\PenelitianGroupTableBuilder;
use PhpOffice\PhpWord\TemplateProcessor;
use RuntimeException;
use ZipArchive;

/**
 * Phase-aware Surat Izin Penelitian DOCX generator. Writes only a private
 * source DOCX and never mutates workflow state or public/generated paths.
 * Maps every placeholder of the Surat Izin Penelitian template; the letter
 * number, paraf and Kadep TTD are phase-gated.
 */
class SuratIzinPenelitianDocumentGenerationService
{
    private const KADEP_TTD_PLACEHOLDERS = [
        'ttd_kadep_penelitian' => 'include_kadep_ttd_penelitian',
    ];

    private const KADEP_TTD_IMAGE_DIMENSIONS = [
        'width' => 200,
        'height' => 105,
        'ratio' => true,
    ];

    /**
     * Group letters are set more compactly (11pt body, smaller TTD) so a
     * small group fits on one A4 page. When changing this, also change
     * LetterDocumentSourceHashService::SURAT_IZIN_PENELITIAN_KELOMPOK_LAYOUT.
     */
    private const KELOMPOK_KADEP_TTD_IMAGE_DIMENSIONS = [
        'width' => 200,
        'height' => 80,
        'ratio' => true,
    ];

    private const TEMPLATE_FONT_SIZE = 24; // half-points

    private const KELOMPOK_FONT_SIZE = 22; // half-points

    private const PARAF_PLACEHOLDERS = [
        'paraf_penelitian',
    ];

    private const PARAF_IMAGE_DIMENSIONS = [
        'width' => 80,
        'height' => 24,
        'ratio' => true,
    ];

    public function __construct(
        private SuratIzinPenelitianPhaseResolver $phaseResolver,
        private AcademicSignatoryService $signatoryService,
        private LetterDocumentSourceHashService $sourceHashService,
    ) {
    }

    /**
     * @param array<string, mixed> $overrides Pending render values such as
     *     nomor_surat, tanggal_surat, or official_kadep.
     */
    public function generateDocumentForPhase(
        SuratIzinPenelitianApplication $application,
        string $phase,
        array $overrides = [],
    ): string {
        $this->assertValidPhase($phase);

        $tempTemplatePath = null;
        $tempOutputPath = null;
        $localPath = null;

        try {
            $templateContent = $this->loadTemplateContent($application->isKelompok());
            $tempDirectory = storage_path('app/temp/surat-izin-penelitian');
            if (!is_dir($tempDirectory) && !mkdir($tempDirectory, 0775, true) && !is_dir($tempDirectory)) {
                throw new RuntimeException('Unable to create temporary Surat Izin Penelitian document directory.');
            }

            $tempTemplatePath = $tempDirectory . DIRECTORY_SEPARATOR . 'template_' . $application->getKey() . '_' . uniqid('', true) . '.docx';
            if (file_put_contents($tempTemplatePath, $templateContent) === false) {
                throw new RuntimeException('Unable to write temporary Surat Izin Penelitian template.');
            }

            $renderApplication = $this->applicationSnapshot($application, $overrides);
            $renderApplication->loadMissing([
                'user.studyProgram.department.faculty',
                'user.department.faculty',
                'mahasiswaProfile',
            ]);

            $phaseFlags = $this->phaseResolver->phaseFlagsFor($renderApplication, $phase);
            $payload = $this->sourceHashService->canonicalSuratIzinPenelitianPayload(
                $renderApplication,
                $phase,
                $phaseFlags,
                $overrides,
            );
            $this->assertRequiredTextValues($payload, $phaseFlags);

            $templateProcessor = new FloatingImageTemplateProcessor($tempTemplatePath);
            if ($renderApplication->isKelompok()) {
                $this->mapGroupPlaceholders($templateProcessor, $payload);
            }
            $this->mapTextPlaceholders($templateProcessor, $payload, $phaseFlags);
            if ($renderApplication->isKelompok()) {
                $templateProcessor->compactBody(self::TEMPLATE_FONT_SIZE, self::KELOMPOK_FONT_SIZE);
            }
            $this->mapImagePlaceholders($templateProcessor, $renderApplication, $phaseFlags, $overrides);

            $directory = 'letter-document-artifacts/'
                . SuratIzinPenelitianApplication::LETTER_TYPE
                . '/'
                . $application->getKey()
                . '/'
                . $phase;
            if (!Storage::disk('local')->exists($directory)) {
                Storage::disk('local')->makeDirectory($directory);
            }

            $filename = 'source_' . time() . '_' . str_replace('.', '', uniqid('', true)) . '.docx';
            $localPath = $directory . '/' . $filename;
            $savePath = Storage::disk('local')->path($localPath);
            $saveDirectory = dirname($savePath);
            if (!is_dir($saveDirectory) && !mkdir($saveDirectory, 0775, true) && !is_dir($saveDirectory)) {
                throw new RuntimeException('Unable to create Surat Izin Penelitian document output directory.');
            }

            $tempOutputPath = $tempDirectory . DIRECTORY_SEPARATOR . 'generated_' . $application->getKey() . '_' . uniqid('', true) . '.docx';
            $templateProcessor->saveAs($tempOutputPath);

            if (!is_file($tempOutputPath) || filesize($tempOutputPath) <= 0) {
                throw new RuntimeException('Generated Surat Izin Penelitian phase document is empty or missing.');
            }

            $this->assertNoUnresolvedPlaceholders($tempOutputPath);

            if (!@rename($tempOutputPath, $savePath)) {
                if (!@copy($tempOutputPath, $savePath)) {
                    throw new RuntimeException('Unable to move generated Surat Izin Penelitian phase document into local storage.');
                }
                @unlink($tempOutputPath);
            }

            if (!Storage::disk('local')->exists($localPath)) {
                throw new RuntimeException('Generated Surat Izin Penelitian phase document was not saved.');
            }

            return $localPath;
        } catch (\Throwable $exception) {
            if ($localPath && Storage::disk('local')->exists($localPath)) {
                Storage::disk('local')->delete($localPath);
            }

            throw $exception;
        } finally {
            foreach ([$tempTemplatePath, $tempOutputPath] as $tempPath) {
                if ($tempPath && is_file($tempPath)) {
                    @unlink($tempPath);
                }
            }
        }
    }

    /**
     * Group template: ${tabel_anggota} becomes the member table, and the
     * perihal / opening sentence mention Ethical Clearance when requested.
     *
     * @param array<string, mixed> $payload
     */
    private function mapGroupPlaceholders(FloatingImageTemplateProcessor $templateProcessor, array $payload): void
    {
        $members = $payload['group']['anggota'] ?? [];
        if (!is_array($members) || $members === []) {
            throw new RuntimeException('Dokumen Surat Izin Penelitian tidak dapat dibuat: anggota kelompok belum diisi.');
        }

        $rows = [[
            'nama' => (string) $payload['student']['nama'],
            'nim' => (string) $payload['student']['nim'],
            'judul' => (string) $payload['application']['judul_proyek_akhir'],
        ]];
        foreach ($members as $member) {
            if (!$this->hasRequiredValue($member['judul'] ?? null)) {
                throw new RuntimeException('Dokumen Surat Izin Penelitian tidak dapat dibuat: judul penelitian setiap anggota wajib tersedia.');
            }
            $rows[] = [
                'nama' => (string) $member['nama'],
                'nim' => (string) $member['nim'],
                'judul' => (string) $member['judul'],
            ];
        }

        if (!$templateProcessor->replaceParagraphsBetween('tabel_anggota', 'tabel_anggota', PenelitianGroupTableBuilder::tableXml($rows), 1)) {
            throw new RuntimeException('Dokumen Surat Izin Penelitian tidak dapat dibuat: template Surat Izin Penelitian (Kelompok) tidak memuat ${tabel_anggota} di baris tersendiri.');
        }

        $ethicalClearance = (bool) ($payload['group']['ethical_clearance'] ?? false);
        // The template holds ${nama_instansi} twice: in the "Kepada" block and
        // in "untuk proyek akhir ...". The second one takes the student's own
        // wording, so a connecting word never ends up in the address.
        $templateProcessor->setValue('nama_instansi', (string) $payload['application']['nama_instansi'], 1);
        $templateProcessor->setValue('nama_instansi', (string) $payload['application']['objek_penelitian'], 1);

        // Always two lines, broken here like the reference letter instead of
        // wherever the first line happens to be full.
        $templateProcessor->setValue('perihal', $ethicalClearance
            ? "Permohonan Izin Penelitian, Pengambilan Data\ndan Ethical Clearance Untuk Proyek Akhir"
            : "Permohonan Izin Penelitian dan Pengambilan Data\nUntuk Proyek Akhir");
        $templateProcessor->setValue('jenis_permohonan', $ethicalClearance
            ? 'izin penelitian, pengambilan data dan Ethical Clearance'
            : 'izin penelitian dan pengambilan data');
    }

    private function loadTemplateContent(bool $kelompok = false): string
    {
        $cachePath = config($kelompok
            ? 'surat.template_surat_izin_penelitian_kelompok_cache_path'
            : 'surat.template_surat_izin_penelitian_cache_path');
        $label = $kelompok ? 'Surat Izin Penelitian (Kelompok)' : 'Surat Izin Penelitian';
        if (!is_string($cachePath) || !is_file($cachePath) || !is_readable($cachePath)) {
            throw new RuntimeException('Dokumen Surat Izin Penelitian tidak dapat dibuat: template cache ' . $label . ' tidak tersedia.');
        }

        $content = file_get_contents($cachePath);
        if ($content === false || strlen($content) === 0) {
            throw new RuntimeException('Dokumen Surat Izin Penelitian tidak dapat dibuat: template cache ' . $label . ' kosong.');
        }

        if (!str_starts_with($content, 'PK')) {
            throw new RuntimeException('Dokumen Surat Izin Penelitian tidak dapat dibuat: template cache ' . $label . ' bukan DOCX valid.');
        }

        return $content;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, bool> $phaseFlags
     */
    private function mapTextPlaceholders(TemplateProcessor $templateProcessor, array $payload, array $phaseFlags): void
    {
        $application = $payload['application'];
        $student = $payload['student'];
        $research = $payload['research'];
        $rendered = $payload['rendered'];

        $nomorSurat = $phaseFlags['include_nomor_penelitian']
            ? $application['nomor_surat']
            : '';

        $values = [
            'tanggal_surat' => $rendered['tanggal_surat'],
            'nomor_surat_penelitian' => $nomorSurat,
            // Also fill the generic name: the first uploaded template used
            // ${nomor_surat}; setting an absent placeholder is a no-op.
            'nomor_surat' => $nomorSurat,
            'nama_penerima' => $application['nama_penerima'],
            'jabatan_penerima' => $application['jabatan_penerima'],
            'nama_instansi' => $application['nama_instansi'],
            'alamat_jalan' => $application['alamat_jalan'],
            'alamat_kelurahan' => $application['alamat_kelurahan'],
            'alamat_kecamatan' => $application['alamat_kecamatan'],
            'alamat_kota_kabupaten' => $application['alamat_kota_kabupaten'],
            'alamat_provinsi' => $application['alamat_provinsi'],
            'kode_pos' => $application['kode_pos'],
            'objek_penelitian' => $application['objek_penelitian'],
            'judul_proyek_akhir' => $application['judul_proyek_akhir'],
            'data_dibutuhkan' => $application['data_dibutuhkan'] ?? '',
            'nama' => $student['nama'],
            'nim' => $student['nim'],
            'prodi' => $student['prodi'],
            'departemen' => $student['departemen'],
            'kode_prodi' => $student['kode_prodi'],
            'dosen_pembimbing' => $research['dosen_pembimbing'],
            'tgl_mulai' => $research['tgl_mulai'],
            'tgl_selesai' => $research['tgl_selesai'],
            'jabatan_kadep' => $rendered['jabatan_kadep'],
            'nama_kadep' => $rendered['nama_kadep'],
            'nip_kadep' => $rendered['nip_kadep'],
        ];

        foreach ($values as $placeholder => $value) {
            $templateProcessor->setValue($placeholder, (string) $value);
        }
    }

    /**
     * @param array<string, bool> $phaseFlags
     * @param array<string, mixed> $overrides
     */
    private function mapImagePlaceholders(
        FloatingImageTemplateProcessor $templateProcessor,
        SuratIzinPenelitianApplication $application,
        array $phaseFlags,
        array $overrides,
    ): void {
        $signaturePath = null;
        if ($phaseFlags['include_kadep_ttd_penelitian']) {
            $officialKadep = $this->officialKadepForRender($application, $overrides);
            $signaturePath = $this->signatoryService->kadepSignatureFilePath($officialKadep);
            if (!$signaturePath) {
                throw new RuntimeException('Dokumen Surat Izin Penelitian tidak dapat dibuat: tanda tangan Kadep belum tersedia.');
            }
        }

        foreach (self::KADEP_TTD_PLACEHOLDERS as $placeholder => $flag) {
            if ($phaseFlags[$flag]) {
                $templateProcessor->setSignatureImageValue($placeholder, array_merge([
                    'path' => $signaturePath,
                ], $application->isKelompok()
                    ? self::KELOMPOK_KADEP_TTD_IMAGE_DIMENSIONS
                    : self::KADEP_TTD_IMAGE_DIMENSIONS));
            } else {
                $templateProcessor->setValue($placeholder, '');
            }
        }

        $parafPath = null;
        if ($phaseFlags['include_paraf_penelitian']) {
            $parafPath = $this->signatoryService->prodiParafFilePath($application);
            if (!$parafPath || !is_file($parafPath)) {
                throw new RuntimeException('Dokumen Surat Izin Penelitian tidak dapat dibuat: paraf belum tersedia.');
            }
        }

        foreach (self::PARAF_PLACEHOLDERS as $placeholder) {
            if ($phaseFlags['include_' . $placeholder]) {
                $templateProcessor->setFloatingImageValue($placeholder, array_merge([
                    'path' => $parafPath,
                ], self::PARAF_IMAGE_DIMENSIONS));
            } else {
                $templateProcessor->setValue($placeholder, '');
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, bool> $phaseFlags
     */
    private function assertRequiredTextValues(array $payload, array $phaseFlags): void
    {
        $requirements = [
            'rendered.tanggal_surat' => 'tanggal surat',
            'application.nama_penerima' => 'nama penerima',
            'application.jabatan_penerima' => 'jabatan penerima',
            'application.nama_instansi' => 'nama instansi',
            'application.alamat_jalan' => 'alamat jalan',
            'application.alamat_kelurahan' => 'alamat kelurahan',
            'application.alamat_kecamatan' => 'alamat kecamatan',
            'application.alamat_kota_kabupaten' => 'alamat kota/kabupaten',
            'application.alamat_provinsi' => 'alamat provinsi',
            'application.kode_pos' => 'kode pos',
            'application.objek_penelitian' => 'objek penelitian',
            'application.judul_proyek_akhir' => 'judul proyek akhir',
            'application.data_dibutuhkan' => 'data yang dibutuhkan',
            'student.nama' => 'nama mahasiswa',
            'student.nim' => 'NIM mahasiswa',
            'student.prodi' => 'program studi mahasiswa',
            'student.departemen' => 'departemen mahasiswa',
            'student.kode_prodi' => 'kode program studi',
            'research.dosen_pembimbing' => 'dosen pembimbing',
            'research.tgl_mulai' => 'tanggal mulai',
            'research.tgl_selesai' => 'tanggal selesai',
            'rendered.jabatan_kadep' => 'jabatan Kadep',
            'rendered.nama_kadep' => 'nama Kadep',
            'rendered.nip_kadep' => 'NIP Kadep',
        ];

        if (isset($payload['group'])) {
            foreach (SuratIzinPenelitianApplication::INDIVIDU_ONLY_FIELDS as $field) {
                unset($requirements['application.' . $field]);
            }
        }

        if ($phaseFlags['include_nomor_penelitian']) {
            $requirements['application.nomor_surat'] = 'nomor surat';
        }

        foreach ($requirements as $path => $label) {
            if (!$this->hasRequiredValue($this->valueAtPath($payload, $path))) {
                throw new RuntimeException("Dokumen Surat Izin Penelitian tidak dapat dibuat: {$label} wajib tersedia.");
            }
        }
    }

    private function hasRequiredValue(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        $value = trim((string) $value);

        return $value !== '' && $value !== '-';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function valueAtPath(array $payload, string $path): mixed
    {
        $value = $payload;
        foreach (explode('.', $path) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function applicationSnapshot(
        SuratIzinPenelitianApplication $application,
        array $overrides,
    ): SuratIzinPenelitianApplication {
        $snapshot = $application->newInstance($application->getAttributes(), true);
        $snapshot->setAttribute($application->getKeyName(), $application->getKey());
        $snapshot->exists = $application->exists;
        $snapshot->setRelations($application->getRelations());

        foreach ([
            'status',
            'nomor_surat',
            'nama_penerima',
            'jabatan_penerima',
            'nama_instansi',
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
            'submitted_at',
            'tendik_approved_at',
            'tendik_approved_by',
            'kaprodi_approved_at',
            'kaprodi_approved_by',
            'kadep_approved_at',
            'kadep_approved_by',
        ] as $attribute) {
            if (array_key_exists($attribute, $overrides)) {
                $snapshot->setAttribute($attribute, $overrides[$attribute]);
            }
        }

        return $snapshot;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function officialKadepForRender(SuratIzinPenelitianApplication $application, array $overrides): ?User
    {
        foreach (['official_kadep', 'kadep_user'] as $key) {
            if (($overrides[$key] ?? null) instanceof User) {
                return $overrides[$key];
            }
        }

        return $this->signatoryService->officialKadepForApplication($application);
    }

    private function publicImageAbsolutePath(?string $path): ?string
    {
        $publicPath = $this->normalizePublicStoragePath($path);
        if (!$publicPath || !Storage::disk('public')->exists($publicPath)) {
            return null;
        }

        return app(\App\Support\SignatureImageNormalizer::class)
            ->docxCompatiblePath(Storage::disk('public')->path($publicPath));
    }

    private function normalizePublicStoragePath(?string $path): ?string
    {
        if (!$path) {
            return null;
        }

        $path = parse_url($path, PHP_URL_PATH) ?: $path;
        $path = str_replace('\\', '/', trim($path));
        $path = ltrim($path, '/');

        if (str_starts_with($path, 'storage/')) {
            $path = substr($path, strlen('storage/'));
        }

        if (str_starts_with($path, 'api/storage/')) {
            $path = substr($path, strlen('api/storage/'));
        }

        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        return $path;
    }

    private function assertNoUnresolvedPlaceholders(string $absoluteDocxPath): void
    {
        $unresolved = [];
        foreach ($this->wordXmlEntries($absoluteDocxPath) as $xml) {
            preg_match_all('/\$\{[^}]+\}/', $xml, $matches);
            $unresolved = array_merge($unresolved, $matches[0] ?? []);
        }

        $unresolved = array_values(array_unique($unresolved));
        sort($unresolved);

        if ($unresolved !== []) {
            throw new RuntimeException('Generated Surat Izin Penelitian phase document contains unresolved placeholders: ' . implode(', ', $unresolved));
        }
    }

    /**
     * @return array<string, string>
     */
    private function wordXmlEntries(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException("Unable to open generated Surat Izin Penelitian DOCX: {$path}");
        }

        try {
            $entries = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (!is_string($name) || !$this->isTemplateXmlEntry($name)) {
                    continue;
                }

                $contents = $zip->getFromName($name);
                if (is_string($contents)) {
                    $entries[$name] = $contents;
                }
            }

            if ($entries === []) {
                throw new RuntimeException("Generated Surat Izin Penelitian DOCX has no inspectable Word XML entries: {$path}");
            }

            return $entries;
        } finally {
            $zip->close();
        }
    }

    private function isTemplateXmlEntry(string $name): bool
    {
        return $name === 'word/document.xml'
            || preg_match('/^word\/header\d+\.xml$/', $name) === 1
            || preg_match('/^word\/footer\d+\.xml$/', $name) === 1
            || in_array($name, ['word/footnotes.xml', 'word/endnotes.xml'], true);
    }

    private function assertValidPhase(string $phase): void
    {
        if (!in_array($phase, LetterDocumentArtifact::PHASES, true)) {
            throw new InvalidArgumentException("Unsupported Surat Izin Penelitian document phase: {$phase}");
        }
    }
}
