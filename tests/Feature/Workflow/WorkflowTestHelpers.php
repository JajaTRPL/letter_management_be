<?php

namespace Tests\Feature\Workflow;

use App\Enums\UserStatus;
use App\Models\Department;
use App\Models\Faculty;
use App\Models\LetterApplicationAttachment;
use App\Models\MahasiswaProfile;
use App\Models\ProsesLuarNegeriApplication;
use App\Models\ScholarshipApplication;
use App\Models\StudyProgram;
use App\Models\SuratKeteranganAktifApplication;
use App\Models\SuratPengantarMagangApplication;
use App\Models\SuratPengantarPraktikIndustriApplication;
use App\Models\SuratTugasApplication;
use App\Models\User;
use App\Support\LetterAttachmentDefinitionRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

trait WorkflowTestHelpers
{
    private ?StudyProgram $workflowDefaultStudyProgram = null;

    private function activeUser(array $attributes = []): User
    {
        if (
            in_array($attributes['role'] ?? 'mahasiswa', ['tendik', 'akademik'], true)
            && !array_key_exists('nip', $attributes)
        ) {
            $attributes['nip'] = 'TEST-' . Str::uuid();
        }

        return User::create(array_merge([
            'name' => 'Test User ' . Str::uuid(),
            'email' => Str::uuid() . '@example.test',
            'password' => 'password',
            'role' => 'mahasiswa',
            'status' => UserStatus::Active,
        ], $attributes));
    }

    private function completeMahasiswa(array $userAttributes = [], array $profileAttributes = [], ?StudyProgram $studyProgram = null): array
    {
        $studyProgram ??= $this->defaultStudyProgram();
        $studyProgram->loadMissing('department.faculty');

        $user = $this->activeUser(array_merge([
            'role' => 'mahasiswa',
            'study_program_id' => $studyProgram->id,
        ], $userAttributes));

        $profile = MahasiswaProfile::create(array_merge([
            'user_id' => $user->id,
            'nim' => '24' . random_int(100000, 999999),
            'fakultas' => 'Sekolah Vokasi',
            'program_studi' => $studyProgram->name,
            'data_source' => 'test',
        ], $profileAttributes));

        return [$user, $profile];
    }

    private function tendikPersuratan(array $assignedTasks = [], array $attributes = []): User
    {
        return $this->activeUser(array_merge([
            'role' => 'tendik',
            'tendik_role' => 'persuratan',
            'assigned_tasks' => $assignedTasks,
        ], $attributes));
    }

    private function tendikSarpras(array $attributes = []): User
    {
        return $this->activeUser(array_merge([
            'role' => 'tendik',
            'tendik_role' => 'sarpras',
            'assigned_tasks' => [
                ProsesLuarNegeriApplication::LETTER_TYPE,
                SuratKeteranganAktifApplication::LETTER_TYPE,
                SuratPengantarMagangApplication::LETTER_TYPE,
                ScholarshipApplication::LETTER_TYPE,
            ],
        ], $attributes));
    }

    private function akademik(string $subRole, array $attributes = []): User
    {
        $defaults = [
            'role' => 'akademik',
            'sub_role' => $subRole,
        ];

        if (in_array($subRole, ['kaprodi', 'sekprodi'], true)) {
            $programId = $attributes['study_program_id'] ?? $this->defaultStudyProgram()->id;
            $program = StudyProgram::find($programId);
            $defaults['study_program_id'] = $programId;
            $defaults['department_id'] = $attributes['department_id'] ?? $program?->department_id;
        }

        if (in_array($subRole, ['kadep', 'sekdep'], true)) {
            $defaults['department_id'] = $attributes['department_id'] ?? $this->defaultStudyProgram()->department_id;
            $defaults['study_program_id'] = null;
        }

        // Approvals require the Kaprodi's uploaded paraf (no fallback image), so a
        // test Kaprodi has one unless the test sets `signature_path` itself.
        if ($subRole === 'kaprodi' && !array_key_exists('signature_path', $attributes)) {
            $defaults['signature_path'] = $this->defaultKaprodiParafPath();
        }

        return $this->activeUser(array_merge($defaults, $attributes));
    }

    private function primarySuperAdmin(array $attributes = []): User
    {
        return $this->activeUser(array_merge([
            'role' => 'super_admin',
            'role_level' => 'primary',
        ], $attributes));
    }

