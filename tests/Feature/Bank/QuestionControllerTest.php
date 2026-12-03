<?php

use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function bankQuestionTestStaff(string $role): User
{
    $user = User::factory()->create();
    $user->forceFill([
        'role' => $role,
        'is_active' => true,
        'must_change_password' => false,
    ])->save();

    return $user;
}

function bankQuestionForTest(Topic $topic, string $status): Question
{
    return Question::create([
        'topic_id' => $topic->id,
        'type' => 'single_choice',
        'stem' => 'What is the capital of Nigeria?',
        'status' => $status,
        'version' => 1,
    ]);
}

it('lets bank reviewers and admins select and delete draft and in-review questions', function (string $role) {
    $reviewer = bankQuestionTestStaff($role);
    $topic = Topic::create(['name' => 'General Knowledge', 'exam_category_id' => null]);
    $draft = bankQuestionForTest($topic, 'draft');
    $inReview = bankQuestionForTest($topic, 'in_review');

    $this->actingAs($reviewer)->get(route('bank.questions.index', ['status' => 'draft']))
        ->assertOk()
        ->assertSee('Select all')
        ->assertSee('Delete selected');

    $this->actingAs($reviewer)->post(route('bank.questions.delete-selected'), [
        'ids' => [$draft->id],
        'status' => 'draft',
    ])->assertRedirect(route('bank.questions.index', ['status' => 'draft']))
        ->assertSessionHas('status', '1 question(s) deleted.');

    $this->assertSoftDeleted('questions', ['id' => $draft->id]);

    $this->actingAs($reviewer)->get(route('bank.questions.index', ['status' => 'in_review']))
        ->assertOk()
        ->assertSee('Select all')
        ->assertSee('Approve selected')
        ->assertSee('Delete selected');

    $this->actingAs($reviewer)->post(route('bank.questions.delete-selected'), [
        'ids' => [$inReview->id],
        'status' => 'in_review',
    ])->assertRedirect(route('bank.questions.index', ['status' => 'in_review']))
        ->assertSessionHas('status', '1 question(s) deleted.');

    $this->assertSoftDeleted('questions', ['id' => $inReview->id]);
})->with([
    'reviewer' => 'reviewer',
    'exam officer' => 'exam_officer',
    'super admin' => 'super_admin',
]);

it('skips questions the current user is not allowed to delete', function () {
    $author = bankQuestionTestStaff('question_author');
    $topic = Topic::create(['name' => 'General Knowledge', 'exam_category_id' => null]);
    $question = bankQuestionForTest($topic, 'in_review');
    $question->update(['created_by' => $author->id]);

    $this->actingAs($author)->post(route('bank.questions.delete-selected'), [
        'ids' => [$question->id],
        'status' => 'in_review',
    ])->assertRedirect(route('bank.questions.index', ['status' => 'in_review']))
        ->assertSessionHas('status', '0 question(s) deleted. 1 skipped (you cannot delete these questions).');

    $this->assertDatabaseHas('questions', [
        'id' => $question->id,
        'deleted_at' => null,
    ]);
});

it('requires a question selection before deleting', function () {
    $admin = bankQuestionTestStaff('super_admin');

    $this->actingAs($admin)->post(route('bank.questions.delete-selected'), [])
        ->assertSessionHasErrors(['ids' => 'Select at least one question to delete.']);
});
