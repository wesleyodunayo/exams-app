<?php

use App\Models\EligibleList;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamRegistration;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;

uses(RefreshDatabase::class);

/* Each organisation can switch off the applicant portal, list approval and the committee role. */

function switchesUser(string $role = 'super_admin'): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

function switchOff(string ...$features): void
{
    app(Settings::class)->save(collect($features)->mapWithKeys(fn ($f) => ['features.'.$f => 0])->all(), null);
}

// ---- Applicant portal

it('takes away the applicant pages while the applicant portal is off', function () {
    switchOff('applicant_portal');
    $officer = switchesUser('exam_officer');

    $this->get(route('intern.register'))->assertNotFound();
    $this->get(route('intern.login'))->assertNotFound();
    $this->actingAs($officer)->get(route('officer.applicants.index'))->assertNotFound();
    $this->actingAs($officer)->get(route('officer.intakes.index'))->assertNotFound();
    $this->actingAs($officer)->get(route('staff.dashboard'))->assertOk()->assertDontSee('Intern registration');
});

it('leaves applicants out of the front page and the sign-in page while the portal is off', function () {
    $this->get(route('home'))->assertSee('internship application');
    $this->get(route('candidate.login'))->assertSee('Candidate ID or application number');

    switchOff('applicant_portal');

    $this->get(route('home'))->assertDontSee('internship');
    $this->get(route('candidate.login'))->assertSee('Candidate ID')->assertDontSee('application number');
});

it('offers applicant categories only while the portal is on, and keeps an existing one as it is', function () {
    $officer = switchesUser('exam_officer');
    $existing = ExamCategory::create(['kind' => 'intern_discipline', 'name' => 'Medicine', 'code' => 'MED']);
    switchOff('applicant_portal');

    $this->actingAs($officer)->post(route('officer.categories.store'), ['kind' => 'intern_discipline', 'name' => 'Pharmacy', 'code' => 'PHA'])
        ->assertSessionHasErrors('kind');
    $this->actingAs($officer)->put(route('officer.categories.update', $existing), ['kind' => 'intern_discipline', 'name' => 'Medicine and Surgery', 'code' => 'MED'])
        ->assertSessionHasNoErrors();

    expect(ExamCategory::count())->toBe(1)->and($existing->fresh()->name)->toBe('Medicine and Surgery');
});

// ---- List approval

it('approves and locks an imported list at once while list approval is off', function () {
    switchOff('list_approval');
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Grade Level 08', 'code' => 'GL08']);
    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Annual Assessment', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50]);
    $csv = UploadedFile::fake()->createWithContent('list.csv', "candidate_id,surname,first_name,email\nC/1,Eze,Ngozi,ngozi@example.com\n");

    $this->actingAs(switchesUser('exam_officer'))->post(route('officer.exams.candidates.import', $exam), ['file' => $csv])
        ->assertSessionHas('status', fn ($s) => str_contains($s, 'approved and locked'));

    expect(EligibleList::sole()->locked_at)->not->toBeNull()
        ->and(ExamRegistration::sole()->status)->toBe('approved');
});

// ---- Committee

it('shuts a committee account out of results, remarks and the audit log while the committee is off', function () {
    $member = switchesUser('committee');
    $this->actingAs($member)->get(route('results.index'))->assertOk();

    switchOff('committee');

    $this->actingAs($member)->get(route('results.index'))->assertForbidden();
    $this->actingAs($member)->get(route('appeals.index'))->assertForbidden();
    $this->actingAs($member)->get(route('audit.index'))->assertForbidden();
});

it('stops giving the committee role while it is off, but keeps a member\'s role when their account is edited', function () {
    $admin = switchesUser();
    $member = switchesUser('committee');
    switchOff('committee');

    $this->actingAs($admin)->get(route('admin.staff.create'))->assertDontSee('Committee:');
    $this->actingAs($admin)->post(route('admin.staff.store'), ['name' => 'Bola Ade', 'email' => 'bola@example.com', 'role' => 'committee'])
        ->assertSessionHasErrors('role');

    $this->actingAs($admin)->put(route('admin.staff.update', $member), ['name' => 'New Name', 'email' => $member->email, 'role' => 'committee', 'is_active' => 1])
        ->assertSessionHasNoErrors();

    expect($member->fresh())->name->toBe('New Name')->role->toBe('committee');
});

// ---- Settings

it('leaves the features alone when the settings are put back to the standard values', function () {
    switchOff('committee');
    app(Settings::class)->save(['exam.max_wrong_pins' => 7], null);

    $this->actingAs(switchesUser())->post(route('admin.settings.reset'));

    app()->forgetScopedInstances();
    expect(Settings::int('exam.max_wrong_pins'))->toBe(5)
        ->and(Settings::on('features.committee'))->toBeFalse();
});
