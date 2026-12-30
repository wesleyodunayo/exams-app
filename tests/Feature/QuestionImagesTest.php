<?php

use App\Http\Middleware\CandidateAuth;
use App\Models\Attempt;
use App\Models\AttemptQuestion;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamPaper;
use App\Models\ExamPaperQuestion;
use App\Models\ExamRegistration;
use App\Models\ExamSection;
use App\Models\ExamSession;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\StaffCandidate;
use App\Models\Topic;
use App\Models\User;
use App\Support\DocumentStorage;
use App\Support\QuestionImages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake(DocumentStorage::name());
});

function pictureStaff(string $role = 'question_author'): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

/** A single-choice question posted with a picture on it and a picture-only correct answer. */
function postPictureQuestion(User $author, Topic $topic): Question
{
    test()->actingAs($author)->post(route('bank.questions.store'), [
        'topic_id' => $topic->id,
        'type' => 'single_choice',
        'stem' => 'Which valve is marked X on the diagram?',
        'image' => UploadedFile::fake()->image('heart.png', 600, 400),
        'options' => [
            ['body' => '', 'image' => UploadedFile::fake()->image('mitral.jpg', 200, 200)],
            ['body' => 'Aortic valve'],
            ['body' => 'Tricuspid valve'],
        ],
        'correct_single' => '0',
    ])->assertSessionHasNoErrors()->assertRedirect();

    return Question::with('options')->latest('id')->firstOrFail();
}

it('saves a picture on the question and a picture-only answer', function () {
    $question = postPictureQuestion(pictureStaff(), Topic::create(['name' => 'Anatomy']));
    $first = $question->options->first();

    expect($question->image_path)->toStartWith(QuestionImages::FOLDER.'/')
        ->and($first->body)->toBe('')
        ->and($first->is_correct)->toBeTrue()
        ->and($first->image_path)->not->toBeNull()
        ->and($first->label())->toBe('Picture answer A')
        ->and($question->options->pluck('image_path')->filter())->toHaveCount(1);

    Storage::disk(DocumentStorage::name())->assertExists([$question->image_path, $first->image_path]);
});

it('refuses a file that is not a picture, and an answer with neither words nor picture still counts as empty', function () {
    $author = pictureStaff();
    $topic = Topic::create(['name' => 'Anatomy']);

    $this->actingAs($author)->post(route('bank.questions.store'), [
        'topic_id' => $topic->id, 'type' => 'single_choice', 'stem' => 'Which one?',
        'image' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'),
        'options' => [['body' => 'One'], ['body' => '']], 'correct_single' => '0',
    ])->assertSessionHasErrors(['image', 'options']);

    expect(Question::count())->toBe(0);
});

it('keeps, replaces and removes pictures when a draft is edited, and deletes files nothing uses', function () {
    $author = pictureStaff();
    $question = postPictureQuestion($author, Topic::create(['name' => 'Anatomy']));
    $oldStem = $question->image_path;
    $kept = $question->options->first()->image_path;
    $disk = Storage::disk(DocumentStorage::name());
    $disk->put('question-images/someone-elses.png', 'x');

    $this->actingAs($author)->put(route('bank.questions.update', $question), [
        'topic_id' => $question->topic_id, 'type' => 'single_choice', 'stem' => 'Which valve is marked X?',
        'remove_image' => '1',
        'options' => [
            ['body' => '', 'keep_image' => $kept],
            // Only a picture this question already uses can be kept
            ['body' => 'Aortic valve', 'keep_image' => 'question-images/someone-elses.png'],
            ['body' => 'Tricuspid valve', 'image' => UploadedFile::fake()->image('tricuspid.png')],
        ],
        'correct_single' => '0',
    ])->assertSessionHasNoErrors();

    $question->refresh()->load('options');
    expect($question->image_path)->toBeNull()
        ->and($question->options[0]->image_path)->toBe($kept)
        ->and($question->options[1]->image_path)->toBeNull()
        ->and($question->options[2]->image_path)->not->toBeNull();

    $disk->assertMissing($oldStem);
    $disk->assertExists([$kept, $question->options[2]->image_path, 'question-images/someone-elses.png']);
});

it('shares pictures with a new version, and keeps the file the old version still shows', function () {
    $officer = pictureStaff('exam_officer');
    $question = postPictureQuestion($officer, Topic::create(['name' => 'Anatomy']));
    $question->update(['status' => 'approved']);

    $this->actingAs($officer)->post(route('bank.questions.version', $question))->assertRedirect();
    $copy = Question::with('options')->where('previous_version_id', $question->id)->sole();

    expect($copy->image_path)->toBe($question->image_path)
        ->and($copy->options->first()->image_path)->toBe($question->options->first()->image_path);

    $this->actingAs($officer)->put(route('bank.questions.update', $copy), [
        'topic_id' => $copy->topic_id, 'type' => 'single_choice', 'stem' => $copy->stem, 'remove_image' => '1',
        'options' => [['body' => 'Mitral valve'], ['body' => 'Aortic valve']], 'correct_single' => '0',
    ])->assertSessionHasNoErrors();

    Storage::disk(DocumentStorage::name())->assertExists([$question->image_path, $question->options->first()->image_path]);
});

