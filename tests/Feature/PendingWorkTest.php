<?php

use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\PracticeQuestion;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use App\Support\StaffDashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/* What is waiting for each member of staff: the bell on every page, and the list after signing in. */

function pendingUser(string $role): User
{
    $user = User::factory()->create(['password' => 'Password123!']);
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

/** @return list<string> */
function pendingTexts(User $user): array
{
    return array_column((new StaffDashboard($user))->pending(), 'text');
}

it('lists what is waiting right after signing in, then keeps it under the bell', function () {
    $officer = pendingUser('exam_officer');
    $category = ExamCategory::create(['code' => 'G1', 'kind' => 'staff_cadre', 'name' => 'Group 1']);
    Exam::create(['exam_category_id' => $category->id, 'title' => 'Main Exam', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'status' => 'in_review']);

    $this->post(route('login'), ['email' => $officer->email, 'password' => 'Password123!'])->assertRedirect(route('staff.dashboard'));

    $this->get(route('staff.dashboard'))->assertOk()->assertSee('data-pending-after-sign-in', false)->assertSee('1 exam waiting for approval');
    $this->get(route('officer.exams.index'))->assertOk()->assertDontSee('data-pending-after-sign-in', false)
        ->assertSee('Notifications: 1 waiting for you')->assertSee('1 exam waiting for approval');
});

it('leaves reminders about the set-up out of the bell', function () {
    config(['backup.password' => null]);
    PracticeQuestion::query()->update(['is_active' => false]);

    expect(pendingTexts(pendingUser('super_admin')))->toBe([]);
});

it('does not ask an exam officer to review their own question', function () {
    $writer = pendingUser('exam_officer');
    Question::create(['topic_id' => Topic::create(['name' => 'General'])->id, 'type' => 'single_choice', 'stem' => 'Q', 'status' => 'in_review', 'created_by' => $writer->id]);

    expect(pendingTexts($writer))->toBe([])
        ->and(pendingTexts(pendingUser('exam_officer')))->toBe(['1 question waiting for review']);
});
