<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AddsSupportingDocumentMetadata;
use App\Http\Controllers\Concerns\AuthorizesAcademicApplications;
use App\Http\Controllers\Concerns\RequiresKaprodiParaf;
use App\Http\Controllers\Concerns\ResolvesKadepSignatureVariant;
use App\Models\LetterDocumentArtifact;
use App\Models\SuratIzinPenelitianApplication;
use App\Services\AcademicRoutingService;
use App\Services\AcademicSignatoryService;
use App\Services\LetterAssignmentService;
use App\Services\LetterAttachmentMetadataService;
use App\Services\LetterAttachmentRequirementService;
use App\Services\LetterDocumentAccessService;
use App\Services\LetterDocumentArtifactService;
use App\Services\LetterRetentionSummaryService;
use App\Services\MahasiswaProfileDataService;
use App\Services\SuratIzinPenelitianGroupMemberService;
use App\Services\SuratIzinPenelitianPreviewGenerationException;
use App\Services\SuratIzinPenelitianPreviewGenerationService;
use App\Services\SuratIzinPenelitianService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * Surat Permohonan Izin Penelitian dan Pengambilan Data untuk Proyek Akhir.
 * Same workflow and conventions as SuratTugasController (Tendik → Kaprodi →
 * Kadep → mahasiswa), for one student or a group (kelompok), no supporting documents. Tendik
 * approval requires nomor_surat.
 */
class SuratIzinPenelitianController extends Controller
{
    use AuthorizesAcademicApplications;
    use RequiresKaprodiParaf;
    use ResolvesKadepSignatureVariant;
    use AddsSupportingDocumentMetadata;

    /** Letter data the student fills in (everything else is derived). */
    private const LETTER_FIELDS = [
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
    ];

    public function __construct(
        private LetterDocumentAccessService $documentAccessService,
        private LetterAssignmentService $assignmentService,
        private AcademicRoutingService $academicRoutingService,
        private MahasiswaProfileDataService $profileDataService,
        private LetterAttachmentMetadataService $attachmentMetadataService,
        private LetterRetentionSummaryService $retentionSummaryService,
        private SuratIzinPenelitianGroupMemberService $groupMemberService,
    ) {
    }

    /**
     * Group letters: find a fellow student of the same prodi by exact NIM.
     * Returns only what the letter prints, never contact or personal data.
     */
    public function lookupNim(Request $request): JsonResponse
    {
        $nim = $request->query('nim');
        if (!is_string($nim) || mb_strlen($nim) > 50) {
            return response()->json(['message' => 'NIM tidak valid.'], 422);
        }

        $result = $this->groupMemberService->lookup($nim, Auth::user());
        if (!$result['ok']) {
            return response()->json(['message' => $result['message']], 422);
        }

        return response()->json(['member' => $result['member']]);
    }

