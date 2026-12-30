<?php

namespace App\Enums;

use App\Support\OrgType;
use App\Support\Settings;

enum StaffRole: string
{
    case SuperAdmin = 'super_admin';
    case ExamOfficer = 'exam_officer';
    case Author = 'question_author';
    case Reviewer = 'reviewer';
    case Invigilator = 'invigilator';
    case Committee = 'committee';

    /** The icon for each area, by its route name: shared by the side menu and the dashboard. */
    public const ICONS = [
        'staff.dashboard' => 'grid', 'officer.exams.index' => 'exams', 'officer.categories.index' => 'layers',
        'officer.applicants.index' => 'user-plus', 'officer.intakes.index' => 'calendar', 'bank.questions.index' => 'help',
        'bank.import.create' => 'help', 'bank.topics.index' => 'hash', 'officer.practice.index' => 'play', 'officer.prep.tests.index' => 'layers',
        'invigilator.sittings.index' => 'user-check', 'results.index' => 'chart', 'admin.staff.index' => 'users',
        'audit.index' => 'history', 'admin.settings.edit' => 'sliders', 'admin.branding.edit' => 'image', 'appeals.index' => 'chat',
    ];

    /**
     * The roles to offer for someone: those that can be given now, plus those they already have, so editing
     * a committee member's account while the committee is switched off keeps their role as it is.
     *
     * @return list<self>
     */
    public static function choicesFor(?string ...$currentRoles): array
    {
        return array_values(array_filter(self::cases(), fn (self $role) => $role->isAvailable() || in_array($role->value, $currentRoles, true)));
    }

    /** Whether the role can be given now: a committee account opens nothing while the committee is switched off. */
    public function isAvailable(): bool
    {
        return match ($this) {
            self::Committee => Settings::on('features.committee'),
            default => true,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Super admin',
            self::ExamOfficer => 'Exam officer',
            self::Author => 'Question author',
            self::Reviewer => 'Reviewer',
            self::Invigilator => 'Invigilator',
            self::Committee => 'Committee',
        };
    }

    /** @return list<StaffRight> what the role lets someone do, before any right is given to them or taken away */
    public function rights(): array
    {
        return match ($this) {
            self::SuperAdmin => StaffRight::cases(),
            self::ExamOfficer => array_values(array_filter(StaffRight::cases(), fn (StaffRight $right) => $right !== StaffRight::ViewAudit)),
            self::Author => [StaffRight::WriteQuestions],
            self::Reviewer => [StaffRight::ReviewQuestions],
            self::Invigilator => [StaffRight::RunSittings],
            self::Committee => [StaffRight::ViewResults, StaffRight::ViewAudit],
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Manages staff accounts and everything else.',
            self::ExamOfficer => 'Sets up exams, '.OrgType::people().', sittings, papers and results.',
            self::Author => 'Writes and imports questions (sees only their own).',
            self::Reviewer => 'Approves or returns questions.',
            self::Invigilator => 'Checks '.OrgType::people().' in, admits them and unlocks accounts.',
            self::Committee => 'Reads results, exports and prints them.',
        };
    }

    /**
     * Work areas for this role: [title, description, route name or null if not built yet]. StaffMenu leaves
     * out the ones the person cannot open.
     */
    public function workAreas(): array
    {
        return match ($this) {
            self::SuperAdmin => [
                ['Exams and categories', 'Set up exams, sections, timers and categories.', 'officer.exams.index'],
                ['Question bank', 'Browse, review and manage all questions.', 'bank.questions.index'],
                ['Topics', 'Topics that questions are filed under.', 'bank.topics.index'],
                ['Practice exam', 'The short practice anyone can try before exam day, and its questions.', 'officer.practice.index'],
                ['Practice tests', 'Tests from the practice bank, and the access codes you sell for them.', 'officer.prep.tests.index'],
                ['Results', 'Rankings, release and reports for every exam.', 'results.index'],
                ['Remarks', 'Requests from '.OrgType::people().' to have a result checked, and what was decided.', 'appeals.index'],
                ['Staff accounts and roles', 'Create staff accounts, assign roles, reset passwords, deactivate accounts.', 'admin.staff.index'],
                ['System settings', 'Check-in, PIN, clock and password rules for the whole system.', 'admin.settings.edit'],
                ['Branding', 'Your name, colour and logo, and the signature and seal on printed results.', 'admin.branding.edit'],
                ['Audit log', 'Who changed what, and when. Read-only.', 'audit.index'],
            ],
            self::ExamOfficer => [
                ['Exams and sections', 'Set up exams, sections, timers and the pass mark.', 'officer.exams.index'],
                ['Exam categories', 'Groups of '.OrgType::people().' who sit the same exams.', 'officer.categories.index'],
                ['Question bank', 'Browse, review and manage questions.', 'bank.questions.index'],
                ['Topics', 'Topics that questions are filed under.', 'bank.topics.index'],
                ['Practice exam', 'The short practice anyone can try before exam day, and its questions.', 'officer.practice.index'],
                ['Practice tests', 'Tests from the practice bank, and the access codes you sell for them.', 'officer.prep.tests.index'],
                ['Intern registration', 'Open and close intake windows, and review and approve intern applications.', 'officer.applicants.index'],
                ['Eligible lists', 'Open an exam, then '.ucfirst(OrgType::people()).': import the list from admin staff and get it approved.', 'officer.exams.index'],
                ['Sittings and seats', 'Open an exam, then Sittings: schedule sittings and assign '.OrgType::people().' to seats.', 'officer.exams.index'],
                ['Exam-day check-in', 'Check '.OrgType::people().' in, give out PINs, admit them and unlock accounts.', 'invigilator.sittings.index'],
                ['Results', 'Rankings, shortlists, release and reports for every exam.', 'results.index'],
                ['Remarks', 'Check a result when '.OrgType::aPerson().' asks, and record the decision.', 'appeals.index'],
            ],
            self::Author => [
                ['My questions', 'Write questions and send them for review.', 'bank.questions.index'],
                ['Import questions', 'Bring in questions from a CSV file.', 'bank.import.create'],
            ],
            self::Reviewer => [
                ['Questions to review', 'Approve or return questions written by authors.', 'bank.questions.index'],
                ['Papers to approve', 'Check a paper before it is frozen.', null],
            ],
            self::Invigilator => [
                ['Today’s sittings', 'The sittings happening today and in the coming week.', 'invigilator.sittings.index'],
                ['Check-in and admit', 'Confirm identity, give out PINs and admit '.OrgType::people().'.', 'invigilator.sittings.index'],
                ['Unlock accounts', 'Unlock '.OrgType::aPerson().' after too many wrong PINs.', 'invigilator.sittings.index'],
            ],
            self::Committee => [
                ['Results and rankings', 'Section scores, totals and ranks per exam.', 'results.index'],
                ['Reports', 'Export ranked results to Excel (CSV) or print them.', 'results.index'],
                ['Remarks', 'See requests to check a result and how they were decided. Read-only.', 'appeals.index'],
                ['Audit log', 'Who did what, and when. Read-only.', 'audit.index'],
            ],
        };
    }
}
