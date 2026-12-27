<?php

namespace App\Services;

use App\Models\SuratPengantarPraktikIndustriApplication;
use App\Models\User;

class SuratPengantarPraktikIndustriService
{
    public function __construct(private LetterAssignmentService $assignmentService)
    {
    }

    /**
     * Assign the application to an active Tendik Persuratan responsible for praktik industri letters.
     */
    public function assignApplication(SuratPengantarPraktikIndustriApplication $application): ?User
    {
        return $this->assignmentService->assignToEligibleTendik(
            $application,
            SuratPengantarPraktikIndustriApplication::LETTER_TYPE,
        );
    }
}
