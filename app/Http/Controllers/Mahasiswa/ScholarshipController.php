<?php

namespace App\Http\Controllers\Mahasiswa;

use App\Http\Controllers\Concerns\AddsSupportingDocumentMetadata;
use App\Http\Controllers\Controller;
use App\Models\LetterDocumentArtifact;
use App\Models\ScholarshipApplication;
use App\Services\BeasiswaPreviewGenerationException;
use App\Services\BeasiswaPreviewGenerationService;
use App\Services\LetterAttachmentMetadataService;
use App\Services\LetterAttachmentRequirementService;
use App\Services\LetterDocumentArtifactService;
use App\Services\LetterDocumentAccessService;
use App\Services\LetterRetentionSummaryService;
use App\Services\MahasiswaProfileDataService;
use App\Services\ScholarshipAutomationService;
use App\Support\LetterAttachmentDefinitionRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class ScholarshipController extends Controller
{
    use AddsSupportingDocumentMetadata;

    public function __construct(
        private LetterDocumentAccessService $documentAccessService,
        private MahasiswaProfileDataService $profileDataService,
        private LetterAttachmentMetadataService $attachmentMetadataService,
        private LetterRetentionSummaryService $retentionSummaryService,
    )
    {
    }

    /**
     * Get the current draft or a new application with auto-filled user data.
     */
    public function getStep1()
    {
        $user = Auth::user();
        $user->load('studyProgram.department.faculty', 'department.faculty', 'mahasiswaProfile');
        $application = $this->editableApplicationQuery($user->id)
            ->with(['mahasiswaProfile.keluarga', 'user.studyProgram.department.faculty', 'user.department.faculty'])
            ->first();

        return response()->json([
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
            ],
            'student' => $this->profileDataService->studentForUser($user),
            'profile_summary' => $this->profileDataService->profileSummaryForUser($user),
            'application' => $application ? $this->applicationPayload($this->redactGeneratedDocumentPath($application)) : null
        ]);
    }

    /**
     * Save Process 1: Biodata
     */
    public function saveStep1(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'nim' => 'required|string|max:255',
            'faculty' => 'required|string|max:255',
            'study_program' => 'required|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user = Auth::user();

        // Update Profile
        $profile = \App\Models\MahasiswaProfile::updateOrCreate(
            ['user_id' => $user->id],
            ['nim' => $request->nim]
        );

        $application = $this->editableApplicationQuery($user->id)->first();

        if ($application) {
            $application->update(['mahasiswa_profile_id' => $profile->id]);
        } else {
            $application = ScholarshipApplication::create([
                'user_id' => $user->id,
                'mahasiswa_profile_id' => $profile->id,
                'status' => ScholarshipApplication::STATUS_DRAFT,
            ]);
        }

        return response()->json([
            'message' => 'Process 1 saved successfully',
            'application' => $this->applicationPayload(
                $this->redactGeneratedDocumentPath($application->load(['mahasiswaProfile.keluarga', 'user.studyProgram.department.faculty', 'user.department.faculty']))
            )
        ]);
    }

    /**
     * Save Process 2: Personal, Family & Siblings
     */
    public function saveStep2(Request $request)
    {
        $user = Auth::user();
        $application = $this->editableApplicationQuery($user->id)->firstOrFail();

        $validator = Validator::make($request->all(), [
            'pob' => 'required|string|max:255',
            'dob' => 'required|date',
            'gender' => 'required|in:Laki-laki,Perempuan',
            'origin_address' => 'required|string|max:1000',
            'jogja_address' => 'required|string|max:1000',
            'father_name' => 'required|string|max:255',
            'father_job' => 'required|string|max:255',
            'father_income' => 'required|numeric',
            'father_status' => 'required|in:Hidup,Meninggal',
            'father_death_date' => 'required_if:father_status,Meninggal|nullable|date',
            'mother_name' => 'required|string|max:255',
            'mother_job' => 'required|string|max:255',
            'mother_income' => 'required|numeric',
            'mother_status' => 'required|in:Hidup,Meninggal',
            'mother_death_date' => 'required_if:mother_status,Meninggal|nullable|date',
            'guardian_name' => 'required_if:father_status,Meninggal,mother_status,Meninggal|nullable|string|max:255',
            'guardian_job' => 'required_if:father_status,Meninggal,mother_status,Meninggal|nullable|string|max:255',
            'guardian_income' => 'required_if:father_status,Meninggal,mother_status,Meninggal|nullable|numeric',
            'guardian_status' => 'required_if:father_status,Meninggal,mother_status,Meninggal|nullable|in:Hidup,Meninggal',
            'guardian_death_date' => 'required_if:guardian_status,Meninggal|nullable|date',
            'siblings' => 'nullable|array',
            'siblings.*.name' => 'required|string|max:255',
            // Step 2 is read-only (synced from Profil). Profil saves sibling
            // status as "Belum Kawin" / "Sudah Kawin" and allows an empty
            // pekerjaan, so accept exactly what Profil can store.
            'siblings.*.job_or_school' => 'nullable|string|max:255',
            'siblings.*.marital_status' => 'nullable|in:Belum Kawin,Sudah Kawin,Kawin',
            'siblings.*.relation' => 'nullable|in:Kakak,Adik',
        ], $this->step2ValidationMessages(), $this->step2ValidationAttributes());

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        // 1. Update Profile
        $profile = $user->mahasiswaProfile ?? \App\Models\MahasiswaProfile::create(['user_id' => $user->id]);

        $profileData = array_filter([
            'tempat_lahir' => $request->pob,
            'tanggal_lahir' => $request->dob,
            'jenis_kelamin' => $request->gender === 'Laki-laki' ? 'L' : ($request->gender === 'Perempuan' ? 'P' : null),
            'alamat_asal' => $request->origin_address,
            'alamat_domisili' => $request->jogja_address,
            'no_hp' => $request->phone,
        ], function($value) {
            return !is_null($value) && $value !== '';
        });

        $profile->update($profileData);

        // 2. Update Family (Ayah, Ibu, Wali) - Hanya jika ada datanya
        if ($request->filled('father_name')) {
            $this->updateFamilyMember($profile, 'ayah', [
                'nama_lengkap' => $request->father_name,
                'pekerjaan' => $request->father_job,
                'penghasilan' => $request->father_income,
                'status_hidup' => strtolower($request->father_status),
                'tanggal_meninggal' => $request->father_death_date,
            ]);
        }

        if ($request->filled('mother_name')) {
            $this->updateFamilyMember($profile, 'ibu', [
                'nama_lengkap' => $request->mother_name,
                'pekerjaan' => $request->mother_job,
                'penghasilan' => $request->mother_income,
                'status_hidup' => strtolower($request->mother_status),
                'tanggal_meninggal' => $request->mother_death_date,
            ]);
        }

        if ($request->filled('guardian_name')) {
            $this->updateFamilyMember($profile, 'wali', [
                'nama_lengkap' => $request->guardian_name,
                'pekerjaan' => $request->guardian_job,
                'penghasilan' => $request->guardian_income,
                'status_hidup' => strtolower($request->guardian_status),
                'tanggal_meninggal' => $request->guardian_death_date,
            ]);
        }

        // 3. Update Siblings
        if ($request->has('siblings')) {
            $profile->keluarga()->where('jenis_relasi', 'saudara')->delete();
            foreach ($request->siblings as $sib) {
                $profile->keluarga()->create([
                    'jenis_relasi' => 'saudara',
                    'nama_lengkap' => $sib['name'],
                    'pekerjaan' => $sib['job_or_school'] ?? null,
                    'status_hidup' => 'hidup',
                    'status_kawin' => $sib['marital_status'] ?? null,
                    'keterangan' => $sib['relation'] ?? null,
                ]);
            }
        }

        return response()->json([
            'message' => 'Process 2 saved successfully',
            'application' => $this->applicationPayload(
                $this->redactGeneratedDocumentPath($application->load(['mahasiswaProfile.keluarga', 'user.studyProgram.department.faculty', 'user.department.faculty']))
            )
        ]);
    }

    private function updateFamilyMember($profile, $relation, $data)
    {
        // Filter out empty values to avoid overwriting with null
        $filteredData = array_filter($data, function($value) {
            return !is_null($value) && $value !== '';
        });

        if (empty($filteredData)) return null;

        return $profile->keluarga()->updateOrCreate(
            ['jenis_relasi' => $relation],
            $filteredData
        );
    }

    /**
     * Save Process 3: Academic & History
     */
    public function saveStep3(Request $request, \App\Services\LetterAttachmentUploadService $attachmentUploadService)
    {
        $application = $this->editableApplicationQuery(Auth::id())->firstOrFail();

        $validator = Validator::make($request->all(), [
            'scholarship_name' => 'required|string|max:255',
            'current_semester' => 'required|integer',
            'family_dependents' => 'required|integer',
            'gpa_last_semesters' => 'required|numeric',
            'ipk' => 'required|numeric',
            'sks_last_semesters' => 'required|integer',
            'total_sks_passed' => 'required|integer',
            'total_sks_required' => 'nullable|integer|min:0',
            'on_leave' => 'required|in:Sudah,Belum',
            'leave_semester' => 'required_if:on_leave,Sudah|nullable|integer',
            'thesis_status' => 'required|in:Sudah,Belum',
            'exam_plan_date' => 'nullable|date',
            'has_scholarship_history' => 'required',
            'scholarship_histories' => 'nullable|array|max:5',
            'scholarship_histories.*.nama_beasiswa' => 'required_with:scholarship_histories|string|max:255',
            'scholarship_histories.*.periode' => 'required_with:scholarship_histories|string|max:255',
            'scholarship_histories.*.jumlah' => 'required_with:scholarship_histories|string|max:255',
            'scholarship_histories.*.status' => 'required_with:scholarship_histories|in:Aktif,Selesai',
            'transkrip_nilai' => 'nullable|file|mimes:pdf|max:' . LetterAttachmentDefinitionRegistry::maxKb(ScholarshipApplication::LETTER_TYPE, 'transkrip_nilai'),
            'slip_gaji_ayah' => 'nullable|file|mimes:pdf|max:' . LetterAttachmentDefinitionRegistry::maxKb(ScholarshipApplication::LETTER_TYPE, 'slip_gaji_ayah'),
            'slip_gaji_ibu' => 'nullable|file|mimes:pdf|max:' . LetterAttachmentDefinitionRegistry::maxKb(ScholarshipApplication::LETTER_TYPE, 'slip_gaji_ibu'),
        ], $this->step3ValidationMessages(), $this->step3ValidationAttributes());

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        // Supporting-document writes go to the PRIVATE local disk via the shared
        // attachment registry. Legacy *_path columns are intentionally left
        // untouched until the guarded column-removal migration.
        foreach (['transkrip_nilai', 'slip_gaji_ayah', 'slip_gaji_ibu'] as $documentKey) {
            if ($request->hasFile($documentKey)) {
                $attachmentUploadService->store(
                    $application,
                    ScholarshipApplication::LETTER_TYPE,
                    $documentKey,
                    $request->file($documentKey),
                    Auth::id(),
                );
            }
        }
        $application->save();

        // Handle sync to profile's scholarship_histories
        if ($request->has('scholarship_histories')) {
            $profile = \App\Models\MahasiswaProfile::where('user_id', \Illuminate\Support\Facades\Auth::id())->first();
            if ($profile) {
                $profile->scholarshipHistories()->delete();
                foreach ($request->scholarship_histories as $sh) {
                    $profile->scholarshipHistories()->create([
                        'nama_beasiswa' => $sh['nama_beasiswa'] ?? '',
                        'periode' => $sh['periode'] ?? '',
                        'jumlah' => $sh['jumlah'] ?? '',
                        'status' => $sh['status'] ?? 'Selesai',
                    ]);
                }
            }
        }

        $updateData = $request->only([
            'scholarship_name',
            'current_semester',
            'family_dependents',
            'gpa_last_semesters',
            'ipk',
            'sks_last_semesters',
            'total_sks_passed',
            'total_sks_required',
            'on_leave',
            'leave_semester',
            'thesis_status',
            'exam_plan_date',
            'has_scholarship_history',
        ]);
        
        // Map frontend fields to backend columns
        if (isset($updateData['gpa_last_semesters'])) {
            $updateData['gpa_last_2_semesters'] = $updateData['gpa_last_semesters'];
            unset($updateData['gpa_last_semesters']);
        }
        if (isset($updateData['sks_last_semesters'])) {
            $updateData['sks_last_2_semesters'] = $updateData['sks_last_semesters'];
            unset($updateData['sks_last_semesters']);
        }

        $application->update($updateData);

        return response()->json([
            'message' => 'Step 3 saved successfully',
            'application' => $this->applicationPayload(
                $this->redactGeneratedDocumentPath($application->load(['mahasiswaProfile.keluarga', 'user.studyProgram.department.faculty', 'user.department.faculty']))
            )
        ]);
    }

    /**
     * Process 4: Preview and Submit
     */
    public function submitApplication(
        Request $request,
        ScholarshipAutomationService $automationService,
        BeasiswaPreviewGenerationService $previewGenerationService,
        LetterAttachmentRequirementService $attachmentRequirementService,
    )
    {
        // Defense-in-depth: the FE renders an explicit declaration checkbox and gates the
        // submit button on it, but the API must also refuse submission when the declaration
        // is not accepted so direct/console submissions cannot bypass it.
        $validator = Validator::make($request->all(), [
            'declaration_accepted' => 'required|accepted',
        ], [
            'declaration_accepted.required' => 'Anda harus menyetujui pernyataan kebenaran data sebelum mengirim.',
            'declaration_accepted.accepted' => 'Anda harus menyetujui pernyataan kebenaran data sebelum mengirim.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first('declaration_accepted'),
                'errors' => $validator->errors(),
            ], 422);
        }

        $application = $this->editableApplicationQuery(Auth::id())->firstOrFail();

        $attachmentValidator = Validator::make($application->toArray(), []);
        $this->addMissingAttachmentRequirementErrors(
            $attachmentValidator,
            $attachmentRequirementService,
            ScholarshipApplication::LETTER_TYPE,
            (int) $application->getKey(),
        );
        if ($attachmentValidator->fails()) {
            return response()->json([
                'message' => $attachmentValidator->errors()->first(),
                'errors' => $attachmentValidator->errors(),
            ], 422);
        }

        $submittedAt = now();

        try {
            $previewGenerationService->generateForPhase(
                $application,
                LetterDocumentArtifact::PHASE_TENDIK_REVIEW,
                [
                    'status' => ScholarshipApplication::STATUS_SUBMITTED,
                    'submitted_at' => $submittedAt,
                    'tanggal_surat' => $submittedAt,
                ],
                Auth::id(),
            );
        } catch (BeasiswaPreviewGenerationException $exception) {
            report($exception);

            return response()->json([
                'message' => 'Dokumen pratinjau pengajuan belum dapat dibuat. Silakan coba lagi.',
            ], 503);
        }

        try {
            [$application, $assignedTendik] = DB::transaction(function () use ($application, $automationService, $submittedAt) {
                $lockedApplication = ScholarshipApplication::query()
                    ->whereKey($application->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    (int) $lockedApplication->user_id !== (int) Auth::id()
                    || !in_array($lockedApplication->status, [
                        ScholarshipApplication::STATUS_DRAFT,
                        ScholarshipApplication::STATUS_REVISION,
                    ], true)
                ) {
                    throw new RuntimeException('Scholarship application is no longer submittable.');
                }

                $lockedApplication->status = ScholarshipApplication::STATUS_SUBMITTED;
                $lockedApplication->submitted_at = $submittedAt;
                $lockedApplication->save();

                $assignedTendik = $automationService->assignApplication($lockedApplication);

                return [$lockedApplication->fresh(), $assignedTendik];
            });
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => 'Pengajuan sudah berubah dan tidak dapat dikirim ulang.',
            ], 409);
        }

        // The assigned Tendik's "review this application" notification (in-app +
        // email) is projected by the C7N1 assignment seam inside assignApplication()
        // above — no manual dispatch here.

        return response()->json([
            'message' => 'Aplikasi berhasil dikirim dan sedang diproses oleh staf beasiswa.',
            'application' => $this->applicationPayload(
                $this->redactGeneratedDocumentPath($application->load(['mahasiswaProfile.keluarga', 'user.studyProgram.department.faculty', 'user.department.faculty']))
            ),
            'assigned_to' => $assignedTendik ? $assignedTendik->name : null,
            'docx_path' => null
        ]);
    }

    /**
     * Get all applications for the authenticated Mahasiswa
     */
    public function getApplications()
    {
        $applications = ScholarshipApplication::where('user_id', Auth::id())
            ->where('status', '!=', ScholarshipApplication::STATUS_DRAFT)
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function (ScholarshipApplication $application) {
                return $this->forMahasiswaApplicationListResponse($application);
            });

        return response()->json([
            'applications' => $applications
        ]);
    }

    /**
     * Read-only view of a single application owned by the authenticated Mahasiswa.
     * Lets the FE render the existing-submission detail instead of opening a new
     * draft when a Submitted+ application already exists. Status is never mutated.
     */
    public function showForMahasiswa(ScholarshipApplication $application)
    {
        $this->documentAccessService->ensureOwner($application, Auth::user());

        $application = $this->redactGeneratedDocumentPath(
            $application->load([
                'mahasiswaProfile.keluarga',
                'mahasiswaProfile.scholarshipHistories',
                'user.studyProgram.department.faculty',
                'user.department.faculty',
            ])
        );
        $application->setAttribute('letter_type', ScholarshipApplication::LETTER_TYPE);

        return response()->json([
            'application' => $this->applicationPayload($application),
            'profile_summary' => $this->profileDataService->profileSummaryForApplication($application),
        ]);
    }

    public function complete(
        ScholarshipApplication $application,
        LetterDocumentArtifactService $artifactService,
    )
    {
        $this->documentAccessService->ensureOwner($application, Auth::user());

        if (!$this->documentAccessService->canComplete($application)) {
            return response()->json([
                'message' => 'Pengajuan tidak berada pada tahap review mahasiswa.'
            ], 403);
        }

        $artifactError = $this->completionArtifactError($application, $artifactService);
        if ($artifactError) {
            return $artifactError;
        }

        $completedAt = now();

        try {
            $application = DB::transaction(function () use ($application, $completedAt) {
                $lockedApplication = ScholarshipApplication::query()
                    ->whereKey($application->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    (int) $lockedApplication->user_id !== (int) Auth::id()
                    || $lockedApplication->status !== ScholarshipApplication::STATUS_READY_FOR_STUDENT_REVIEW
                ) {
                    throw new RuntimeException('Scholarship application is no longer completable.');
                }

                $lockedApplication->update([
                    'status' => ScholarshipApplication::STATUS_COMPLETED,
                    'student_reviewed_at' => $lockedApplication->student_reviewed_at ?? $completedAt,
                    'completed_at' => $completedAt,
                ]);

                return $lockedApplication->fresh();
            });
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => 'Pengajuan sudah berubah dan tidak dapat diselesaikan ulang.',
            ], 409);
        }

        return response()->json([
            'message' => 'Pengajuan berhasil diselesaikan.',
            'application' => $this->applicationPayload($application),
        ]);
    }

    private function completionArtifactError(
        ScholarshipApplication $application,
        LetterDocumentArtifactService $artifactService,
    ): ?JsonResponse {
        $artifact = $artifactService->latestArtifact(
            ScholarshipApplication::LETTER_TYPE,
            (int) $application->getKey(),
            LetterDocumentArtifact::PHASE_MAHASISWA_REVIEW,
        );

        if (!$artifact) {
            return $this->completionArtifactUnavailable();
        }

        if ($artifact->status === LetterDocumentArtifact::STATUS_GENERATING) {
            return $this->completionArtifactErrorResponse(
                'Dokumen final masih sedang dibuat. Silakan coba lagi beberapa saat.',
                'artifact_generating',
                409,
            );
        }

        if ($artifact->status === LetterDocumentArtifact::STATUS_FAILED) {
            return $this->completionArtifactErrorResponse(
                'Dokumen final belum dapat tersedia karena proses pembuatan terakhir gagal. Silakan coba lagi nanti.',
                'artifact_failed',
                503,
            );
        }

        if (
            $artifact->status !== LetterDocumentArtifact::STATUS_READY
            || !$this->isExpectedPrivateArtifactPdfPath($artifact->pdf_path)
            || !Storage::disk('local')->exists($artifact->pdf_path)
        ) {
            return $this->completionArtifactUnavailable();
        }

        return null;
    }

    private function completionArtifactUnavailable(): JsonResponse
    {
        return $this->completionArtifactErrorResponse(
            'Dokumen final PDF belum tersedia.',
            'artifact_unavailable',
            404,
        );
    }

    private function completionArtifactErrorResponse(string $message, string $reason, int $status): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'reason' => $reason,
        ], $status);
    }

    private function isExpectedPrivateArtifactPdfPath(?string $path): bool
    {
        if (!is_string($path) || trim($path) === '') {
            return false;
        }

        $path = str_replace('\\', '/', trim($path));

        return !str_contains($path, '..')
            && str_starts_with(
                $path,
                'letter-document-artifacts/' . ScholarshipApplication::LETTER_TYPE . '/',
            )
            && str_ends_with(strtolower($path), '.pdf');
    }

    public function finalDownload(ScholarshipApplication $application)
    {
        $decision = $this->documentAccessService->finalDownload(
            $application,
            Auth::user(),
            ScholarshipApplication::LETTER_TYPE,
        );

        if (!$decision->allowedToDownload() || $decision->absolutePath() === null) {
            return response()->json([
                'message' => $decision->message(),
                'reason' => $decision->reason(),
            ], $decision->status());
        }

        $response = response()->download(
            $decision->absolutePath(),
            $this->finalPdfFilename($application),
            [
                'Content-Type' => 'application/pdf',
                'X-Content-Type-Options' => 'nosniff',
            ]
        );

        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private function editableApplicationQuery($userId)
    {
        return ScholarshipApplication::where('user_id', $userId)
            ->whereIn('status', [
                ScholarshipApplication::STATUS_REVISION,
                ScholarshipApplication::STATUS_DRAFT,
            ])
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [ScholarshipApplication::STATUS_REVISION])
            ->latest();
    }

    private function redactGeneratedDocumentPath(ScholarshipApplication $application): ScholarshipApplication
    {
        $application->setAttribute('generated_docx_path', null);

        return $application;
    }

    /**
     * History / dashboard rows only read the application's own columns (id,
     * status, dates, scholarship_name, revision_note), like the other four
     * letter lists. The student's profile, family data and the normalised
     * student block stay on the detail and draft endpoints, which are the
     * ones that render them.
     */
    private function forMahasiswaApplicationListResponse(ScholarshipApplication $application): array
    {
        $application = $this->redactGeneratedDocumentPath($application);
        $application->setAttribute('letter_type', ScholarshipApplication::LETTER_TYPE);

        return $this->withSupportingDocumentMetadataPayload(
            $application->withoutRelations()->toArray(),
            $application,
            ScholarshipApplication::LETTER_TYPE,
            $this->attachmentMetadataService,
            $this->retentionSummaryService,
        );
    }

    private function applicationPayload(ScholarshipApplication $application): array
    {
        $application = $this->redactGeneratedDocumentPath($application);
        $application->loadMissing([
            'mahasiswaProfile.keluarga',
            'user.studyProgram.department.faculty',
            'user.department.faculty',
        ]);

        $payload = $this->trimMahasiswaApplicationPayload(
            $this->profileDataService->applicationPayload($application)
        );

        return $this->withSupportingDocumentMetadataPayload(
            $payload,
            $application,
            ScholarshipApplication::LETTER_TYPE,
            $this->attachmentMetadataService,
            $this->retentionSummaryService,
        );
    }

    /**
     * Drop duplicated identity data from the Mahasiswa draft/detail payload.
     * `normalized_student` repeats `student` (which is built from it), and the
     * FE reads only name, email and the study program / department / faculty
     * names from `user`; `mahasiswa_profile` and `profile_summary` stay whole.
     */
    private function trimMahasiswaApplicationPayload(array $payload): array
    {
        unset($payload['normalized_student']);

        if (is_array($payload['user'] ?? null)) {
            $payload['user'] = $this->onlyKeys($payload['user'], [
                'id', 'name', 'email', 'study_program_id', 'department_id',
            ], [
                'study_program' => fn (array $program) => $this->onlyKeys($program, [
                    'id', 'code', 'name', 'department_id',
                ], [
                    'department' => fn (array $department) => $this->trimDepartment($department),
                ]),
                'department' => fn (array $department) => $this->trimDepartment($department),
            ]);
        }

        return $payload;
    }

    private function trimDepartment(array $department): array
    {
        return $this->onlyKeys($department, ['id', 'code', 'name', 'faculty_id'], [
            'faculty' => fn (array $faculty) => $this->onlyKeys($faculty, ['id', 'code', 'name']),
        ]);
    }

    /**
     * @param  array<int, string>  $keys
     * @param  array<string, callable(array): array>  $nested
     */
    private function onlyKeys(array $data, array $keys, array $nested = []): array
    {
        $result = array_intersect_key($data, array_flip($keys));

        foreach ($nested as $key => $trim) {
            if (array_key_exists($key, $data)) {
                $result[$key] = is_array($data[$key]) ? $trim($data[$key]) : $data[$key];
            }
        }

        return $result;
    }

    private function finalPdfFilename(ScholarshipApplication $application): string
    {
        return 'surat-permohonan-beasiswa-' . $application->id . '.pdf';
    }

    private function addMissingAttachmentRequirementErrors(
        \Illuminate\Validation\Validator $validator,
        LetterAttachmentRequirementService $attachmentRequirementService,
        string $letterType,
        int $applicationId,
    ): void {
        $validator->after(function (\Illuminate\Validation\Validator $validator) use ($attachmentRequirementService, $letterType, $applicationId): void {
            foreach ($attachmentRequirementService->missingRequiredDocumentKeys($letterType, $applicationId) as $documentKey) {
                $attribute = $attachmentRequirementService->legacyValidationAttribute($letterType, $documentKey);
                $label = self::SUPPORTING_DOCUMENT_LABELS[$documentKey] ?? str_replace('_', ' ', $documentKey);
                $validator->errors()->add(
                    $attribute,
                    "{$label} wajib diunggah. Kembali ke langkah Data Pengajuan untuk mengunggahnya.",
                );
            }
        });
    }

    private const SUPPORTING_DOCUMENT_LABELS = [
        'transkrip_nilai' => 'Transkrip Nilai',
        'slip_gaji_ayah' => 'Slip Gaji / Penghasilan Ayah/Wali',
        'slip_gaji_ibu' => 'Slip Gaji / Penghasilan Ibu',
    ];

    /**
     * Step 2 data is read-only in the form and comes from Profil, so every
     * message tells the student to fix it there.
     *
     * @return array<string, string>
     */
    private function step2ValidationMessages(): array
    {
        $fixInProfile = ' Lengkapi melalui halaman Profil Mahasiswa, lalu buka kembali formulir ini.';

        return [
            'required' => ':attribute belum diisi.' . $fixInProfile,
            'required_if' => ':attribute belum diisi.' . $fixInProfile,
            'date' => ':attribute tidak valid.' . $fixInProfile,
            'numeric' => ':attribute harus berupa angka.' . $fixInProfile,
            'in' => ':attribute tidak valid.' . $fixInProfile,
            'string' => ':attribute tidak valid.' . $fixInProfile,
            'max.string' => ':attribute maksimal :max karakter.' . $fixInProfile,
            'array' => ':attribute tidak valid.' . $fixInProfile,
        ];
    }

    /** @return array<string, string> */
    private function step2ValidationAttributes(): array
    {
        return [
            'pob' => 'Tempat lahir',
            'dob' => 'Tanggal lahir',
            'gender' => 'Jenis kelamin',
            'origin_address' => 'Alamat asal',
            'jogja_address' => 'Alamat di Yogyakarta',
            'father_name' => 'Nama ayah',
            'father_job' => 'Pekerjaan ayah',
            'father_income' => 'Penghasilan ayah',
            'father_status' => 'Status ayah',
            'father_death_date' => 'Tanggal meninggal ayah',
            'mother_name' => 'Nama ibu',
            'mother_job' => 'Pekerjaan ibu',
            'mother_income' => 'Penghasilan ibu',
            'mother_status' => 'Status ibu',
            'mother_death_date' => 'Tanggal meninggal ibu',
            'guardian_name' => 'Nama wali',
            'guardian_job' => 'Pekerjaan wali',
            'guardian_income' => 'Penghasilan wali',
            'guardian_status' => 'Status wali',
            'guardian_death_date' => 'Tanggal meninggal wali',
            'siblings' => 'Data saudara kandung',
            'siblings.*.name' => 'Nama saudara kandung',
            'siblings.*.job_or_school' => 'Pekerjaan/sekolah saudara kandung',
            'siblings.*.marital_status' => 'Status perkawinan saudara kandung',
            'siblings.*.relation' => 'Keterangan (kakak/adik) saudara kandung',
        ];
    }

    /** @return array<string, string> */
    private function step3ValidationMessages(): array
    {
        $maxLabel = LetterAttachmentDefinitionRegistry::formatKb(
            LetterAttachmentDefinitionRegistry::maxKb(ScholarshipApplication::LETTER_TYPE, 'transkrip_nilai'),
        );

        return [
            'required' => ':attribute wajib diisi.',
            'required_if' => ':attribute wajib diisi.',
            'required_with' => ':attribute wajib diisi.',
            'integer' => ':attribute harus berupa bilangan bulat.',
            'numeric' => ':attribute harus berupa angka.',
            'min' => ':attribute tidak boleh kurang dari :min.',
            'date' => ':attribute harus berupa tanggal yang valid.',
            'in' => ':attribute tidak valid.',
            'string' => ':attribute tidak valid.',
            'max.string' => ':attribute maksimal :max karakter.',
            'array' => ':attribute tidak valid.',
            'scholarship_histories.max' => 'Riwayat beasiswa maksimal :max data.',
            'file' => ':attribute harus berupa file.',
            'uploaded' => ':attribute gagal diunggah. Pastikan ukuran file tidak melebihi ' . $maxLabel . ' lalu coba lagi.',
            'mimes' => ':attribute harus berupa file PDF.',
            'transkrip_nilai.max' => ':attribute terlalu besar. Ukuran maksimal ' . $maxLabel . '.',
            'slip_gaji_ayah.max' => ':attribute terlalu besar. Ukuran maksimal ' . $maxLabel . '.',
            'slip_gaji_ibu.max' => ':attribute terlalu besar. Ukuran maksimal ' . $maxLabel . '.',
        ];
    }

    /** @return array<string, string> */
    private function step3ValidationAttributes(): array
    {
        return [
            'scholarship_name' => 'Nama beasiswa',
            'current_semester' => 'Semester saat ini',
            'family_dependents' => 'Jumlah tanggungan keluarga',
            'gpa_last_semesters' => 'IP 2 semester terakhir',
            'ipk' => 'IPK',
            'sks_last_semesters' => 'Jumlah SKS 2 semester terakhir',
            'total_sks_passed' => 'SKS kumulatif',
            'total_sks_required' => 'Jumlah beban SKS untuk lulus',
            'on_leave' => 'Status cuti kuliah',
            'leave_semester' => 'Semester cuti',
            'thesis_status' => 'Status skripsi',
            'exam_plan_date' => 'Rencana ujian pendadaran',
            'has_scholarship_history' => 'Riwayat menerima beasiswa',
            'scholarship_histories' => 'Riwayat beasiswa',
            'scholarship_histories.*.nama_beasiswa' => 'Nama beasiswa pada riwayat',
            'scholarship_histories.*.periode' => 'Periode beasiswa pada riwayat',
            'scholarship_histories.*.jumlah' => 'Dana per bulan pada riwayat',
            'scholarship_histories.*.status' => 'Status beasiswa pada riwayat',
            'transkrip_nilai' => self::SUPPORTING_DOCUMENT_LABELS['transkrip_nilai'],
            'slip_gaji_ayah' => self::SUPPORTING_DOCUMENT_LABELS['slip_gaji_ayah'],
            'slip_gaji_ibu' => self::SUPPORTING_DOCUMENT_LABELS['slip_gaji_ibu'],
        ];
    }
}
