<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use App\Models\MahasiswaProfile;
use App\Models\KeluargaMahasiswa;
use App\Models\User;
use App\Enums\PasswordSetMethod;
use App\Services\AcademicSignatoryService;
use App\Services\MahasiswaProfileDataService;
use App\Services\PasswordCredentialService;
use App\Services\PasFotoNormalizer;
use App\Support\SignatureImageNormalizer;

class ProfileController extends Controller
{
    private const PROFILE_ASSET_PREFIXES = [
        'profiles/fotos/',
        'profiles/signatures/',
        'signatures/',
    ];

    public function __construct(
        private MahasiswaProfileDataService $profileDataService,
        private PasFotoNormalizer $pasFotoNormalizer,
        private PasswordCredentialService $passwordCredentials,
    ) {
    }

    /**
     * Get the authenticated user's profile
     */
    public function getProfile()
    {
        $user = Auth::user();

        if ($user->role === 'mahasiswa') {
            $user->load('studyProgram.department.faculty');

            $profile = $user->mahasiswaProfile;
            if (!$profile) {
                $profile = $user->mahasiswaProfile()->create([]);
            }
            $profile->load('keluarga', 'scholarshipHistories');
            $normalized = $this->profileDataService->forUser($user);
            $student = $this->profileDataService->studentForUser($user);
            $readiness = $this->profileDataService->readinessForUser($user);
            $completeness = $this->profileDataService->completionForUser($user, $readiness);

            return response()->json([
                'user' => array_merge(
                    $user->only(['name', 'email', 'role', 'sub_role']),
                    ['study_program' => $this->studyProgramResponse($normalized)]
                ),
                'normalized' => $normalized,
                'student' => $student,
                'profile' => $profile,
                'completeness' => $completeness,
                'readiness' => $readiness,
            ]);
        }

        // For non-mahasiswa (staff, akademik, super_admin) — Bundle 6 baseline shape preserved.
        // Additive fields (id, tendik_role, nip, assigned_tasks, created_at) let the Tendik
        // profile bind to real data without breaking the existing key set consumers rely on.
        $user->loadMissing([
            'studyProgram:id,code,name,department_id',
            'studyProgram.department:id,code,name,faculty_id',
            'studyProgram.department.faculty:id,code,name',
            'department:id,code,name,faculty_id',
            'department.faculty:id,code,name',
        ]);

        return response()->json([
            'user' => array_merge(
                $user->only(['name', 'email', 'role', 'sub_role', 'status']),
                [
                    'id' => $user->id,
                    'tendik_role' => $user->tendik_role,
                    'nip' => $user->nip,
                    'assigned_tasks' => $user->assigned_tasks ?? [],
                    'created_at' => optional($user->created_at)->toIso8601String(),
                ],
                $this->nonMahasiswaScopeResponse($user)
            ),
            'profile' => [
                'pas_foto_path' => $user->photo_path,
                'tanda_tangan_path' => $user->signature_path,
                'tanda_tangan_cap_path' => $this->stampedSignaturePathFor($user),
                'can_upload_tanda_tangan_cap' => $this->canUploadStampedSignature($user),
            ]
        ]);
    }

    /**
     * Only the Ketua Departemen signs final documents, so only that account
     * keeps a stamped signature (TTD + cap departemen).
     */
    private function canUploadStampedSignature(User $user): bool
    {
        return $user->role === 'akademik' && $user->sub_role === 'kadep';
    }

    private function stampedSignaturePathFor(User $user): ?string
    {
        if (!$this->canUploadStampedSignature($user)) {
            return null;
        }

        return app(AcademicSignatoryService::class)->stampedSignaturePath($user);
    }

    private function studyProgramResponse(array $normalized): ?array
    {
        if (
            $normalized['study_program_id'] === null
            && $normalized['program_studi_display'] === '-'
        ) {
            return null;
        }

        return [
            'id' => $normalized['study_program_id'],
            'code' => $normalized['study_program_code'],
            'name' => $normalized['program_studi_display'],
            'department' => $normalized['department_id'] || $normalized['department_display'] !== '-' ? [
                'id' => $normalized['department_id'],
                'code' => $normalized['department_code'],
                'name' => $normalized['department_display'],
                'faculty' => $normalized['faculty_id'] || $normalized['fakultas_display'] !== '-' ? [
                    'id' => $normalized['faculty_id'],
                    'name' => $normalized['fakultas_display'],
                ] : null,
            ] : null,
        ];
    }

