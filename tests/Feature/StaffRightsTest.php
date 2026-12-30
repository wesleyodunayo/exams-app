<?php

use App\Enums\StaffRight;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\ExamCategory;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use App\Support\Settings;
use App\Support\StaffMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/* A person's roles, and the rights a super admin gives them or takes away. Taking marks off is in ScoreDeductionsTest. */

/** @param  array<string, mixed>  $access  extra_roles, given_rights, taken_rights */
function staffWith(string $role, array $access = []): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false] + $access)->save();

    return $user->fresh();
}

/** What the staff form sends for a person as they are, with some of it changed. */
function staffForm(User $user, array $changes = []): array
{
    return $changes + ['name' => $user->name, 'email' => $user->email, 'role' => $user->role, 'file_number' => '', 'is_active' => 1];
}

it('opens what each role opened before', function (string $role, array $opens, array $closed) {
    app(Settings::class)->save(['features.committee' => 1], null);
    $this->actingAs(staffWith($role));

    foreach ($opens as $route) {
        $this->get(route($route))->assertOk();
    }
    foreach ($closed as $route) {
        $this->get(route($route))->assertForbidden();
    }
})->with([
    'super admin' => ['super_admin', ['officer.exams.index', 'bank.topics.index', 'invigilator.sittings.index', 'results.index', 'appeals.index', 'audit.index', 'admin.staff.index'], []],
    'exam officer' => ['exam_officer', ['officer.exams.index', 'officer.practice.index', 'bank.topics.index', 'invigilator.sittings.index', 'results.index', 'appeals.index'], ['audit.index', 'admin.staff.index', 'admin.settings.edit']],
    'question author' => ['question_author', ['bank.questions.index', 'bank.import.create'], ['bank.topics.index', 'officer.exams.index', 'results.index', 'invigilator.sittings.index', 'audit.index']],
    'reviewer' => ['reviewer', ['bank.questions.index'], ['bank.questions.create', 'bank.topics.index', 'officer.exams.index', 'results.index']],
    'invigilator' => ['invigilator', ['invigilator.sittings.index'], ['bank.questions.index', 'officer.exams.index', 'results.index', 'admin.staff.index']],
    'committee' => ['committee', ['results.index', 'appeals.index', 'audit.index'], ['officer.exams.index', 'bank.questions.index', 'invigilator.sittings.index']],
]);

it('opens what every one of a person\'s roles opens', function () {
    $user = staffWith('invigilator', ['extra_roles' => ['question_author']]);

    $this->actingAs($user)->get(route('staff.dashboard'))->assertOk()->assertSee('Invigilator, Question author');
    $this->get(route('invigilator.sittings.index'))->assertOk();
    $this->get(route('bank.questions.create'))->assertOk();
    $this->get(route('results.index'))->assertForbidden();

    expect(array_column(StaffMenu::links($user), 0))->toBe(['Dashboard', 'Questions', 'Check-in']);
});

it('opens a page to someone given the right, with the right it needs, and closes it when taken away', function () {
    $given = staffWith('invigilator', ['given_rights' => ['remarks.decide']]);
    $this->actingAs($given)->get(route('appeals.index'))->assertOk();
    $this->get(route('staff.dashboard'))->assertOk()->assertSee('Decide remarks');
    expect($given->hasRight(StaffRight::ViewResults))->toBeTrue()
        ->and($given->hasRight(StaffRight::ManageResults))->toBeFalse();

    $officer = staffWith('exam_officer', ['taken_rights' => ['exams.manage', 'results.view']]);
    $this->actingAs($officer)->get(route('officer.exams.index'))->assertForbidden();
    $this->get(route('officer.practice.index'))->assertOk();
    $this->get(route('results.index'))->assertForbidden();
    expect($officer->hasRight(StaffRight::ManageResults))->toBeFalse()
        ->and(array_column(StaffMenu::links($officer), 0))->not->toContain('Exams')->not->toContain('Results');
});

it('ignores rights for someone switched off, and never takes any from a super admin', function () {
    $off = staffWith('exam_officer', ['is_active' => false, 'given_rights' => ['audit.view']]);
    $admin = staffWith('super_admin', ['taken_rights' => ['audit.view', 'results.deduct']]);

    expect(User::find($off->id)->forceFill(['is_active' => false])->rights())->toBe([])
        ->and($admin->rights())->toBe(StaffRight::available())
        ->and($admin->hasLostRight(StaffRight::DeductMarks))->toBeFalse();
});

