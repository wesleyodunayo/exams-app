<?php

namespace App\Policies;

use App\Enums\StaffRight;
use App\Models\Question;
use App\Models\User;

class QuestionPolicy
{
    /** People who write questions can only act on their own; those who manage the bank can act on any. */
    private function ownsOrManages(User $user, Question $question): bool
    {
        return $question->created_by === $user->id || $user->hasRight(StaffRight::ManageQuestions);
    }

    public function viewAny(User $user): bool
    {
        return $user->hasAnyRight(StaffRight::WriteQuestions, StaffRight::ReviewQuestions);
    }

    public function view(User $user, Question $question): bool
    {
        return $this->viewAny($user) && ($question->created_by === $user->id || $user->seesAllQuestions());
    }

    public function create(User $user): bool
    {
        return $user->hasRight(StaffRight::WriteQuestions);
    }

    public function update(User $user, Question $question): bool
    {
        return $question->status === 'draft' && $this->create($user) && $this->ownsOrManages($user, $question);
    }

    public function delete(User $user, Question $question): bool
    {
        return in_array($question->status, ['draft', 'in_review'], true)
            && ($user->seesAllQuestions() || $this->update($user, $question));
    }

    public function submit(User $user, Question $question): bool
    {
        return $this->update($user, $question);
    }

    /** The author can take a question back out of review. */
    public function withdraw(User $user, Question $question): bool
    {
        return $question->status === 'in_review' && $this->create($user) && $this->ownsOrManages($user, $question);
    }

    /** Approve or return. Never the person who wrote it, unless a super admin chooses to approve their own. */
    public function review(User $user, Question $question): bool
    {
        return $question->status === 'in_review'
            && $user->hasRight(StaffRight::ReviewQuestions)
            && ($question->created_by !== $user->id || $user->mayApproveOwnWork());
    }

    public function retire(User $user, Question $question): bool
    {
        return $question->status === 'approved' && $user->hasRight(StaffRight::ManageQuestions);
    }

    /** An approved question is never edited in place. Changes go into a new version. */
    public function newVersion(User $user, Question $question): bool
    {
        return $question->status === 'approved'
            && ! $question->nextVersion()->exists()
            && $this->create($user)
            && $this->ownsOrManages($user, $question);
    }
}
