<?php

namespace App\Support;

use App\Enums\AddOn;
use App\Enums\StaffRight;
use App\Enums\StaffRole;
use App\Models\User;
use Illuminate\Support\Str;

/** The areas a member of staff is shown, in the side menu and on the dashboard: only what they can open. */
class StaffMenu
{
    /** Every area in the side menu, in order: label, route name, route pattern for the active highlight. */
    private const LINKS = [
        ['Dashboard', 'staff.dashboard', 'staff.dashboard'],
        ['Exams', 'officer.exams.index', 'officer.exams.*'],
        ['Categories', 'officer.categories.index', 'officer.categories.*'],
        ['Interns', 'officer.applicants.index', 'officer.applicants.*'],
        ['Intake', 'officer.intakes.index', 'officer.intakes.*'],
        ['Questions', 'bank.questions.index', 'bank.questions.*'],
        ['Topics', 'bank.topics.index', 'bank.topics.*'],
        ['Practice exam', 'officer.practice.index', 'officer.practice.*'],
        ['Practice tests', 'officer.prep.tests.index', 'officer.prep.*'],
        ['Check-in', 'invigilator.sittings.index', 'invigilator.*'],
        ['Results', 'results.index', 'results.*'],
        ['Remarks', 'appeals.index', 'appeals.*'],
        ['Staff', 'admin.staff.index', 'admin.staff.*'],
        ['Settings', 'admin.settings.edit', 'admin.settings.*'],
        ['Branding', 'admin.branding.edit', 'admin.branding.*'],
        ['Audit log', 'audit.index', 'audit.*'],
    ];

    /** @return list<array{0: string, 1: string, 2: string}> */
    public static function links(User $user): array
    {
        return array_values(array_filter(self::LINKS, fn (array $link) => self::shows($user, $link[1])));
    }

    /**
     * The dashboard's cards: those of each role the person has, less rights taken away, then one for each
     * right given to them that no role covers.
     *
     * @return list<array{0: string, 1: string, 2: ?string}>
     */
    public static function areas(User $user): array
    {
        $areas = [];

        foreach ($user->staffRoles() as $role) {
            $covered = array_filter(array_column($areas, 2));
            foreach ($role->workAreas() as $area) {
                if (! in_array($area[2], $covered, true) && self::shows($user, $area[2])) {
                    $areas[] = $area;
                }
            }
        }

        foreach ($user->rights() as $right) {
            $area = $right->area();
            if (! in_array($area[2], array_column($areas, 2), true) && self::shows($user, $area[2])) {
                $areas[] = $area;
            }
        }

        return $areas;
    }

    /** Whether an area belongs in the person's menu. Pages check access themselves, through EnsureStaffRight. */
    private static function shows(User $user, ?string $route): bool
    {
        $has = fn (StaffRight ...$rights) => $user->hasAnyRight(...$rights);

        return match (true) {
            $route === null => $has(StaffRight::ReviewQuestions),
            $route === 'staff.dashboard' => true,
            Str::startsWith($route, ['officer.applicants.', 'officer.intakes.']) => $has(StaffRight::ManageApplicants),
            Str::startsWith($route, 'officer.practice.') => $has(StaffRight::ManagePractice),
            Str::startsWith($route, 'officer.prep.') => AddOns::has(AddOn::PracticeTests) && $has(StaffRight::ManagePractice),
            Str::startsWith($route, 'officer.') => $has(StaffRight::ManageExams),
            Str::startsWith($route, 'bank.topics.') => $has(StaffRight::ManageQuestions),
            Str::startsWith($route, 'bank.import.') => $has(StaffRight::WriteQuestions),
            Str::startsWith($route, 'bank.') => $has(StaffRight::WriteQuestions, StaffRight::ReviewQuestions),
            Str::startsWith($route, 'invigilator.') => $has(StaffRight::RunSittings),
            Str::startsWith($route, ['results.', 'appeals.']) => $has(StaffRight::ViewResults),
            Str::startsWith($route, 'audit.') => $has(StaffRight::ViewAudit),
            Str::startsWith($route, 'admin.') => $user->hasStaffRole(StaffRole::SuperAdmin),
            default => false,
        };
    }
}
