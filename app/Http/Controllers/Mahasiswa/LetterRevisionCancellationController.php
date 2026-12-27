<?php

namespace App\Http\Controllers\Mahasiswa;

use App\Http\Controllers\Controller;
use App\Models\ProsesLuarNegeriApplication;
use App\Models\ScholarshipApplication;
use App\Models\SuratKeteranganAktifApplication;
use App\Models\SuratPengantarMagangApplication;
use App\Models\SuratTugasApplication;
use App\Models\SuratIzinPenelitianApplication;
use App\Models\SuratPengantarPraktikIndustriApplication;
use App\Services\LetterDocumentAccessService;
use App\Support\LetterWorkflowStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The student chooses NOT to continue a revision: the letter becomes
 * Cancelled (terminal). It stays in every history list, while its generated
 * letters and uploaded supporting documents are removed after commit by
 * LetterSupersededArtifactObserver, with the same guards as a rejection. The
 * student can then file the same letter type again from scratch.
 *
 * Only the owner, and only while the letter is in Revision.
 */
class LetterRevisionCancellationController extends Controller
{
    /** @var array<string, class-string<Model>> */
    private const MODELS = [
        SuratPengantarMagangApplication::LETTER_TYPE => SuratPengantarMagangApplication::class,
        SuratTugasApplication::LETTER_TYPE => SuratTugasApplication::class,
        SuratIzinPenelitianApplication::LETTER_TYPE => SuratIzinPenelitianApplication::class,
        SuratPengantarPraktikIndustriApplication::LETTER_TYPE => SuratPengantarPraktikIndustriApplication::class,
        SuratKeteranganAktifApplication::LETTER_TYPE => SuratKeteranganAktifApplication::class,
        ProsesLuarNegeriApplication::LETTER_TYPE => ProsesLuarNegeriApplication::class,
        ScholarshipApplication::LETTER_TYPE => ScholarshipApplication::class,
    ];

    public function __construct(private LetterDocumentAccessService $documentAccessService)
    {
    }

    public function __invoke(string $letterType, string $application): JsonResponse
    {
        $modelClass = self::MODELS[$letterType] ?? null;
        abort_if($modelClass === null || !ctype_digit($application), 404);

        $user = Auth::user();

        $cancelled = DB::transaction(function () use ($modelClass, $application, $user): ?Model {
            /** @var Model|null $locked */
            $locked = $modelClass::query()->whereKey((int) $application)->lockForUpdate()->first();
            abort_if($locked === null, 404);
            $this->documentAccessService->ensureOwner($locked, $user);

            if ($locked->getAttribute('status') !== LetterWorkflowStatus::REVISION) {
                return null;
            }

            $locked->forceFill(['status' => LetterWorkflowStatus::CANCELLED])->save();

            return $locked;
        });

        if ($cancelled === null) {
            return response()->json([
                'message' => 'Pengajuan ini tidak sedang dalam status revisi, sehingga tidak dapat dibatalkan.',
            ], 409);
        }

        return response()->json([
            'message' => 'Pengajuan dibatalkan. Surat dan dokumen pendukungnya telah dihapus. Anda dapat mengajukan surat yang sama kembali.',
            'application' => [
                'id' => $cancelled->getKey(),
                'letter_type' => $letterType,
                'status' => $cancelled->getAttribute('status'),
            ],
        ]);
    }
}
