<?php

namespace App\Observers;

use App\Services\LetterSupersededArtifactPruner;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * After a letter application's status change is committed, drop the generated
 * intermediate letters it no longer needs (see LetterSupersededArtifactPruner).
 *
 * Runs after commit: artifacts are generated before the status transaction, so
 * if that transaction rolls back the application stays on its old phase and
 * its old file must still be there. Failures are reported, never rethrown, so
 * cleanup can never break a workflow action that already succeeded.
 */
class LetterSupersededArtifactObserver implements ShouldHandleEventsAfterCommit
{
    public function __construct(private LetterSupersededArtifactPruner $pruner)
    {
    }

    public function updated(Model $application): void
    {
        if (!$application->wasChanged('status')) {
            return;
        }

        try {
            $this->pruner->pruneFor($application);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