    private function nonMahasiswaScopeResponse(User $user): array
    {
        $studyProgram = $user->studyProgram;
        $department = $user->department;
        $faculty = $department?->faculty ?? $studyProgram?->department?->faculty;

        return [
            'study_program_id' => $user->study_program_id,
            'study_program_code' => $studyProgram?->code,
            'study_program_name' => $studyProgram?->name,
            'study_program' => $studyProgram ? [
                'id' => $studyProgram->id,
                'code' => $studyProgram->code,
                'name' => $studyProgram->name,
                'department' => $studyProgram->department ? [
                    'id' => $studyProgram->department->id,
                    'code' => $studyProgram->department->code,
                    'name' => $studyProgram->department->name,
                    'faculty' => $studyProgram->department->faculty ? [
                        'id' => $studyProgram->department->faculty->id,
                        'code' => $studyProgram->department->faculty->code,
                        'name' => $studyProgram->department->faculty->name,
                    ] : null,
                ] : null,
            ] : null,
            'department_id' => $user->department_id,
            'department_code' => $department?->code,
            'department_name' => $department?->name,
            'department' => $department ? [
                'id' => $department->id,
                'code' => $department->code,
                'name' => $department->name,
                'faculty' => $department->faculty ? [
                    'id' => $department->faculty->id,
                    'code' => $department->faculty->code,
                    'name' => $department->faculty->name,
                ] : null,
            ] : null,
            'faculty_id' => $faculty?->id,
            'faculty_code' => $faculty?->code,
            'faculty_name' => $faculty?->name,
            'faculty' => $faculty ? [
                'id' => $faculty->id,
                'code' => $faculty->code,
                'name' => $faculty->name,
            ] : null,
        ];
    }

    private function publicDiskPath(?string $filePath): ?string
    {
        $filePath = trim((string) $filePath);
        if ($filePath === '') {
            return null;
        }

        $filePath = str_replace('\\', '/', $filePath);
        $parts = parse_url($filePath);
        if ($parts === false) {
            return null;
        }

        if (isset($parts['scheme']) || isset($parts['host'])) {
            if (!$this->isLocalAppUrl($parts)) {
                return null;
            }

            $path = $parts['path'] ?? '';
        } else {
            $path = $filePath;
        }

        $path = str_replace('\\', '/', $path);
        for ($i = 0; $i < 3; $i++) {
            $decoded = rawurldecode($path);
            if ($decoded === $path) {
                break;
            }
            $path = $decoded;
        }

        $path = ltrim($path, '/');

        if (str_starts_with($path, 'storage/')) {
            $path = substr($path, strlen('storage/'));
        }

        if (str_starts_with($path, 'api/storage/')) {
            $path = substr($path, strlen('api/storage/'));
        }

        $segments = array_values(array_filter(explode('/', $path), 'strlen'));
        if (
            $path === ''
            || str_contains($path, "\0")
            || in_array('.', $segments, true)
            || in_array('..', $segments, true)
            || $this->isConfiguredGlobalParafPath($path)
        ) {
            return null;
        }

        foreach (self::PROFILE_ASSET_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return $path;
            }
        }

