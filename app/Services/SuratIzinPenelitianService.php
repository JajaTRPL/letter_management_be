<?php

namespace App\Services;

use App\Models\SuratIzinPenelitianApplication;
use App\Models\User;

class SuratIzinPenelitianService
{
    public function __construct(private LetterAssignmentService $assignmentService)
    {
    }

    /**
     * Assign the application to an active Tendik Persuratan responsible for
     * Surat Izin Penelitian letters, via the shared canonical assignment algorithm.
     */
    public function assignApplication(SuratIzinPenelitianApplication $application): ?User
    {
        return $this->assignmentService->assignToEligibleTendik(
            $application,
            SuratIzinPenelitianApplication::LETTER_TYPE,
        );
    }
}
