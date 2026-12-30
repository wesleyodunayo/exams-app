<?php

namespace App\Enums;

use App\Support\AddOns;
use App\Support\OrgType;
use App\Support\Settings;

/**
 * One thing a member of staff may do. Roles bring rights with them, and a super admin can give any person
 * a right or take one away (User::rights()). Staff accounts, settings and branding are not here:
 * they stay with the super admin role, so nobody can give themselves more.
 */
enum StaffRight: string
{
    case ManageExams = 'exams.manage';
    case RunSittings = 'sittings.run';
    case WriteQuestions = 'questions.write';
    case ReviewQuestions = 'questions.review';
    case ManageQuestions = 'questions.manage';
    case ManagePractice = 'practice.manage';
    case ManageApplicants = 'applicants.manage';
    case ViewResults = 'results.view';
    case ManageResults = 'results.manage';
    case DeductMarks = 'results.deduct';
    case DecideRemarks = 'remarks.decide';
    case ViewAudit = 'audit.view';

    /** @return list<self> the rights this organisation uses */
    public static function available(): array
    {
        return array_values(array_filter(self::cases(), fn (self $right) => $right->isAvailable()));
    }

    public function isAvailable(): bool
    {
        return match ($this) {
            self::ManageApplicants => Settings::on('features.applicant_portal'),
            default => true,
        };
    }

    /** The right this one is no use without: given with it, and lost with it. */
    public function needs(): ?self
    {
        return match ($this) {
            self::ManageResults, self::DeductMarks, self::DecideRemarks => self::ViewResults,
            self::ManageQuestions => self::WriteQuestions,
            default => null,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::ManageExams => 'Set up exams',
            self::RunSittings => 'Check in and run sittings',
            self::WriteQuestions => 'Write questions',
            self::ReviewQuestions => 'Review questions',
            self::ManageQuestions => 'Manage the question bank',
            self::ManagePractice => 'Manage the practice exam',
            self::ManageApplicants => 'Review intern applications',
            self::ViewResults => 'See results',
            self::ManageResults => 'Manage results',
            self::DeductMarks => 'Take marks off',
            self::DecideRemarks => 'Decide remarks',
            self::ViewAudit => 'See the audit log',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::ManageExams => 'Exams, categories, papers, '.OrgType::people().' and sittings, including approving them.',
            self::RunSittings => 'Check '.OrgType::people().' in, give out PINs, admit them, unlock accounts and use the live view.',
            self::WriteQuestions => 'Write and import questions, and send them for review. Sees only their own.',
            self::ReviewQuestions => 'See every question, and approve or return them.',
            self::ManageQuestions => 'Change, retire and make new versions of anyone\'s questions, and manage topics.',
            self::ManagePractice => AddOns::has(AddOn::PracticeTests) ? 'Practice questions, practice tests and their access codes.' : 'The practice questions anyone can try.',
            self::ManageApplicants => 'Intake windows, and approving or returning applications.',
            self::ViewResults => 'See, export and print results, and read remarks.',
            self::ManageResults => 'Release and withdraw results, correct answer keys, waive penalties and give marks back.',
            self::DeductMarks => 'Take marks off any result, with a reason.',
            self::DecideRemarks => 'Log, check and decide requests to check a result.',
            self::ViewAudit => 'See who did what, and when.',
        };
    }

    /** @return array{0: string, 1: string, 2: string} its place on the dashboard of someone given it: title, description, route name */
    public function area(): array
    {
        return [$this->label(), $this->description(), match ($this) {
            self::ManageExams => 'officer.exams.index',
            self::RunSittings => 'invigilator.sittings.index',
            self::WriteQuestions, self::ReviewQuestions => 'bank.questions.index',
            self::ManageQuestions => 'bank.topics.index',
            self::ManagePractice => 'officer.practice.index',
            self::ManageApplicants => 'officer.applicants.index',
            self::ViewResults, self::ManageResults, self::DeductMarks => 'results.index',
            self::DecideRemarks => 'appeals.index',
            self::ViewAudit => 'audit.index',
        }];
    }
}
