<?php

use App\Models\PrepCode;
use App\Models\PrepCodeBatch;
use App\Models\PrepTest;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/* Practice tests from the practice bank, and the access codes sold for them. A single-organisation install has every add-on. */

function prepStaff(string $role = 'exam_officer'): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

function prepApproved(Topic $topic, int $count, string $bank = 'practice'): void
{
    foreach (range(1, $count) as $n) {
        Question::create(['bank' => $bank, 'topic_id' => $topic->id, 'type' => 'true_false', 'stem' => "Question {$n} ({$bank})", 'status' => 'approved']);
    }
}

it('saves a practice test and counts only approved practice questions', function () {
    $algebra = Topic::create(['name' => 'Algebra']);
    $officer = prepStaff();

    $this->actingAs($officer)->get(route('officer.prep.tests.create'))->assertOk()->assertSee('Algebra');

    $form = ['title' => 'Mathematics mock 1', 'mode' => 'mock', 'minutes' => 45, 'is_published' => 1, 'counts' => [$algebra->id => 5]];

    // Nothing approved in the practice bank yet, so it cannot be published
    prepApproved($algebra, 4, 'exam');
    $this->actingAs($officer)->post(route('officer.prep.tests.store'), $form)->assertSessionHasErrors('is_published');
    expect(PrepTest::count())->toBe(0);

    $this->actingAs($officer)->post(route('officer.prep.tests.store'), [...$form, 'counts' => []])->assertSessionHasErrors('counts');

    prepApproved($algebra, 3);
    $this->actingAs($officer)->post(route('officer.prep.tests.store'), $form)->assertRedirect(route('officer.prep.tests.index'));

    $test = PrepTest::sole();
    expect($test->only('title', 'mode', 'minutes', 'is_published'))->toBe(['title' => 'Mathematics mock 1', 'mode' => 'mock', 'minutes' => 45, 'is_published' => true])
        ->and($test->questionCount())->toBe(5)
        ->and($test->questionsAvailable())->toBe(3);

    $this->actingAs($officer)->get(route('officer.prep.tests.index'))->assertOk()->assertSee('Mathematics mock 1')->assertSee('of 5 asked for');

    $this->actingAs($officer)->get(route('officer.prep.tests.edit', $test))->assertOk()->assertSee('value="5"', false);

    $this->actingAs($officer)->put(route('officer.prep.tests.update', $test), [...$form, 'mode' => 'study', 'minutes' => '', 'is_published' => 0, 'counts' => [$algebra->id => 2]])->assertRedirect();
    expect($test->fresh()->only('mode', 'minutes', 'is_published'))->toBe(['mode' => 'study', 'minutes' => null, 'is_published' => false])
        ->and($test->fresh()->questionCount())->toBe(2);
});

it('makes batches of distinct access codes to download, and withdraws the unused ones', function () {
    $officer = prepStaff();
    $test = PrepTest::factory()->create(['title' => 'English mock']);

    $this->actingAs($officer)->post(route('officer.prep.codes.store'), ['name' => 'Weekend class', 'count' => 25, 'days' => 30, 'all_tests' => 0])
        ->assertSessionHasErrors('tests');

    $this->actingAs($officer)->post(route('officer.prep.codes.store'), ['name' => 'Weekend class', 'count' => 25, 'days' => 30, 'all_tests' => 0, 'tests' => [$test->id]])
        ->assertRedirect();

    $batch = PrepCodeBatch::sole();
    $codes = $batch->codes()->pluck('code');
    expect($codes)->toHaveCount(25)
        ->and($codes->unique())->toHaveCount(25)
        ->and($codes->first())->toMatch('/^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/')
        ->and($batch->tests->pluck('id')->all())->toBe([$test->id]);

    $this->actingAs($officer)->get(route('officer.prep.codes.index'))->assertOk()->assertSee('Weekend class')->assertSee('English mock');

    $used = $batch->codes()->first();
    $used->update(['used_at' => now()]);

    $this->actingAs($officer)->post(route('officer.prep.codes.withdraw', $batch))->assertRedirect();
    expect(PrepCode::whereNotNull('withdrawn_at')->count())->toBe(24)
        ->and($used->fresh()->withdrawn_at)->toBeNull();

    $this->actingAs($officer)->get(route('officer.prep.codes.show', $batch))->assertOk()->assertSee($used->code);

    // The default download is the codes still to sell; none are left
    $unsold = $this->actingAs($officer)->get(route('officer.prep.codes.download', $batch))->assertOk()->streamedContent();
    expect(substr_count($unsold, "\n"))->toBe(1);

    $all = $this->actingAs($officer)->get(route('officer.prep.codes.download', [$batch, 'all' => 1]))->assertOk()->streamedContent();
    expect($all)->toContain($used->code.',30,Used')->and(substr_count($all, "\n"))->toBe(26);
});

it('keeps practice tests to exam officers and the super admin', function () {
    $author = prepStaff('question_author');

    $this->actingAs($author)->get(route('officer.prep.tests.index'))->assertForbidden();
    $this->actingAs($author)->post(route('officer.prep.codes.store'), ['name' => 'Sneaky', 'count' => 5, 'days' => 30, 'all_tests' => 1])->assertForbidden();
    expect(PrepCode::count())->toBe(0);
});
