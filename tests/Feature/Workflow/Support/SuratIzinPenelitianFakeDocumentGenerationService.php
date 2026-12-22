<?php

namespace Tests\Feature\Workflow\Support;

use App\Models\SuratIzinPenelitianApplication;
use App\Services\SuratIzinPenelitianDocumentGenerationService;
use Illuminate\Support\Facades\Storage;

/**
 * Writes a private fake DOCX without the template engine, so the real
 * SuratIzinPenelitianPreviewGenerationService produces READY artifacts on the
 * faked local disk (PDF via SuratTugasFakeDocumentConverter).
 */
class SuratIzinPenelitianFakeDocumentGenerationService extends SuratIzinPenelitianDocumentGenerationService
{
    public int $calls = 0;

    public function __construct()
    {
    }

    public function generateDocumentForPhase(
        SuratIzinPenelitianApplication $application,
        string $phase,
        array $overrides = [],
    ): string {
        $this->calls++;

        $path = 'letter-document-artifacts/'
            . SuratIzinPenelitianApplication::LETTER_TYPE
            . '/'
            . $application->getKey()
            . '/'
            . $phase
            . '/source_fake_'
            . $this->calls
            . '.docx';
        Storage::disk('local')->put($path, 'fake surat izin penelitian docx');

        return $path;
    }
}