    private function scholarshipApplication(?User $student = null, array $attributes = []): ScholarshipApplication
    {
        [$student, $profile] = $student
            ? [$student, $student->mahasiswaProfile]
            : $this->completeMahasiswa();

        return $this->createApplicationPreservingHistoricalAttachments(ScholarshipApplication::class, array_merge([
            'user_id' => $student->id,
            'mahasiswa_profile_id' => $profile?->id,
            'scholarship_name' => 'Beasiswa Test',
            'status' => ScholarshipApplication::STATUS_SUBMITTED,
            'submitted_at' => now(),
        ], $attributes), [
            'ktm_path',
            'transkrip_nilai_path',
            'slip_gaji_ayah_path',
            'slip_gaji_ibu_path',
        ]);
    }

    private function magangApplication(?User $student = null, array $attributes = []): SuratPengantarMagangApplication
    {
        [$student, $profile] = $student
            ? [$student, $student->mahasiswaProfile]
            : $this->completeMahasiswa();

        return $this->createApplicationPreservingHistoricalAttachments(SuratPengantarMagangApplication::class, array_merge([
            'user_id' => $student->id,
            'mahasiswa_profile_id' => $profile?->id,
            'nama_penerima' => 'HR Department',
            'jabatan_penerima' => 'Kepala Divisi Teknologi',
            'nama_perusahaan' => 'PT Test',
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
            'proposal_kegiatan_magang_path' => '/storage/surat-pengantar-magang/proposals/test.pdf',
            'nomor_surat_pengantar' => null,
            'nomor_surat_tugas' => null,
            'status' => SuratPengantarMagangApplication::STATUS_SUBMITTED,
            'submitted_at' => now(),
        ], $attributes), ['proposal_kegiatan_magang_path']);
    }

    private function praktikIndustriApplication(?User $student = null, array $attributes = []): SuratPengantarPraktikIndustriApplication
    {
        [$student, $profile] = $student
            ? [$student, $student->mahasiswaProfile]
            : $this->completeMahasiswa();

        return SuratPengantarPraktikIndustriApplication::create(array_merge([
            'user_id' => $student->id,
            'mahasiswa_profile_id' => $profile?->id,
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
            'nomor_surat_pengantar' => null,
            'status' => SuratPengantarPraktikIndustriApplication::STATUS_SUBMITTED,
            'submitted_at' => now(),
        ], $attributes));
    }

    private function suratTugasApplication(?User $student = null, array $attributes = []): SuratTugasApplication
    {
        [$student, $profile] = $student
            ? [$student, $student->mahasiswaProfile]
            : $this->completeMahasiswa();

        return $this->createApplicationPreservingHistoricalAttachments(SuratTugasApplication::class, array_merge([
            'user_id' => $student->id,
            'mahasiswa_profile_id' => $profile?->id,
            'nama_perusahaan' => 'PT Test',
            'kegiatan' => 'Magang Kerja Praktik',
            'posisi' => 'Software Engineer Intern',
            'dosen_pembimbing_dpa' => 'Dr. Test',
            'tgl_mulai' => '2026-06-01',
            'tgl_selesai' => '2026-08-31',
            'proposal_kegiatan_magang_path' => 'surat-tugas/supporting/proposals/test.pdf',
            'surat_pengantar_magang_path' => 'surat-tugas/supporting/pengantar/test.pdf',
            'nomor_surat_tugas' => null,
            'status' => SuratTugasApplication::STATUS_SUBMITTED,
            'submitted_at' => now(),
        ], $attributes), [
            'proposal_kegiatan_magang_path',
            'surat_pengantar_magang_path',
        ]);
    }

    private function createApplicationPreservingHistoricalAttachments(string $modelClass, array $attributes, array $legacyAttachmentFields): Model
    {
        /** @var Model $model */
        $model = new $modelClass();
        $table = $model->getTable();
        $legacyAttachmentData = array_filter(
            array_intersect_key($attributes, array_flip($legacyAttachmentFields)),
            fn (mixed $value, string $field): bool => Schema::hasColumn($table, $field),
            ARRAY_FILTER_USE_BOTH,
        );
        $fillableData = array_diff_key($attributes, $legacyAttachmentData);

        /** @var Model $application */
        $application = $modelClass::create($fillableData);

        if ($legacyAttachmentData !== []) {
            $application->forceFill($legacyAttachmentData)->save();
        }

        return $application;
    }

