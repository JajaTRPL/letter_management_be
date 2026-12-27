<?php

namespace App\Http\Controllers;

use App\Models\SuratPengantarPraktikIndustriApplication;
use App\Services\LetterDocumentAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SuratPengantarPraktikIndustriFinalDownloadController extends Controller
{
    public function __invoke(
        Request $request,
        SuratPengantarPraktikIndustriApplication $application,
        LetterDocumentAccessService $documentAccess,
    ): BinaryFileResponse|JsonResponse {
        $decision = $documentAccess->finalDownload(
            $application,
            $request->user(),
            SuratPengantarPraktikIndustriApplication::LETTER_TYPE,
        );

        if (!$decision->allowedToDownload() || $decision->absolutePath() === null) {
            return $this->error($decision->message(), $decision->reason(), $decision->status());
        }

        $response = response()->download(
            $decision->absolutePath(),
            $this->filename($application),
            [
                'Content-Type' => 'application/pdf',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );

        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private function error(string $message, string $reason, int $status): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'reason' => $reason,
        ], $status);
    }

    private function filename(SuratPengantarPraktikIndustriApplication $application): string
    {
        return 'surat-pengantar-praktik-industri-' . $application->id . '.pdf';
    }
}