        return null;
    }

    private function isLocalAppUrl(array $urlParts): bool
    {
        $host = $urlParts['host'] ?? null;
        if (!$host) {
            return false;
        }

        $scheme = strtolower((string) ($urlParts['scheme'] ?? ''));
        if ($scheme !== '' && !in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        if (!$appHost) {
            return false;
        }

        return strcasecmp($host, $appHost) === 0;
    }

    private function isConfiguredGlobalParafPath(string $diskPath): bool
    {
        $configured = config('surat.global_paraf_path');
        if (!is_string($configured) || trim($configured) === '') {
            return false;
        }

        $configuredPath = str_replace('\\', '/', trim($configured));
        $parts = parse_url($configuredPath);
        if ($parts === false) {
            return false;
        }

        $configuredPath = $parts['path'] ?? $configuredPath;
        $configuredPath = ltrim(str_replace('\\', '/', $configuredPath), '/');

        if (str_starts_with($configuredPath, 'storage/')) {
            $configuredPath = substr($configuredPath, strlen('storage/'));
        }

        if (str_starts_with($configuredPath, 'api/storage/')) {
            $configuredPath = substr($configuredPath, strlen('api/storage/'));
        }

        return $configuredPath !== '' && $configuredPath === $diskPath;
    }

    private function deleteReplacedProfileFile(array $replacement, User $user): void
    {
        $oldPath = $this->publicDiskPath($replacement['old'] ?? null);
        $newPath = $this->publicDiskPath($replacement['new'] ?? null);

        if (!$oldPath || ($newPath && $oldPath === $newPath)) {
            return;
        }

        if ($this->profileAssetPathIsStillReferenced($oldPath, $user)) {
            Log::warning('Skipped deleting profile file still referenced by another profile asset.', [
                'user_id' => $user->id,
                'disk_path' => $oldPath,
                'field' => $replacement['field'] ?? null,
            ]);
            return;
        }

        $this->deletePublicFile($oldPath, $user->id);
    }

    private function profileAssetPathIsStillReferenced(string $diskPath, User $user): bool
    {
        $candidates = $this->storageValueCandidates($diskPath);

        $otherUserReference = User::where('id', '<>', $user->id)
            ->where(function ($query) use ($candidates) {
                $query->whereIn('photo_path', $candidates)
                    ->orWhereIn('signature_path', $candidates);
            })
            ->exists();

        if ($otherUserReference) {
            return true;
        }

        $currentUserOtherFieldReference = User::whereKey($user->id)
            ->where(function ($query) use ($candidates) {
                $query->whereIn('photo_path', $candidates)
                    ->orWhereIn('signature_path', $candidates);
            })
            ->exists();

        if ($currentUserOtherFieldReference) {
            return true;
        }

        return MahasiswaProfile::where('user_id', '<>', $user->id)
            ->where(function ($query) use ($candidates) {
                $query->whereIn('pas_foto_path', $candidates)
                    ->orWhereIn('tanda_tangan_path', $candidates);
            })
            ->exists()
            || MahasiswaProfile::where('user_id', $user->id)
                ->where(function ($query) use ($candidates) {
                    $query->whereIn('pas_foto_path', $candidates)
                        ->orWhereIn('tanda_tangan_path', $candidates);
                })
                ->exists();
    }

    private function storageValueCandidates(string $diskPath): array
    {
        $storageUrl = Storage::url($diskPath);
        $appUrl = rtrim((string) config('app.url'), '/');

        $candidates = [
            $diskPath,
            $storageUrl,
            ltrim($storageUrl, '/'),
            '/api/storage/' . ltrim($diskPath, '/'),
            'api/storage/' . ltrim($diskPath, '/'),
        ];

        if ($appUrl !== '') {
            $candidates[] = $appUrl . $storageUrl;
            $candidates[] = $appUrl . '/api/storage/' . ltrim($diskPath, '/');
        }

        return array_values(array_unique($candidates));
    }

    private function deletePublicFile(?string $filePath, ?int $userId = null): void
    {
        $path = $this->publicDiskPath($filePath);

        if (!$path) {
            if ($filePath) {
                Log::warning('Skipped deleting profile file outside allowed storage paths.', [
                    'user_id' => $userId,
                    'file_path' => $filePath,
                ]);
            }
            return;
        }

        try {
            if (Storage::disk('public')->exists($path) && !Storage::disk('public')->delete($path)) {
                Log::warning('Failed to delete profile file.', [
                    'user_id' => $userId,
                    'file_path' => $filePath,
                    'disk_path' => $path,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Exception while deleting profile file.', [
                'user_id' => $userId,
                'file_path' => $filePath,
                'disk_path' => $path,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Update the authenticated user's profile
     */
    public function updateProfile(Request $request)
    {
        $user = Auth::user();

        if ($user->role === 'mahasiswa') {
            // keluarga / scholarship_histories arrive as JSON strings in multipart
            // requests; decode them up front so their row fields can be length-
            // validated (the columns are VARCHAR(255) — overlong values used to
            // surface as a 500 from the database instead of a 422).
            foreach (['keluarga', 'scholarship_histories'] as $listKey) {
                if (!$request->has($listKey)) {
                    continue;
                }
                $rows = $request->input($listKey);
                if (is_string($rows)) {
                    $rows = json_decode($rows, true);
                }
                $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
                foreach ($rows as $index => $row) {
                    foreach (['penghasilan', 'jumlah', 'periode'] as $scalarKey) {
                        if (isset($row[$scalarKey]) && is_scalar($row[$scalarKey]) && !is_string($row[$scalarKey])) {
                            $rows[$index][$scalarKey] = (string) $row[$scalarKey];
                        }
                    }
                }
                $request->merge([$listKey => $rows]);
            }

            $validatedProfile = $request->validate([
                'tempat_lahir' => 'nullable|string|max:100',
                'tanggal_lahir' => 'nullable|date',
                'jenis_kelamin' => 'nullable|in:L,P',
                'no_hp' => 'nullable|string|max:20',
                'alamat_asal' => 'nullable|string|max:1000',
                'alamat_domisili' => 'nullable|string|max:1000',
                'pas_foto' => 'nullable|image|mimes:jpeg,jpg,png,webp|max:5120',
                'tanda_tangan' => 'nullable|image|mimes:jpeg,jpg,png,webp|max:2048',
                'keluarga' => 'sometimes|array|max:30',
                'keluarga.*.nama_lengkap' => 'nullable|string|max:255',
                'keluarga.*.pekerjaan' => 'nullable|string|max:255',
                'keluarga.*.penghasilan' => 'nullable|string|max:255',
                'keluarga.*.status_kawin' => 'nullable|string|max:255',
                'keluarga.*.keterangan' => 'nullable|string|max:1000',
                'scholarship_histories' => 'sometimes|array',
                'scholarship_histories.*.nama_beasiswa' => 'nullable|string|max:255',
                'scholarship_histories.*.periode' => 'nullable|string|max:255',
                'scholarship_histories.*.jumlah' => 'nullable|string|max:255',
                'scholarship_histories.*.status' => 'nullable|string|max:255',
            ], [
                'max.string' => ':attribute maksimal :max karakter.',
            ], [
                'alamat_asal' => 'Alamat asal',
                'alamat_domisili' => 'Alamat domisili',
                'keluarga.*.nama_lengkap' => 'Nama anggota keluarga',
                'keluarga.*.pekerjaan' => 'Pekerjaan anggota keluarga',
                'keluarga.*.penghasilan' => 'Penghasilan anggota keluarga',
                'scholarship_histories.*.nama_beasiswa' => 'Nama beasiswa',
                'scholarship_histories.*.periode' => 'Periode beasiswa',
                'scholarship_histories.*.jumlah' => 'Jumlah beasiswa',
            ]);
            unset(
                $validatedProfile['pas_foto'],
                $validatedProfile['tanda_tangan'],
                $validatedProfile['keluarga'],
                $validatedProfile['scholarship_histories'],
            );

            $profile = $user->mahasiswaProfile()->firstOrCreate([]);
            $replacedFiles = [];
            $newFiles = [];

            try {
                if ($request->hasFile('pas_foto')) {
                    try {
                        $path = $this->pasFotoNormalizer->normalize($request->file('pas_foto'));
                    } catch (\RuntimeException $e) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'pas_foto' => [$e->getMessage()],
                        ]);
                    }
                    $newFiles[] = $path;
                    $replacedFiles[] = [
                        'old' => $profile->pas_foto_path,
                        'new' => $path,
                        'field' => 'mahasiswa_profiles.pas_foto_path',
                    ];
                    $validatedProfile['pas_foto_path'] = Storage::url($path);
                }

                if ($request->hasFile('tanda_tangan')) {
                    $path = $this->storeSignatureUpload($request->file('tanda_tangan'), 'profiles/signatures', 'tanda_tangan');
                    if (!$path) {
                        throw new \RuntimeException('Failed to store profile signature.');
                    }
                    $newFiles[] = $path;
                    $replacedFiles[] = [
                        'old' => $profile->tanda_tangan_path,
                        'new' => $path,
                        'field' => 'mahasiswa_profiles.tanda_tangan_path',
                    ];
                    $validatedProfile['tanda_tangan_path'] = Storage::url($path);
                }

                if (isset($validatedProfile['tanggal_lahir']) && $validatedProfile['tanggal_lahir'] === '') {
                    $validatedProfile['tanggal_lahir'] = null;
                }

                $profile = DB::transaction(function () use ($profile, $validatedProfile, $request) {
                    $profile->update($validatedProfile);

                    if ($request->has('keluarga')) {
                        $keluargaData = $request->input('keluarga');
                        if (is_string($keluargaData)) {
                            $keluargaData = json_decode($keluargaData, true) ?? [];
                        }
                        $profile->keluarga()->delete();
                        foreach ($keluargaData as $kel) {
                            if (!empty($kel['nama_lengkap']) && !empty($kel['jenis_relasi'])) {
                                $profile->keluarga()->create([
                                    'jenis_relasi' => $kel['jenis_relasi'],
                                    'nama_lengkap' => $kel['nama_lengkap'],
                                    'pekerjaan' => $kel['pekerjaan'] ?? null,
                                    'penghasilan' => $kel['penghasilan'] ?? null,
                                    'status_hidup' => $kel['status_hidup'] ?? 'hidup',
                                    'tanggal_meninggal' => !empty($kel['tanggal_meninggal']) ? $kel['tanggal_meninggal'] : null,
                                    'status_kawin' => $kel['status_kawin'] ?? null,
                                    'keterangan' => $kel['keterangan'] ?? null,
                                ]);
                            }
                        }
                    }

                    if ($request->has('scholarship_histories')) {
                        $profile->scholarshipHistories()->delete();
                        $histories = $request->input('scholarship_histories');
                        if (is_string($histories)) {
                            $histories = json_decode($histories, true) ?? [];
                        }
                        $count = 0;
                        foreach ($histories as $hist) {
                            if (!empty($hist['nama_beasiswa']) && $count < 5) {
                                $profile->scholarshipHistories()->create([
                                    'nama_beasiswa' => $hist['nama_beasiswa'],
                                    'periode' => $hist['periode'] ?? null,
                                    'jumlah' => $hist['jumlah'] ?? null,
                                    'status' => $hist['status'] ?? 'Selesai',
                                ]);
                                $count++;
                            }
                        }
                    }

                    return $profile;
                });

                foreach ($replacedFiles as $replacement) {
                    $this->deleteReplacedProfileFile($replacement, $user);
                }

                foreach ($newFiles as $newFile) {
                    Log::info('Profile file upload committed.', [
                        'user_id' => $user->id,
                        'file_path' => Storage::url($newFile),
                    ]);
                }
            } catch (\Throwable $e) {
                foreach ($newFiles as $newFile) {
                    $this->deletePublicFile($newFile, $user->id);
                }

                Log::error('Profile update failed after file upload.', [
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);

                throw $e;
            }

            return response()->json([
                'message' => 'Profil mahasiswa berhasil diperbarui',
                'profile' => $profile->load('keluarga', 'scholarshipHistories')
            ]);
        }

        // For Staff / Akademik / Super Admin self-profile.
        // Self-editable: name, password, pas_foto, tanda_tangan.
        // Email remains account identity and is managed exclusively through
        // SuperAdmin\UserController::update by an authorized Super Admin.
        // NIP, role, status, tendik_role, sub_role, assigned_tasks, and scope
        // fields are admin-managed after onboarding.
        $request->validate([
            'name' => 'nullable|string|max:255',
            'nip' => 'prohibited',
            'password' => 'nullable|string|min:8|max:72|confirmed',
            'pas_foto' => 'nullable|image|mimes:jpeg,jpg,png,webp|max:2048',
            'tanda_tangan' => 'nullable|image|mimes:jpeg,jpg,png,webp|max:2048',
            'tanda_tangan_cap' => 'nullable|image|mimes:jpeg,jpg,png,webp|max:2048',
        ], [
            'nip.prohibited' => 'NIP hanya dapat diubah oleh Super Admin.',
        ]);

        if ($request->hasFile('tanda_tangan_cap') && !$this->canUploadStampedSignature($user)) {
            return response()->json([
                'message' => 'Tanda tangan dengan cap hanya dapat diunggah oleh Ketua Departemen.',
                'errors' => [
                    'tanda_tangan_cap' => ['Tanda tangan dengan cap hanya dapat diunggah oleh Ketua Departemen.'],
                ],
            ], 422);
        }

        if ($request->filled('name')) $user->name = trim((string) $request->input('name'));
        $passwordChanged = $request->filled('password');
        if ($passwordChanged) {
            $this->passwordCredentials->fill(
                $user,
                (string) $request->input('password'),
                PasswordSetMethod::SelfServiceChange,
                $user->id,
            );
        }

        $replacedFiles = [];
        $newFiles = [];

        try {
            if ($request->hasFile('pas_foto')) {
                $path = $request->file('pas_foto')->store('profiles/fotos', 'public');
                if (!$path) {
                    throw new \RuntimeException('Failed to store profile photo.');
                }
                $newFiles[] = $path;
                $replacedFiles[] = [
                    'old' => $user->photo_path,
                    'new' => $path,
                    'field' => 'users.photo_path',
                ];
                $user->photo_path = Storage::url($path);
            }

            if ($request->hasFile('tanda_tangan')) {
                $path = $this->storeSignatureUpload($request->file('tanda_tangan'), 'profiles/signatures', 'tanda_tangan');
                if (!$path) {
                    throw new \RuntimeException('Failed to store profile signature.');
                }
                $newFiles[] = $path;
                $replacedFiles[] = [
                    'old' => $user->signature_path,
                    'new' => $path,
                    'field' => 'users.signature_path',
                ];
                $user->signature_path = Storage::url($path);
            }

            // Stamped signature: stored without a users column, in a per-user
            // directory that holds only the current file (see AcademicSignatoryService).
            $staleStampedFiles = [];
            if ($request->hasFile('tanda_tangan_cap')) {
                $stampedDirectory = app(AcademicSignatoryService::class)->stampedSignatureDirectory($user);
                $staleStampedFiles = Storage::disk('public')->files($stampedDirectory);
                $path = $this->storeSignatureUpload($request->file('tanda_tangan_cap'), $stampedDirectory, 'tanda_tangan_cap');
                if (!$path) {
                    throw new \RuntimeException('Failed to store profile stamped signature.');
                }
                $newFiles[] = $path;
            }

            DB::transaction(function () use ($user, $passwordChanged) {
                $user->save();
                if ($passwordChanged) {
                    $this->passwordCredentials->revokeAccess($user);
                }
            });

            foreach ($replacedFiles as $replacement) {
                $this->deleteReplacedProfileFile($replacement, $user);
            }

            foreach ($staleStampedFiles as $staleStampedFile) {
                $this->deleteStampedSignatureFile($staleStampedFile, $user->id);
            }

            foreach ($newFiles as $newFile) {
                Log::info('Profile file upload committed.', [
                    'user_id' => $user->id,
                    'file_path' => Storage::url($newFile),
                ]);
            }
        } catch (\Throwable $e) {
            foreach ($newFiles as $newFile) {
                if (str_starts_with($newFile, AcademicSignatoryService::STAMPED_SIGNATURE_DIRECTORY . '/')) {
                    $this->deleteStampedSignatureFile($newFile, $user->id);
                } else {
                    $this->deletePublicFile($newFile, $user->id);
                }
            }

            Log::error('Profile update failed after file upload.', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        return response()->json([
            'message' => 'Profil berhasil diperbarui',
            'user' => array_merge(
                $user->only(['name', 'email', 'role', 'sub_role']),
                ['nip' => $user->nip]
            ),
            'profile' => [
                'pas_foto_path' => $user->photo_path,
                'tanda_tangan_path' => $user->signature_path,
                'tanda_tangan_cap_path' => $this->stampedSignaturePathFor($user),
                'can_upload_tanda_tangan_cap' => $this->canUploadStampedSignature($user),
            ]
        ]);
    }

    /**
     * Stores a signature upload; WebP is converted to PNG because PhpWord
     * cannot embed WebP into the generated letters.
     */
    private function storeSignatureUpload(\Illuminate\Http\UploadedFile $file, string $directory, string $field): string
    {
        try {
            return app(SignatureImageNormalizer::class)->storeUploaded($file, $directory);
        } catch (\RuntimeException $e) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                $field => [$e->getMessage()],
            ]);
        }
    }

    /**
     * Deletes a file inside the user's own stamped-signature directory only.
     */
    private function deleteStampedSignatureFile(string $diskPath, int $userId): void
    {
        $diskPath = str_replace('\\', '/', $diskPath);
        $ownDirectory = AcademicSignatoryService::STAMPED_SIGNATURE_DIRECTORY . '/' . $userId . '/';
        if (!str_starts_with($diskPath, $ownDirectory) || str_contains($diskPath, '..')) {
            Log::warning('Skipped deleting stamped signature outside the owner directory.', [
                'user_id' => $userId,
                'disk_path' => $diskPath,
            ]);
            return;
        }

        try {
            if (Storage::disk('public')->exists($diskPath) && !Storage::disk('public')->delete($diskPath)) {
                Log::warning('Failed to delete stamped signature file.', [
                    'user_id' => $userId,
                    'disk_path' => $diskPath,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Exception while deleting stamped signature file.', [
                'user_id' => $userId,
                'disk_path' => $diskPath,
                'error' => $e->getMessage(),
            ]);
        }
    }

}