it('shows pictures to staff who may see the question, and to no one else', function () {
    $author = pictureStaff();
    $question = postPictureQuestion($author, Topic::create(['name' => 'Anatomy']));
    $option = $question->options->first();

    $this->actingAs($author)->get(QuestionImages::questionUrl($question))->assertOk();
    $this->actingAs(pictureStaff('committee'))->get(QuestionImages::optionUrl($option))->assertOk();
    $this->actingAs(pictureStaff())->get(QuestionImages::questionUrl($question))->assertForbidden();   // another author
    $this->actingAs(pictureStaff('invigilator'))->get(QuestionImages::optionUrl($option))->assertForbidden();
});

it('shows a candidate the pictures of a question only once it is on their screen', function () {
    Storage::disk(DocumentStorage::name())->put('question-images/q.png', 'q');
    Storage::disk(DocumentStorage::name())->put('question-images/o.png', 'o');

    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Nurse I', 'code' => 'N1']);
    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Promotion Exam', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'pass_mark_type' => 'percentage']);
    $section = ExamSection::create(['exam_id' => $exam->id, 'position' => 1, 'title' => 'Anatomy', 'question_count' => 2, 'seconds_per_question' => 60, 'marks_per_question' => 1]);
    $sitting = ExamSession::create(['exam_id' => $exam->id, 'name' => 'Session 1', 'capacity' => 10, 'starts_at' => now()->subMinutes(30), 'ends_at' => now()->addHours(2)]);
    $paper = ExamPaper::create(['exam_session_id' => $sitting->id, 'generated_at' => now()->subHour(), 'frozen_at' => now()->subHour()]);
    $topic = Topic::create(['name' => 'Anatomy']);
    $candidate = StaffCandidate::create(['file_number' => 'F/1', 'surname' => 'Okoro', 'first_name' => 'Ada', 'cadre' => 'N', 'level' => 'I']);
    $registration = ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id, 'seat_number' => '1', 'status' => 'in_progress', 'admitted_at' => now()->subMinutes(20)]);
    $attempt = Attempt::create(['exam_registration_id' => $registration->id, 'exam_paper_id' => $paper->id, 'status' => 'in_progress', 'started_at' => now(), 'session_token_hash' => hash('sha256', 'tok')]);

    [$onScreen, $later] = collect([1, 2])->map(function ($i) use ($topic, $paper, $section, $attempt) {
        $question = Question::create(['topic_id' => $topic->id, 'type' => 'single_choice', 'stem' => "Question {$i}", 'status' => 'approved', 'image_path' => 'question-images/q.png']);
        $option = QuestionOption::create(['question_id' => $question->id, 'body' => '', 'image_path' => 'question-images/o.png', 'is_correct' => true, 'position' => 1]);
        QuestionOption::create(['question_id' => $question->id, 'body' => 'Wrong', 'is_correct' => false, 'position' => 2]);
        $pq = ExamPaperQuestion::create(['exam_paper_id' => $paper->id, 'exam_section_id' => $section->id, 'question_id' => $question->id, 'position' => $i, 'marks' => 1, 'seconds_allowed' => 60]);
        AttemptQuestion::create(['attempt_id' => $attempt->id, 'exam_paper_question_id' => $pq->id, 'exam_section_id' => $section->id, 'position' => $i,
            'option_order' => [$option->id], 'seconds_allowed' => 60, 'status' => 'pending', 'served_at' => $i === 1 ? now() : null]);

        return [$question, $option];
    })->all();
    $outsider = Question::create(['topic_id' => $topic->id, 'type' => 'single_choice', 'stem' => 'Not in this exam', 'status' => 'approved', 'image_path' => 'question-images/q.png']);

    $candidateRequest = fn () => test()->withSession([CandidateAuth::SESSION_KEY => $registration->id, 'attempt_token' => 'tok']);

    $candidateRequest()->get(QuestionImages::questionUrl($onScreen[0], forCandidate: true))->assertOk();
    $candidateRequest()->get(QuestionImages::optionUrl($onScreen[1], forCandidate: true))->assertOk();
    $candidateRequest()->get(QuestionImages::questionUrl($later[0], forCandidate: true))->assertForbidden();
    $candidateRequest()->get(QuestionImages::questionUrl($outsider, forCandidate: true))->assertForbidden();

    // And the exam screen shows them
    $candidateRequest()->withHeaders(['X-Exam-Screen' => '1', 'Accept' => 'application/json'])->get(route('candidate.exam.take'))
        ->assertOk()
        ->assertJsonPath('html', fn (string $html) => str_contains($html, 'data-question-image') && str_contains($html, 'data-option-image'));
});