it('lets a person who both writes and reviews see every question, but change only their own', function () {
    ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Group 1', 'code' => 'G1']);
    $user = staffWith('question_author', ['extra_roles' => ['reviewer']]);
    $question = fn (?int $by, string $status) => Question::create(['topic_id' => Topic::firstOrCreate(['name' => 'General'])->id, 'type' => 'single_choice', 'stem' => 'A question', 'status' => $status, 'created_by' => $by]);
    [$mine, $theirs, $myReview, $theirReview] = [$question($user->id, 'draft'), $question(staffWith('question_author')->id, 'draft'), $question($user->id, 'in_review'), $question(null, 'in_review')];

    expect(Question::visibleTo($user)->count())->toBe(4)
        ->and($user->can('update', $mine))->toBeTrue()
        ->and($user->can('update', $theirs))->toBeFalse()
        ->and($user->can('review', $myReview))->toBeFalse()
        ->and($user->can('review', $theirReview))->toBeTrue();
});

it('gives and takes roles and rights on the staff form, and logs it', function () {
    $admin = staffWith('super_admin');
    $user = staffWith('invigilator', ['given_rights' => ['audit.view']]);

    $this->actingAs($admin)->get(route('admin.staff.edit', $user))->assertOk()->assertSee('Take marks off')->assertSee('Other roles');
    $this->put(route('admin.staff.update', $user), staffForm($user, [
        'extra_roles' => ['reviewer', 'invigilator'],
        'rights' => ['results.deduct' => 'give', 'sittings.run' => 'take', 'audit.view' => ''],
    ]))->assertSessionHasNoErrors()->assertRedirect(route('admin.staff.index'));

    $user->refresh();
    expect($user->extra_roles)->toBe(['reviewer'])
        ->and($user->given_rights)->toBe(['results.deduct'])
        ->and($user->taken_rights)->toBe(['sittings.run'])
        ->and(AuditLog::where('action', 'staff.updated')->sole()->summary)
        ->toContain('role added: Reviewer')->toContain('right given: Take marks off')
        ->toContain('right no longer given: See the audit log')->toContain('right taken away: Check in and run sittings');

    $this->get(route('admin.staff.index', ['role' => 'reviewer']))->assertOk()->assertSee($user->email)->assertSee('1 right given, 1 right taken away')->assertDontSee($admin->email);
});

it('keeps rights the organisation does not use now, and clears them for a super admin', function () {
    app(Settings::class)->save(['features.applicant_portal' => 0], null);
    $this->actingAs(staffWith('super_admin'));
    $user = staffWith('invigilator', ['given_rights' => ['applicants.manage']]);

    $this->put(route('admin.staff.update', $user), staffForm($user))->assertSessionHasNoErrors();
    expect($user->fresh()->given_rights)->toBe(['applicants.manage'])
        ->and($user->fresh()->hasRight(StaffRight::ManageApplicants))->toBeFalse();

    $this->put(route('admin.staff.update', $user), staffForm($user, ['extra_roles' => ['super_admin'], 'rights' => ['results.view' => 'take']]))->assertSessionHasNoErrors();
    expect($user->fresh()->taken_rights)->toBeNull()->and($user->fresh()->given_rights)->toBeNull();
});

it('refuses roles and rights that do not exist or are not offered here', function () {
    $user = staffWith('invigilator');

    $this->actingAs(staffWith('super_admin'))->put(route('admin.staff.update', $user), staffForm($user, ['extra_roles' => ['head_of_unit'], 'rights' => ['results.view' => 'everything']]))
        ->assertSessionHasErrors(['extra_roles.0', 'rights.results.view']);
    expect($user->fresh()->extra_roles)->toBeNull();
});

it('lets nobody change their own roles and rights', function () {
    $admin = staffWith('super_admin', ['extra_roles' => ['reviewer']]);

    $this->actingAs($admin)->put(route('admin.staff.update', $admin), staffForm($admin, ['role' => 'invigilator', 'extra_roles' => ['invigilator']]))->assertSessionHasNoErrors();

    expect($admin->fresh()->role)->toBe('super_admin')->and($admin->fresh()->extra_roles)->toBe(['reviewer']);
});

it('counts a super admin by another role, so the last one is never lost and a second can take over', function () {
    $first = staffWith('super_admin');
    $second = staffWith('invigilator', ['extra_roles' => ['super_admin']]);

    // The first can go, because the second is a super admin too
    $this->actingAs($second)->put(route('admin.staff.update', $first), staffForm($first, ['role' => 'reviewer']))->assertSessionHasNoErrors();
    expect($first->fresh()->hasStaffRole(StaffRole::SuperAdmin))->toBeFalse()
        ->and(User::withRole(StaffRole::SuperAdmin)->pluck('id')->all())->toBe([$second->id]);

    // Someone whose own rights were lowered meanwhile can no longer reach the staff pages
    $this->actingAs($first->fresh())->put(route('admin.staff.update', $second), staffForm($second))->assertForbidden();
});
