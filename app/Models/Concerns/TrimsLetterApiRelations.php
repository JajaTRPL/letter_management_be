<?php

namespace App\Models\Concerns;

use App\Models\MahasiswaProfile;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Keeps letter application JSON responses to what the viewer actually needs.
 *
 * Detail endpoints eager-load people relations (the student, the assigned
 * Tendik, approvers, reviser/rejector) and used to serialise them whole, so a
 * student could read staff e-mail/NIP and reviewers received the student's
 * home address and private file paths. Trimming happens here, at
 * serialisation time, so every response that returns a letter model is
 * covered without touching each controller.
 *
 * Only array/JSON visibility changes: attribute access ($user->email,
 * $profile->no_hp) in PHP code is unaffected, and the application's own
 * columns are never hidden.
 */
trait TrimsLetterApiRelations
{
    /** Staff relations collapse to these fields; the frontend reads names only. */
    private const STAFF_VISIBLE_FIELDS = ['id', 'name'];

    /** Student account fields a reviewer never needs. */
    private const STUDENT_USER_HIDDEN_FOR_REVIEWERS = [
        'assigned_tasks',
        'sub_role',
        'role_level',
        'tendik_role',
        'laboratory_id',
        'signature_path',
        'photo_path',
        'avatar_url',
        'nip',
        'akademik_label',
        'status',
    ];

    /**
     * Student profile fields a reviewer never needs. Phone, birth data and
     * NIM stay: the review pages display them.
     */
    private const STUDENT_PROFILE_HIDDEN_FOR_REVIEWERS = [
        'alamat_asal',
        'alamat_domisili',
        'pas_foto_path',
        'tanda_tangan_path',
        'import_batch_id',
        'data_source',
        'keluarga',
    ];

    public function toArray()
    {
        $this->trimLoadedRelationsForApi();

        return parent::toArray();
    }

    private function trimLoadedRelationsForApi(): void
    {
        $viewer = Auth::user();
        $viewerIsOwner = $viewer !== null
            && (int) $viewer->getKey() === (int) $this->getAttribute('user_id');

        foreach ($this->getRelations() as $name => $related) {
            if ($name === 'user') {
                if (!$viewerIsOwner && $related instanceof User) {
                    $this->trimStudentUserForReviewer($related);
                }
                continue;
            }

            if ($name === 'mahasiswaProfile') {
                if (!$viewerIsOwner && $related instanceof MahasiswaProfile) {
                    $this->trimStudentProfileForReviewer($related);
                }
                continue;
            }

            // Every other User relation on a letter is a staff actor
            // (assignedTendik, *Approver, reviser, rejector, ...).
            if ($related instanceof User) {
                $related->setVisible(self::STAFF_VISIBLE_FIELDS);
            }
        }
    }

    private function trimStudentUserForReviewer(User $user, bool $descend = true): void
    {
        $user->makeHidden(self::STUDENT_USER_HIDDEN_FOR_REVIEWERS);

        $profile = $user->relationLoaded('mahasiswaProfile') ? $user->getRelation('mahasiswaProfile') : null;
        if ($descend && $profile instanceof MahasiswaProfile) {
            $this->trimStudentProfileForReviewer($profile, false);
        }
    }

    private function trimStudentProfileForReviewer(MahasiswaProfile $profile, bool $descend = true): void
    {
        $profile->makeHidden(self::STUDENT_PROFILE_HIDDEN_FOR_REVIEWERS);

        $user = $profile->relationLoaded('user') ? $profile->getRelation('user') : null;
        if ($descend && $user instanceof User) {
            $this->trimStudentUserForReviewer($user, false);
        }
    }
}