    public function getApplications()
    {
        $applications = SuratIzinPenelitianApplication::where('user_id', Auth::id())
            ->where('status', '!=', SuratIzinPenelitianApplication::STATUS_DRAFT)
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'applications' => $applications->map(fn ($application) => $this->forMahasiswaResponse($application)),
        ]);
    }

    public function getDraft(Request $request)
    {
        $user = Auth::user();
        $user->load('studyProgram.department.faculty', 'mahasiswaProfile');

        $application = $this->findEditableApplication(
            (int) $user->id,
            $this->requestedJenis($request->query('jenis')),
        );
        $application?->load('mahasiswaProfile');

        return response()->json([
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
                'study_program' => $user->studyProgram,
            ],
            'profile' => $user->mahasiswaProfile,
            'profile_summary' => $this->profileDataService->profileSummaryForUser($user),
            'application' => $application ? $this->forMahasiswaResponse($application) : null,
        ]);
    }

    public function saveDraft(Request $request)
    {
        $validator = Validator::make($request->all(), $this->applicationRules($request->all()));
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $groupData = $this->groupDataFromRequest($request);
        if ($groupData instanceof JsonResponse) {
            return $groupData;
        }

        $application = $this->getOrCreateDraftApplication(
            $this->requestedJenis($request->input('jenis_pengajuan')),
        );
        $application->update(array_merge($request->only(self::LETTER_FIELDS), $groupData));

        return response()->json([
            'message' => 'Draft Surat Izin Penelitian berhasil disimpan',
            'application' => $this->forMahasiswaResponse($application->fresh('mahasiswaProfile')),
        ]);
    }

    public function submitApplication(
        Request $request,
        SuratIzinPenelitianService $service,
        SuratIzinPenelitianPreviewGenerationService $previewGenerationService,
        LetterAttachmentRequirementService $attachmentRequirementService,
    ) {
        $application = $this->findEditableApplication(
            (int) Auth::id(),
            $this->requestedJenis($request->query('jenis')),
        );
        if (!$application) {
            throw (new ModelNotFoundException())->setModel(SuratIzinPenelitianApplication::class);
        }

        $applicationData = $application->toArray();
        $validator = Validator::make($applicationData, $this->submissionRules($applicationData));
        $this->addMissingAttachmentRequirementErrors(
            $validator,
            $attachmentRequirementService,
            SuratIzinPenelitianApplication::LETTER_TYPE,
            (int) $application->getKey(),
        );
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // Group letters: re-read every member from the database right before
        // the letter is generated, so names and prodi are current.
        if ($application->isKelompok()) {
            $resolved = $this->groupMemberService->resolve($application->anggotaKelompok(), Auth::user(), true);
            if ($resolved['errors'] !== []) {
                return response()->json(['errors' => ['anggota_kelompok' => $resolved['errors']]], 422);
            }
            $application->update(['anggota_kelompok' => $resolved['members']]);
        }

        $submittedAt = now();
        $actorId = Auth::id();

        try {
            $previewGenerationService->generateForPhase(
                $application,
                LetterDocumentArtifact::PHASE_TENDIK_REVIEW,
                [
                    'status' => SuratIzinPenelitianApplication::STATUS_SUBMITTED,
                    'submitted_at' => $submittedAt,
                    'tanggal_surat' => $submittedAt,
                ],
                $actorId,
            );
        } catch (SuratIzinPenelitianPreviewGenerationException $exception) {
            report($exception);

            return response()->json([
                'message' => 'Dokumen pratinjau pengajuan belum dapat dibuat. Silakan coba lagi.',
            ], 503);
        }

        try {
            [$application, $assignedTendik] = DB::transaction(function () use ($application, $service, $submittedAt) {
                $lockedApplication = SuratIzinPenelitianApplication::query()
                    ->whereKey($application->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    (int) $lockedApplication->user_id !== (int) Auth::id()
                    || !in_array($lockedApplication->status, [
                        SuratIzinPenelitianApplication::STATUS_DRAFT,
                        SuratIzinPenelitianApplication::STATUS_REVISION,
                    ], true)
                ) {
                    throw new RuntimeException('Surat Izin Penelitian application is no longer submittable.');
                }

                $lockedApplication->update([
                    'status' => SuratIzinPenelitianApplication::STATUS_SUBMITTED,
                    'submitted_at' => $submittedAt,
                    'revision_note' => null,
                    'rejection_reason' => null,
                ]);

                $assignedTendik = $service->assignApplication($lockedApplication);

                return [$lockedApplication->fresh(), $assignedTendik];
            });
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => 'Pengajuan sudah berubah dan tidak dapat dikirim ulang.',
            ], 409);
        }

        return response()->json([
            'message' => 'Pengajuan Surat Izin Penelitian berhasil dikirim',
            'application' => $this->forMahasiswaResponse($application->fresh('mahasiswaProfile')),
            'assigned_to' => $assignedTendik?->name,
        ]);
    }

    public function showForMahasiswa(SuratIzinPenelitianApplication $application)
    {
        $this->documentAccessService->ensureOwner($application, Auth::user());
        $application->load([
            'user.studyProgram.department.faculty',
            'user.department.faculty',
            'mahasiswaProfile',
            'assignedTendik',
        ]);

        return response()->json([
            'application' => $this->forMahasiswaResponse($application),
            'profile_summary' => $this->profileDataService->profileSummaryForApplication($application),
        ]);
    }

    public function showForReviewer(SuratIzinPenelitianApplication $application)
    {
        $this->authorizeTendikDetailIfApplicable(SuratIzinPenelitianApplication::LETTER_TYPE);
        if (Auth::user()?->role === 'tendik') {
            $application->setAttribute(
                'viewer_can_act',
                $this->assignmentService->canHandle(Auth::user(), SuratIzinPenelitianApplication::LETTER_TYPE),
            );
        }
        $this->authorizeAcademicDetailIfApplicable($application);

        $application->load([
            'user.studyProgram.department.faculty',
            'user.department.faculty',
            'mahasiswaProfile',
            'assignedTendik',
        ]);

        return response()->json([
            'application' => $this->withSupportingDocumentMetadata(
                $application,
                SuratIzinPenelitianApplication::LETTER_TYPE,
                $this->attachmentMetadataService,
                $this->retentionSummaryService,
            ),
            'profile_summary' => $this->profileDataService->profileSummaryForApplication($application),
        ]);
    }

    public function approveByTendik(
        Request $request,
        SuratIzinPenelitianApplication $application,
        SuratIzinPenelitianPreviewGenerationService $previewGenerationService,
    ) {
        $this->authorizeTendikAction(SuratIzinPenelitianApplication::LETTER_TYPE);

        $validator = Validator::make($request->all(), [
            'nomor_surat' => ['required', 'string', 'max:100'],
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        if ($application->status !== SuratIzinPenelitianApplication::STATUS_SUBMITTED) {
            return response()->json(['message' => 'Pengajuan tidak berada pada tahap verifikasi Tendik.'], 422);
        }

        $approvedAt = now();
        $actorId = Auth::id();
        $nomorSurat = $request->input('nomor_surat');

        try {
            $previewGenerationService->generateForPhase(
                $application,
                LetterDocumentArtifact::PHASE_PRODI_REVIEW,
                [
                    'status' => SuratIzinPenelitianApplication::STATUS_APPROVED_TENDIK,
                    'nomor_surat' => $nomorSurat,
                    'tendik_approved_at' => $approvedAt,
                    'tendik_approved_by' => $actorId,
                    'tanggal_surat' => $approvedAt,
                ],
                $actorId,
            );
        } catch (SuratIzinPenelitianPreviewGenerationException $exception) {
            report($exception);

            return response()->json([
                'message' => 'Dokumen pratinjau verifikasi belum dapat dibuat. Silakan coba lagi.',
            ], 503);
        }

        try {
            $application = DB::transaction(function () use ($application, $approvedAt, $actorId, $nomorSurat) {
                $lockedApplication = SuratIzinPenelitianApplication::query()
                    ->whereKey($application->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $actor = Auth::user()?->fresh();
                if (
                    !$actor
                    || !$this->assignmentService->canHandleAny($actor, SuratIzinPenelitianApplication::LETTER_TYPE)
                    || $lockedApplication->status !== SuratIzinPenelitianApplication::STATUS_SUBMITTED
                ) {
                    throw new RuntimeException('Surat Izin Penelitian application is no longer approvable by Tendik.');
                }

                $lockedApplication->update([
                    'status' => SuratIzinPenelitianApplication::STATUS_APPROVED_TENDIK,
                    'nomor_surat' => $nomorSurat,
                    'assigned_to' => $actorId, // shared queue: whoever processes it owns it
                    'tendik_approved_at' => $approvedAt,
                    'tendik_approved_by' => $actorId,
                    'revision_note' => null,
                    'rejection_reason' => null,
                ]);

                return $lockedApplication->fresh();
            });
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => 'Pengajuan sudah berubah dan tidak dapat diverifikasi ulang.',
            ], 409);
        }

        return response()->json([
            'message' => 'Pengajuan berhasil diverifikasi dan diteruskan ke Kaprodi/Sekprodi',
            'application' => $this->withRetiredAttachmentFieldsHidden(
                $application,
                SuratIzinPenelitianApplication::LETTER_TYPE,
            ),
        ]);
    }

    public function reviseByTendik(Request $request, SuratIzinPenelitianApplication $application)
    {
        $this->authorizeTendikAction(SuratIzinPenelitianApplication::LETTER_TYPE);

        return $this->markRevision($request, $application, [
            SuratIzinPenelitianApplication::STATUS_SUBMITTED,
        ]);
    }

    public function rejectByTendik(Request $request, SuratIzinPenelitianApplication $application)
    {
        $this->authorizeTendikAction(SuratIzinPenelitianApplication::LETTER_TYPE);

        return $this->markRejected($request, $application, [
            SuratIzinPenelitianApplication::STATUS_SUBMITTED,
        ]);
    }

    public function approveByAkademik(
        SuratIzinPenelitianApplication $application,
        SuratIzinPenelitianPreviewGenerationService $previewGenerationService,
        AcademicSignatoryService $signatoryService,
    ) {
        $user = Auth::user();
        $subRole = $user->sub_role;
        $guardResponse = $this->guardAcademicAction(
            $application,
            $this->academicRoutingService,
            SuratIzinPenelitianApplication::STATUS_APPROVED_TENDIK,
            SuratIzinPenelitianApplication::STATUS_APPROVED_KAPRODI,
            'Pengajuan tidak berada pada tahap persetujuan Kaprodi/Sekprodi.',
            'Pengajuan tidak berada pada tahap persetujuan Kadep/Sekdep.'
        );
        if ($guardResponse) {
            return $guardResponse;
        }

        if (in_array($subRole, ['kaprodi', 'sekprodi'], true)) {
            $approvedAt = now();
            $actorId = Auth::id();
            $letterDate = $application->tendik_approved_at
                ?? $application->submitted_at
                ?? $application->created_at
                ?? $approvedAt;

            $parafResponse = $this->missingKaprodiParafResponse($application);
            if ($parafResponse) {
                return $parafResponse;
            }

            try {
                $previewGenerationService->generateForPhase(
                    $application,
                    LetterDocumentArtifact::PHASE_DEPARTEMEN_REVIEW,
                    [
                        'status' => SuratIzinPenelitianApplication::STATUS_APPROVED_KAPRODI,
                        'kaprodi_approved_at' => $approvedAt,
                        'kaprodi_approved_by' => $actorId,
                        'tanggal_surat' => $letterDate,
                    ],
                    $actorId,
                );
            } catch (SuratIzinPenelitianPreviewGenerationException $exception) {
                report($exception);

                return response()->json([
                    'message' => 'Dokumen pratinjau persetujuan Prodi belum dapat dibuat. Silakan coba lagi.',
                ], 503);
            }

            try {
                $application = DB::transaction(function () use ($application, $approvedAt, $actorId) {
                    $lockedApplication = SuratIzinPenelitianApplication::query()
                        ->whereKey($application->getKey())
                        ->lockForUpdate()
                        ->firstOrFail();

                    $actor = Auth::user()?->fresh();
                    if (
                        !$actor
                        || !$this->academicRoutingService->isProdiApprover($actor)
                        || $lockedApplication->status !== SuratIzinPenelitianApplication::STATUS_APPROVED_TENDIK
                        || !$this->academicRoutingService->canHandleProdiStage($actor, $lockedApplication)
                    ) {
                        throw new RuntimeException('Surat Izin Penelitian application is no longer approvable by Prodi.');
                    }

                    $lockedApplication->update([
                        'status' => SuratIzinPenelitianApplication::STATUS_APPROVED_KAPRODI,
                        'kaprodi_approved_at' => $approvedAt,
                        'kaprodi_approved_by' => $actorId,
                        'revision_note' => null,
                        'rejection_reason' => null,
                    ]);

                    return $lockedApplication->fresh();
                });
            } catch (RuntimeException $exception) {
                return response()->json([
                    'message' => 'Pengajuan sudah berubah dan tidak dapat disetujui ulang oleh Prodi.',
                ], 409);
            }

            return response()->json([
                'message' => 'Pengajuan disetujui dan diteruskan ke Kadep/Sekdep',
                'application' => $this->withRetiredAttachmentFieldsHidden(
                    $application,
                    SuratIzinPenelitianApplication::LETTER_TYPE,
                ),
            ]);
        }

        if (in_array($subRole, ['kadep', 'sekdep'], true)) {
            $approvedAt = now();
            $actorId = Auth::id();
            $letterDate = $application->tendik_approved_at
                ?? $application->submitted_at
                ?? $application->created_at
                ?? $approvedAt;
            $officialKadep = $signatoryService->officialKadepForApplication($application);
            if (!$officialKadep) {
                return response()->json([
                    'message' => 'Konfigurasi Ketua Departemen aktif belum tersedia untuk departemen mahasiswa. Mohon hubungi administrator untuk menetapkan Ketua Departemen aktif sebelum dokumen final dapat dibuat.',
                    'reason' => 'missing_official_kadep',
                ], 422);
            }

            $signatureOverrides = $this->kadepSignatureVariantOverrides($application, $officialKadep);
            if ($signatureOverrides instanceof JsonResponse) {
                return $signatureOverrides;
            }

            $parafResponse = $this->missingKaprodiParafResponse($application);
            if ($parafResponse) {
                return $parafResponse;
            }

            try {
                $previewGenerationService->generateForPhase(
                    $application,
                    LetterDocumentArtifact::PHASE_MAHASISWA_REVIEW,
                    array_merge([
                        'status' => SuratIzinPenelitianApplication::STATUS_READY_FOR_STUDENT_REVIEW,
                        'kadep_approved_at' => $approvedAt,
                        'kadep_approved_by' => $actorId,
                        'official_kadep' => $officialKadep,
                        'tanggal_surat' => $letterDate,
                    ], $signatureOverrides),
                    $actorId,
                );
            } catch (SuratIzinPenelitianPreviewGenerationException $exception) {
                report($exception);

                return response()->json([
                    'message' => 'Dokumen pratinjau review mahasiswa belum dapat dibuat. Silakan coba lagi.',
                ], 503);
            }

            try {
                $application = DB::transaction(function () use ($application, $approvedAt, $actorId) {
                    $lockedApplication = SuratIzinPenelitianApplication::whereKey($application->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $actor = Auth::user()?->fresh();
                    if (
                        !$actor
                        || !$this->academicRoutingService->isDepartmentApprover($actor)
                        || $lockedApplication->status !== SuratIzinPenelitianApplication::STATUS_APPROVED_KAPRODI
                        || !$this->academicRoutingService->canHandleDepartmentStage($actor, $lockedApplication)
                    ) {
                        throw new RuntimeException('Surat Izin Penelitian application is no longer approvable by Kadep/Sekdep.');
                    }

                    $lockedApplication->update([
                        'status' => SuratIzinPenelitianApplication::STATUS_READY_FOR_STUDENT_REVIEW,
                        'kadep_approved_at' => $approvedAt,
                        'kadep_approved_by' => $actorId,
                        'revision_note' => null,
                        'rejection_reason' => null,
                    ]);

                    return $lockedApplication->fresh();
                });
            } catch (RuntimeException $exception) {
                return response()->json([
                    'message' => 'Pengajuan sudah berubah dan tidak dapat disetujui ulang oleh Kadep/Sekdep.',
                ], 409);
            }

            return response()->json([
                'message' => 'Pengajuan disetujui dan menunggu review mahasiswa',
                'application' => $this->withRetiredAttachmentFieldsHidden(
                    $application,
                    SuratIzinPenelitianApplication::LETTER_TYPE,
                ),
            ]);
        }

        return response()->json(['message' => 'Sub-role akademik tidak dikenali.'], 403);
    }

    public function reviseByAkademik(Request $request, SuratIzinPenelitianApplication $application)
    {
        $guardResponse = $this->guardAcademicAction(
            $application,
            $this->academicRoutingService,
            SuratIzinPenelitianApplication::STATUS_APPROVED_TENDIK,
            SuratIzinPenelitianApplication::STATUS_APPROVED_KAPRODI,
            'Pengajuan tidak dapat direvisi pada tahap ini.',
            'Pengajuan tidak dapat direvisi pada tahap ini.'
        );
        if ($guardResponse) {
            return $guardResponse;
        }

        return $this->markRevision($request, $application, [
            $application->status,
        ]);
    }

    public function rejectByAkademik(Request $request, SuratIzinPenelitianApplication $application)
    {
        $guardResponse = $this->guardAcademicAction(
            $application,
            $this->academicRoutingService,
            SuratIzinPenelitianApplication::STATUS_APPROVED_TENDIK,
            SuratIzinPenelitianApplication::STATUS_APPROVED_KAPRODI,
            'Pengajuan tidak dapat ditolak pada tahap ini.',
            'Pengajuan tidak dapat ditolak pada tahap ini.'
        );
        if ($guardResponse) {
            return $guardResponse;
        }

        return $this->markRejected($request, $application, [
            $application->status,
        ]);
    }

    public function complete(
        SuratIzinPenelitianApplication $application,
        LetterDocumentArtifactService $artifactService
    ) {
        $this->documentAccessService->ensureOwner($application, Auth::user());

        if ($application->status === SuratIzinPenelitianApplication::STATUS_COMPLETED) {
            return response()->json([
                'message' => 'Pengajuan sudah selesai.',
                'application' => $this->forMahasiswaResponse($application->fresh(['mahasiswaProfile', 'assignedTendik'])),
            ]);
        }

        if (!$this->documentAccessService->canComplete($application)) {
            return response()->json([
                'message' => 'Pengajuan belum berada pada tahap review mahasiswa.',
            ], 422);
        }

        $artifactError = $this->completionArtifactError($application, $artifactService);
        if ($artifactError) {
            return $artifactError;
        }

        $completedAt = now();

        try {
            $application = DB::transaction(function () use ($application, $completedAt) {
                $lockedApplication = SuratIzinPenelitianApplication::query()
                    ->whereKey($application->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    (int) $lockedApplication->user_id !== (int) Auth::id()
                    || $lockedApplication->status !== SuratIzinPenelitianApplication::STATUS_READY_FOR_STUDENT_REVIEW
                ) {
                    throw new RuntimeException('Surat Izin Penelitian application is no longer completable.');
                }

                $lockedApplication->update([
                    'status' => SuratIzinPenelitianApplication::STATUS_COMPLETED,
                    'student_reviewed_at' => $completedAt,
                    'completed_at' => $completedAt,
                ]);

                return $lockedApplication->fresh(['mahasiswaProfile', 'assignedTendik']);
            });
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => 'Pengajuan sudah berubah dan tidak dapat diselesaikan ulang.',
            ], 409);
        }

        return response()->json([
            'message' => 'Pengajuan Surat Izin Penelitian telah diselesaikan.',
            'application' => $this->forMahasiswaResponse($application),
        ]);
    }

    private function completionArtifactError(
        SuratIzinPenelitianApplication $application,
        LetterDocumentArtifactService $artifactService
    ): ?JsonResponse {
        $artifact = $artifactService->latestArtifact(
            SuratIzinPenelitianApplication::LETTER_TYPE,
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
                'letter-document-artifacts/' . SuratIzinPenelitianApplication::LETTER_TYPE . '/',
            )
            && str_ends_with(strtolower($path), '.pdf');
    }

    /**
     * Hard-gate Tendik action endpoints to Persuratan Tendik assigned to
     * Surat Izin Penelitian. Non-Persuratan Tendik and non-Tendik roles get 403.
     */
    private function authorizeTendikAction(string $letterType): void
    {
        $user = Auth::user();
        if (!$this->assignmentService->canHandleAny($user, $letterType)) {
            abort(403, 'Tidak berwenang memproses pengajuan ini.');
        }
    }

    private function authorizeTendikDetailIfApplicable(string $letterType): void
    {
        $user = Auth::user();
        if ($user?->role !== 'tendik') {
            return;
        }

        if (!$this->assignmentService->canView($user, $letterType)) {
            abort(403, 'Tidak berwenang melihat detail pengajuan ini.');
        }
    }

    private function authorizeAcademicDetailIfApplicable(SuratIzinPenelitianApplication $application): void
    {
        if (Auth::user()?->role !== 'akademik') {
            return;
        }

        $this->authorizeAcademicDetail($application, $this->academicRoutingService);
    }

    private function getOrCreateDraftApplication(?string $jenis = null): SuratIzinPenelitianApplication
    {
        $user = Auth::user();
        $profile = $user->mahasiswaProfile ?? $user->mahasiswaProfile()->create([]);

        $editableApplication = $this->findEditableApplication((int) $user->id, $jenis);

        if ($editableApplication) {
            return $editableApplication;
        }

        return SuratIzinPenelitianApplication::firstOrCreate(
            [
                'user_id' => $user->id,
                'status' => SuratIzinPenelitianApplication::STATUS_DRAFT,
            ],
            [
                'mahasiswa_profile_id' => $profile->id,
                'jenis_pengajuan' => $jenis ?? SuratIzinPenelitianApplication::JENIS_INDIVIDU,
            ]
        );
    }

    /**
     * The applicant's editable (draft / revision) letter, same rules as Surat
     * Pengantar Magang: with a jenis, Individu and Kelompok are kept apart; a
     * plain draft of the other type follows the student's choice, a revision
     * never switches type. Without a jenis: the latest editable letter.
     */
    private function findEditableApplication(int $userId, ?string $jenis): ?SuratIzinPenelitianApplication
    {
        $editable = fn () => SuratIzinPenelitianApplication::where('user_id', $userId)
            ->whereIn('status', [
                SuratIzinPenelitianApplication::STATUS_DRAFT,
                SuratIzinPenelitianApplication::STATUS_REVISION,
            ]);

        if ($jenis === null) {
            return $editable()->latest()->first();
        }

        return $editable()->where('jenis_pengajuan', $jenis)->latest()->first()
            ?? SuratIzinPenelitianApplication::where('user_id', $userId)
                ->where('status', SuratIzinPenelitianApplication::STATUS_DRAFT)
                ->latest()
                ->first();
    }

    private function requestedJenis(mixed $jenis): ?string
    {
        return is_string($jenis) && in_array($jenis, SuratIzinPenelitianApplication::JENIS_PENGAJUAN, true)
            ? $jenis
            : null;
    }

    /**
     * Reads jenis_pengajuan / anggota_kelompok / ethical_clearance from a
     * draft save. Older clients that do not send jenis_pengajuan leave these
     * columns untouched.
     *
     * @return array<string, mixed>|JsonResponse
     */
    private function groupDataFromRequest(Request $request): array|JsonResponse
    {
        if (!$request->has('jenis_pengajuan')) {
            return [];
        }

        $jenis = $this->requestedJenis($request->input('jenis_pengajuan'));
        if ($jenis === null) {
            return response()->json([
                'errors' => ['jenis_pengajuan' => ['Jenis pengajuan harus individu atau kelompok.']],
            ], 422);
        }

        if ($jenis === SuratIzinPenelitianApplication::JENIS_INDIVIDU) {
            return [
                'jenis_pengajuan' => $jenis,
                'anggota_kelompok' => null,
                'ethical_clearance' => false,
            ];
        }

        $entries = $request->input('anggota_kelompok');
        if (is_string($entries) && trim($entries) !== '') {
            $entries = json_decode($entries, true) ?? false;
        }

        $resolved = $this->groupMemberService->resolve($entries, Auth::user(), false);
        if ($resolved['errors'] !== []) {
            return response()->json(['errors' => ['anggota_kelompok' => $resolved['errors']]], 422);
        }

        return [
            'jenis_pengajuan' => $jenis,
            'anggota_kelompok' => $resolved['members'],
            'ethical_clearance' => $request->boolean('ethical_clearance'),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function applicationRules(array $data): array
    {
        return $this->letterFieldRules($data, 'nullable');
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function submissionRules(array $data): array
    {
        return $this->letterFieldRules($data, 'required');
    }

    /**
     * Draft saves accept partial data ('nullable'); submission requires every
     * field ('required'). Max lengths keep the letter on one page.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function letterFieldRules(array $data, string $presence): array
    {
        $rules = ['ethical_clearance' => ['nullable', 'boolean']];
        $isKelompok = ($data['jenis_pengajuan'] ?? null) === SuratIzinPenelitianApplication::JENIS_KELOMPOK;
        foreach (SuratIzinPenelitianApplication::FIELD_MAX_LENGTHS as $field => $max) {
            $optional = $isKelompok && in_array($field, SuratIzinPenelitianApplication::INDIVIDU_ONLY_FIELDS, true);
            $rules[$field] = [$optional ? 'nullable' : $presence, 'string', 'max:' . $max];
        }

        $tglSelesaiRules = [$presence, 'date'];
        if (!empty($data['tgl_mulai']) && !empty($data['tgl_selesai'])) {
            $tglSelesaiRules[] = 'after_or_equal:tgl_mulai';
        }

        $rules['tgl_mulai'] = [$presence, 'date'];
        $rules['tgl_selesai'] = $tglSelesaiRules;

        return $rules;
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
                $validator->errors()->add(
                    $attribute,
                    'The ' . str_replace('_', ' ', $attribute) . ' field is required.',
                );
            }
        });
    }

    private function markRevision(Request $request, SuratIzinPenelitianApplication $application, array $allowedStatuses)
    {
        $validator = Validator::make($request->all(), [
            'note' => 'required|string|max:2000',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        if (!in_array($application->status, $allowedStatuses, true)) {
            return response()->json(['message' => 'Pengajuan tidak dapat direvisi pada tahap ini.'], 422);
        }

        $application->update([
            'status' => SuratIzinPenelitianApplication::STATUS_REVISION,
            'revision_note' => $request->note,
            'rejection_reason' => null,
            'revised_at' => now(),
            'revised_by' => Auth::id(),
            'assigned_to' => Auth::user()?->role === 'tendik' ? Auth::id() : ($application->assigned_to ?: Auth::id()),
        ]);

        return response()->json([
            'message' => 'Permintaan revisi berhasil dikirim',
            'application' => $this->withRetiredAttachmentFieldsHidden(
                $application->fresh(),
                SuratIzinPenelitianApplication::LETTER_TYPE,
            ),
        ]);
    }

    private function markRejected(Request $request, SuratIzinPenelitianApplication $application, array $allowedStatuses)
    {
        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|max:2000',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        if (!in_array($application->status, $allowedStatuses, true)) {
            return response()->json(['message' => 'Pengajuan tidak dapat ditolak pada tahap ini.'], 422);
        }

        $application->update([
            'status' => SuratIzinPenelitianApplication::STATUS_REJECTED,
            'rejection_reason' => $request->reason,
            'revision_note' => null,
            'rejected_at' => now(),
            'rejected_by' => Auth::id(),
            'assigned_to' => Auth::user()?->role === 'tendik' ? Auth::id() : ($application->assigned_to ?: Auth::id()),
        ]);

        return response()->json([
            'message' => 'Pengajuan berhasil ditolak',
            'application' => $this->withRetiredAttachmentFieldsHidden(
                $application->fresh(),
                SuratIzinPenelitianApplication::LETTER_TYPE,
            ),
        ]);
    }

    private function forMahasiswaResponse(SuratIzinPenelitianApplication $application): SuratIzinPenelitianApplication
    {
        // Non-persisted compatibility attribute: no public generated-path
        // column; the FE reads the private generated-preview endpoint instead.
        $application->setAttribute('generated_pdf_path', null);

        return $this->withSupportingDocumentMetadata(
            $application,
            SuratIzinPenelitianApplication::LETTER_TYPE,
            $this->attachmentMetadataService,
            $this->retentionSummaryService,
        );
    }
}
