<?php

use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamSection;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;

uses(RefreshDatabase::class);

/* The practice bank: questions for practice tests only, kept apart from exam questions. A single-organisation install has every add-on. */

function bankStaff(string $role): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

/** @return array{topic: Topic, exam: Question, practice: Question} an approved question in each bank, on one shared topic */
function twoBanks(): array
{
    $topic = Topic::create(['name' => 'General Knowledge']);
    $make = fn (string $bank, string $stem) => tap(Question::create(['bank' => $bank, 'topic_id' => $topic->id, 'type' => 'true_false', 'stem' => $stem, 'status' => 'approved']), fn ($q) => $q->options()->createMany([
        ['body' => 'True', 'is_correct' => true, 'position' => 1], ['body' => 'False', 'is_correct' => false, 'position' => 2],
    ]));

    return ['topic' => $topic, 'exam' => $make('exam', 'An exam question'), 'practice' => $make('practice', 'A practice question')];
}

it('writes practice questions into the practice bank and lists each bank apart', function () {
    ['topic' => $topic] = twoBanks();
    $author = bankStaff('question_author');

    $this->actingAs($author)->get(route('bank.questions.create', ['bank' => 'practice']))->assertOk()->assertSee('New practice question')
        ->assertSee('name="bank" value="practice"', false);

    $this->actingAs($author)->post(route('bank.questions.store'), [
        'bank' => 'practice', 'topic_id' => $topic->id, 'type' => 'true_false', 'stem' => 'Written for practice', 'correct_tf' => 'true',
    ])->assertRedirect();

    $written = Question::where('stem', 'Written for practice')->sole();
    expect($written->bank)->toBe('practice');

    // Editing never moves a question to the other bank
    $this->actingAs($author)->put(route('bank.questions.update', $written), [
        'bank' => 'exam', 'topic_id' => $topic->id, 'type' => 'true_false', 'stem' => 'Written for practice', 'correct_tf' => 'false',
    ])->assertRedirect();
    expect($written->fresh()->bank)->toBe('practice');

    $officer = bankStaff('exam_officer');
    $this->actingAs($officer)->get(route('bank.questions.index'))->assertOk()
        ->assertSee('data-bank-switch', false)->assertSee('An exam question')->assertDontSee('A practice question');
    $this->actingAs($officer)->get(route('bank.questions.index', ['bank' => 'practice']))->assertOk()
        ->assertSee('A practice question')->assertDontSee('An exam question');
});

it('never offers or adds a practice question to an exam', function () {
    ['exam' => $examQuestion, 'practice' => $practiceQuestion] = twoBanks();
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Nurse I', 'code' => 'N1']);
    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Promotion Exam', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50]);
    $section = ExamSection::create(['exam_id' => $exam->id, 'position' => 1, 'title' => 'Theory', 'question_count' => 5, 'seconds_per_question' => 60, 'marks_per_question' => 1]);
    $officer = bankStaff('exam_officer');

    $this->actingAs($officer)->get(route('officer.exams.sections.questions.edit', [$exam, $section]))->assertOk()
        ->assertSee('An exam question')->assertDontSee('A practice question');

    $this->actingAs($officer)->post(route('officer.exams.sections.questions.add', [$exam, $section]), ['ids' => [$examQuestion->id, $practiceQuestion->id]]);

    expect($section->fixedQuestions()->pluck('question_id')->all())->toBe([$examQuestion->id])
        ->and(Question::forExams()->pluck('id')->all())->toBe([$examQuestion->id]);
});

it('imports questions into the practice bank', function () {
    twoBanks();
    $csv = UploadedFile::fake()->createWithContent('questions.csv', "topic,type,question,option_a,option_b,option_c,option_d,correct,explanation\nGeneral Knowledge,single_choice,Imported for practice,One,Two,Three,Four,A,\n");

    $this->actingAs(bankStaff('question_author'))->post(route('bank.import.store'), ['file' => $csv, 'bank' => 'practice'])
        ->assertRedirect(route('bank.questions.index', ['status' => 'draft', 'bank' => 'practice']));

    expect(Question::where('stem', 'Imported for practice')->value('bank'))->toBe('practice');
});