    private function restoreRetiredAttachmentColumnsForLegacyFixtureTests(): void
    {
        foreach ($this->retiredAttachmentColumnTargetsForTests() as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $missing = array_values(array_filter(
                $columns,
                fn (string $column): bool => ! Schema::hasColumn($table, $column),
            ));

            if ($missing === []) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($missing): void {
                foreach ($missing as $column) {
                    $blueprint->string($column)->nullable();
                }
            });
        }
    }

    private function dropRetiredAttachmentColumnsForLegacyFixtureTests(): void
    {
        foreach ($this->retiredAttachmentColumnTargetsForTests() as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $present = array_values(array_filter(
                $columns,
                fn (string $column): bool => Schema::hasColumn($table, $column),
            ));

            if ($present === []) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($present): void {
                $blueprint->dropColumn($present);
            });
        }
    }

    /**
     * @return array<string, list<string>>
     */
    private function retiredAttachmentColumnTargetsForTests(): array
    {
        return [
            'scholarship_applications' => [
                'transkrip_nilai_path',
                'slip_gaji_ayah_path',
                'slip_gaji_ibu_path',
                'ktm_path',
            ],
            'surat_pengantar_magang_applications' => [
                'proposal_kegiatan_magang_path',
            ],
            'surat_tugas_applications' => [
                'proposal_kegiatan_magang_path',
                'surat_pengantar_magang_path',
            ],
        ];
    }

    private function aktifApplication(?User $student = null, array $attributes = []): SuratKeteranganAktifApplication
    {
        [$student, $profile] = $student
            ? [$student, $student->mahasiswaProfile]
            : $this->completeMahasiswa();

        return SuratKeteranganAktifApplication::create(array_merge([
            'user_id' => $student->id,
            'mahasiswa_profile_id' => $profile?->id,
            'tempat_lahir' => 'Sleman',
            'tanggal_lahir' => '2004-05-04',
            'jenis_kelamin' => 'Laki-laki',
            'keperluan' => 'Keperluan administrasi',
            'nama_orang_tua_wali' => 'Orang Tua Test',
            'pekerjaan_orang_tua_wali' => 'Pegawai',
            'nip_orang_tua_wali' => null,
            'pangkat_gol_orang_tua_wali' => null,
            'instansi_orang_tua_wali' => null,
            'status' => SuratKeteranganAktifApplication::STATUS_SUBMITTED,
            'submitted_at' => now(),
        ], $attributes));
    }

    private function prosesLuarNegeriApplication(?User $student = null, array $attributes = []): ProsesLuarNegeriApplication
    {
        [$student, $profile] = $student
            ? [$student, $student->mahasiswaProfile]
            : $this->completeMahasiswa();

        return ProsesLuarNegeriApplication::create(array_merge([
            'user_id' => $student->id,
            'mahasiswa_profile_id' => $profile?->id,
            'tempat_lahir' => 'Sleman',
            'tanggal_lahir' => '2004-05-04',
            'jenis_kelamin' => 'Laki-laki',
            'semester' => 4,
            'nomor_paspor' => 'A1234567',
            'keperluan' => 'Surat rekomendasi pendaftaran student exchange',
            'status' => ProsesLuarNegeriApplication::STATUS_SUBMITTED,
            'submitted_at' => now(),
        ], $attributes));
    }

    private function attachRegistryDocument(
        Model $application,
        string $letterType,
        string $documentKey,
        string $filename = 'Document.pdf',
        string $body = "%PDF test\n",
    ): LetterApplicationAttachment {
        $definition = LetterAttachmentDefinitionRegistry::document($letterType, $documentKey);
        $this->assertIsArray($definition);

        $disk = $definition['storage_disk'];
        $storagePath = $definition['storage_prefix'] . $application->getKey() . '/' . Str::uuid() . '.pdf';
        Storage::disk($disk)->put($storagePath, $body);

        return LetterApplicationAttachment::create([
            'letter_type' => $letterType,
            'application_id' => $application->getKey(),
            'document_key' => $documentKey,
            'original_filename' => $filename,
            'mime_type' => 'application/pdf',
            'size_bytes' => strlen($body),
            'storage_disk' => $disk,
            'storage_path' => $storagePath,
            'checksum_sha256' => hash('sha256', $body),
            'uploaded_by' => $application->getAttribute('user_id'),
        ]);
    }

    private function attachBeasiswaRequiredDocuments(ScholarshipApplication $application): void
    {
        $this->attachRegistryDocument($application, ScholarshipApplication::LETTER_TYPE, 'transkrip_nilai', 'Transkrip Nilai.pdf');
        $this->attachRegistryDocument($application, ScholarshipApplication::LETTER_TYPE, 'slip_gaji_ayah', 'Slip Gaji Ayah.pdf');
        $this->attachRegistryDocument($application, ScholarshipApplication::LETTER_TYPE, 'slip_gaji_ibu', 'Slip Gaji Ibu.pdf');
    }

    private function mockBeasiswaPreviewGenerationForApprove(): \Mockery\MockInterface
    {
        $mock = \Mockery::mock(\App\Services\BeasiswaPreviewGenerationService::class);
        $mock->shouldReceive('generateForPhase')
            ->once()
            ->andReturn(\App\Models\LetterDocumentArtifact::make([
                'phase' => \App\Models\LetterDocumentArtifact::PHASE_PRODI_REVIEW,
                'status' => \App\Models\LetterDocumentArtifact::STATUS_READY,
            ]));

        $this->app->instance(\App\Services\BeasiswaPreviewGenerationService::class, $mock);

        return $mock;
    }

    private function mockBeasiswaPreviewGenerationForProdiApprove(): \Mockery\MockInterface
    {
        $mock = \Mockery::mock(\App\Services\BeasiswaPreviewGenerationService::class);
        $mock->shouldReceive('generateForPhase')
            ->once()
            ->andReturn(\App\Models\LetterDocumentArtifact::make([
                'phase' => \App\Models\LetterDocumentArtifact::PHASE_DEPARTEMEN_REVIEW,
                'status' => \App\Models\LetterDocumentArtifact::STATUS_READY,
            ]));

        $this->app->instance(\App\Services\BeasiswaPreviewGenerationService::class, $mock);

        return $mock;
    }

    private function mockBeasiswaPreviewGenerationForDepartmentApprove(): \Mockery\MockInterface
    {
        $mock = \Mockery::mock(\App\Services\BeasiswaPreviewGenerationService::class);
        $mock->shouldReceive('generateForPhase')
            ->once()
            ->andReturn(\App\Models\LetterDocumentArtifact::make([
                'phase' => \App\Models\LetterDocumentArtifact::PHASE_MAHASISWA_REVIEW,
                'status' => \App\Models\LetterDocumentArtifact::STATUS_READY,
            ]));

        $this->app->instance(\App\Services\BeasiswaPreviewGenerationService::class, $mock);

        return $mock;
    }

    /**
     * Permissive mock for the SKA preview generation pipeline. Returns a fresh
     * READY artifact for any (application, phase) pair. Use in tests that
     * exercise the wired SKA workflow transitions but do not specifically
     * assert artifact-pipeline behavior.
     */
    private function mockSkaPreviewGenerationAlwaysReady(): \Mockery\MockInterface
    {
        $mock = \Mockery::mock(\App\Services\SuratKeteranganAktifPreviewGenerationService::class);
        $mock->shouldReceive('generateForPhase')
            ->zeroOrMoreTimes()
            ->andReturnUsing(function ($application, string $phase) {
                return \App\Models\LetterDocumentArtifact::make([
                    'letter_type' => \App\Models\SuratKeteranganAktifApplication::LETTER_TYPE,
                    'application_id' => $application->getKey(),
                    'phase' => $phase,
                    'status' => \App\Models\LetterDocumentArtifact::STATUS_READY,
                ]);
            });

        $this->app->instance(\App\Services\SuratKeteranganAktifPreviewGenerationService::class, $mock);

        return $mock;
    }

    /**
     * Permissive mock for the PLN preview generation pipeline. Use in tests
     * that exercise PLN workflow transitions but do not assert artifact
     * generation behavior directly.
     */
    private function mockPlnPreviewGenerationAlwaysReady(): \Mockery\MockInterface
    {
        $mock = \Mockery::mock(\App\Services\ProsesLuarNegeriPreviewGenerationService::class);
        $mock->shouldReceive('generateForPhase')
            ->zeroOrMoreTimes()
            ->andReturnUsing(function ($application, string $phase) {
                return \App\Models\LetterDocumentArtifact::make([
                    'letter_type' => \App\Models\ProsesLuarNegeriApplication::LETTER_TYPE,
                    'application_id' => $application->getKey(),
                    'phase' => $phase,
                    'status' => \App\Models\LetterDocumentArtifact::STATUS_READY,
                ]);
            });

        $this->app->instance(\App\Services\ProsesLuarNegeriPreviewGenerationService::class, $mock);

        return $mock;
    }

    /**
     * Permissive mock for the Magang preview generation pipeline. Use in tests
     * that exercise wired Magang workflow transitions without testing artifact
     * orchestration behavior directly.
     */
    private function mockMagangPreviewGenerationAlwaysReady(): \Mockery\MockInterface
    {
        $mock = \Mockery::mock(\App\Services\SuratPengantarMagangPreviewGenerationService::class);
        $mock->shouldReceive('generateForPhase')
            ->zeroOrMoreTimes()
            ->andReturnUsing(function ($application, string $phase) {
                return \App\Models\LetterDocumentArtifact::make([
                    'letter_type' => \App\Models\SuratPengantarMagangApplication::LETTER_TYPE,
                    'application_id' => $application->getKey(),
                    'phase' => $phase,
                    'status' => \App\Models\LetterDocumentArtifact::STATUS_READY,
                ]);
            });

        $this->app->instance(\App\Services\SuratPengantarMagangPreviewGenerationService::class, $mock);

        return $mock;
    }

    private function mockPraktikIndustriPreviewGenerationAlwaysReady(): \Mockery\MockInterface
    {
        $mock = \Mockery::mock(\App\Services\SuratPengantarPraktikIndustriPreviewGenerationService::class);
        $mock->shouldReceive('generateForPhase')
            ->zeroOrMoreTimes()
            ->andReturnUsing(function ($application, string $phase) {
                return \App\Models\LetterDocumentArtifact::make([
                    'letter_type' => \App\Models\SuratPengantarPraktikIndustriApplication::LETTER_TYPE,
                    'application_id' => $application->getKey(),
                    'phase' => $phase,
                    'status' => \App\Models\LetterDocumentArtifact::STATUS_READY,
                ]);
            });

        $this->app->instance(\App\Services\SuratPengantarPraktikIndustriPreviewGenerationService::class, $mock);

        return $mock;
    }

    /**
     * Public path of a small paraf PNG for test Kaprodis. The file is written
     * only to a faked public disk (faked here when the test has not done so)
     * so tests never touch real storage.
     */
    private function defaultKaprodiParafPath(): string
    {
        $relativePath = 'profiles/signatures/test-kaprodi-paraf.png';
        if (!str_contains(str_replace('\\', '/', Storage::disk('public')->path('')), 'framework/testing/disks')) {
            Storage::fake('public');
        }
        $disk = Storage::disk('public');

        if (!$disk->exists($relativePath)) {
            $image = imagecreatetruecolor(60, 30);
            imagefill($image, 0, 0, imagecolorallocate($image, 20, 30, 120));
            ob_start();
            imagepng($image);
            $disk->put($relativePath, (string) ob_get_clean());
        }

        return '/storage/' . $relativePath;
    }

    /**
     * Public-disk files other than profile assets (the Kaprodi's uploaded
     * paraf lives there): letter artifacts must never be public.
     *
     * @return list<string>
     */
    private function publicLetterFiles(): array
    {
        return array_values(array_filter(
            Storage::disk('public')->allFiles(),
            fn (string $path) => !str_starts_with($path, 'profiles/signatures/'),
        ));
    }

    private function defaultStudyProgram(): StudyProgram
    {
        if ($this->workflowDefaultStudyProgram
            && StudyProgram::whereKey($this->workflowDefaultStudyProgram->id)->exists()
        ) {
            return $this->workflowDefaultStudyProgram;
        }

        return $this->workflowDefaultStudyProgram = $this->studyProgram();
    }

    private function department(array $attributes = []): Department
    {
        $suffix = Str::upper(Str::random(8));
        $faculty = Faculty::create([
            'code' => 'F' . $suffix,
            'name' => 'Faculty ' . $suffix,
        ]);

        return Department::create(array_merge([
            'code' => 'D' . $suffix,
            'name' => 'Department ' . $suffix,
            'faculty_id' => $faculty->id,
        ], $attributes));
    }

    private function studyProgram(?Department $department = null, array $attributes = []): StudyProgram
    {
        $suffix = Str::upper(Str::random(8));
        $department ??= $this->department();

        return StudyProgram::create(array_merge([
            'code' => 'SP' . $suffix,
            'name' => 'Study Program ' . $suffix,
            'department_id' => $department->id,
        ], $attributes));
    }
}
