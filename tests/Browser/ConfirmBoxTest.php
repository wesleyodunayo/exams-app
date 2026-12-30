<?php

use App\Models\Question;
use App\Models\Topic;
use App\Models\User;

it('asks in the app\'s own box before a marked form is sent, and sends it only on yes', function () {
    $question = Question::create(['topic_id' => Topic::create(['name' => 'General'])->id, 'type' => 'single_choice', 'stem' => 'What is two and two?', 'status' => 'draft']);
    $admin = User::factory()->create();
    $admin->forceFill(['role' => 'super_admin', 'is_active' => true, 'must_change_password' => false])->save();
    $this->actingAs($admin);

    $page = visit(route('bank.questions.show', $question));

    // Cancel: the box closes and nothing is sent
    $page->press('Delete')
        ->assertSee('Delete this question?')
        ->click('[data-confirm-cancel]');
    expect($page->script('document.querySelector(".confirm-dialog").open'))->toBeFalse()
        ->and(Question::whereKey($question->id)->exists())->toBeTrue();

    // Yes: the form goes on its way, with the red button labelled as the page's button was
    $page->press('Delete');
    expect($page->script('document.querySelector("[data-confirm-yes]").textContent'))->toBe('Delete')
        ->and($page->script('document.querySelector(".confirm-dialog").dataset.tone'))->toBe('danger');
    $page->click('[data-confirm-yes]')
        ->assertPathIs('/bank/questions')
        ->assertNoJavaScriptErrors();

    expect(Question::whereKey($question->id)->exists())->toBeFalse();
});
