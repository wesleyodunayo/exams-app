<?php

use App\Models\Attempt;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamPaper;
use App\Models\ExamRegistration;
use App\Models\ExamSection;
use App\Models\ExamSession;
use App\Models\Result;
use App\Models\ResultNotification;
use App\Models\StaffCandidate;
use App\Models\User;
use App\Services\ResultNotifier;
use App\Support\MailBudget;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Mail\Transport\ResendTransport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

beforeEach(function () {
    mailEnabled();
    RateLimiter::clear('myresults-send-ip:127.0.0.1');
});

/** A released exam whose candidates (F/1, F/2, ...) all have an email address. */
function mbExam(int $candidates): Exam
{
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Nurse I', 'code' => 'N1']);
    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Promotion Exam', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'pass_mark_type' => 'percentage', 'result_release' => 'full_breakdown', 'results_released_at' => now()->subHour()]);
    ExamSection::create(['exam_id' => $exam->id, 'position' => 1, 'title' => 'General', 'question_count' => 10, 'seconds_per_question' => 60, 'marks_per_question' => 1]);
    $sitting = ExamSession::create(['exam_id' => $exam->id, 'name' => 'Session 1', 'capacity' => 50, 'starts_at' => now()->subDays(2), 'ends_at' => now()->subDays(2)->addHours(2)]);
    $paper = ExamPaper::create(['exam_session_id' => $sitting->id, 'generated_at' => now()->subDays(3), 'frozen_at' => now()->subDays(3)]);

    foreach (range(1, $candidates) as $i) {
        $who = StaffCandidate::create(['file_number' => "F/{$i}", 'surname' => 'Okoro', 'first_name' => "Ada{$i}", 'cadre' => 'N', 'level' => 'I', 'email' => "ada{$i}@example.com"]);
        $reg = ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $who->id, 'seat_number' => (string) $i, 'status' => 'completed']);
        $attempt = Attempt::create(['exam_registration_id' => $reg->id, 'exam_paper_id' => $paper->id, 'status' => 'submitted', 'started_at' => now()->subDays(2)]);
        Result::create(['attempt_id' => $attempt->id, 'exam_registration_id' => $reg->id, 'exam_id' => $exam->id, 'total_marks' => 8, 'max_marks' => 10, 'percentage' => 80, 'passed' => true, 'released_at' => now()->subHour()]);
    }

    return $exam;
}

function mbOfficer(): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => 'exam_officer', 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

function mbLimit(int $limit): void
{
    app(Settings::class)->save(['mail.notice_daily_limit' => $limit], null);
}

/** As if this many emails had already gone out today. */
function mbAlreadySent(int $count): void
{
    DB::table('mail_daily_counts')->insert(['day' => MailBudget::today(), 'sent' => $count, 'created_at' => now(), 'updated_at' => now()]);
}

/** Emails that really went through the (test) mail transport, unlike Mail::fake(), so they are counted. */
function mbSent(): Collection
{
    /** @var Mailer $mailer */
    $mailer = Mail::mailer();
    /** @var ArrayTransport $transport the test mailer (MAIL_MAILER=array in phpunit.xml) */
    $transport = $mailer->getSymfonyTransport();

    return collect($transport->messages());
}

it('counts every email that goes out, starting again at midnight UTC', function () {
    mbExam(3);

    app(ResultNotifier::class)->notify(Exam::first());

    expect(mbSent())->toHaveCount(3)->and(MailBudget::sentToday())->toBe(3);

    $this->travelTo(now('UTC')->addDay()->startOfDay()->addMinute());
    expect(MailBudget::sentToday())->toBe(0);
});

it('stops results emails at the daily limit, and carries on with the rest the next day without repeats', function () {
    $exam = mbExam(5);
    mbLimit(80);
    mbAlreadySent(77);   // room for 3 more today

    $done = app(ResultNotifier::class)->notify($exam);

    expect($done)->toMatchArray(['sent' => 3, 'held' => true])
        ->and(app(ResultNotifier::class)->summary($exam))->toMatchArray(['sent' => 3, 'waiting' => 2])
        ->and(MailBudget::sentToday())->toBe(80);

    // Pressing again the same day sends nothing
    expect(app(ResultNotifier::class)->notify($exam)['sent'])->toBe(0);

    $this->travelTo(now('UTC')->addDay()->startOfDay()->addMinute());
    $done = app(ResultNotifier::class)->notify($exam->fresh());

    expect($done)->toMatchArray(['sent' => 2, 'held' => false])
        ->and(ResultNotification::where('status', 'sent')->count())->toBe(5)
        ->and(mbSent())->toHaveCount(5);
});

it('has no limit when set to 0', function () {
    $exam = mbExam(4);
    mbLimit(0);
    mbAlreadySent(5000);

    expect(app(ResultNotifier::class)->notify($exam))->toMatchArray(['sent' => 4, 'held' => false]);
});

it('still sends codes when the daily limit has been reached', function () {
    mbExam(1);
    mbLimit(80);
    mbAlreadySent(95);

    $this->post(route('myresults.send'), ['file_number' => 'F/1'])->assertRedirect(route('myresults.verify'));

    expect(mbSent())->toHaveCount(1)
        ->and(mbSent()->first()->getOriginalMessage()->getTo()[0]->getAddress())->toBe('ada1@example.com')
        ->and(MailBudget::sentToday())->toBe(96);
});

it('tells the exam office when the limit holds emails back, and when the rest can go', function () {
    $exam = mbExam(3);
    mbLimit(80);
    mbAlreadySent(80);
    $officer = mbOfficer();

    $this->actingAs($officer)->get(route('results.exams.show', $exam))->assertOk()
        ->assertSee("Today's limit of 80 bulk emails has been reached", false)->assertSee('after midnight UTC')
        ->assertDontSee('Email candidates now');

    $this->actingAs($officer)->from(route('results.exams.show', $exam))->post(route('results.exams.notify', $exam))
        ->assertSessionHas('error', fn ($e) => str_contains($e, 'limit of 80 bulk emails'));
    expect(mbSent())->toHaveCount(0);
});

it('warns before sending when only some can go today', function () {
    $exam = mbExam(3);
    mbLimit(80);
    mbAlreadySent(78);
    $officer = mbOfficer();

    $this->actingAs($officer)->get(route('results.exams.show', $exam))->assertOk()
        ->assertSee('Email candidates now')->assertSee('Up to 2 can be emailed today');

    $this->actingAs($officer)->from(route('results.exams.show', $exam))->post(route('results.exams.notify', $exam))
        ->assertSessionHas('status', fn ($s) => str_contains($s, 'up to 2 more today'));
    expect(mbSent())->toHaveCount(2);
});

it('says so on the command line when it stops at the limit', function () {
    $exam = mbExam(2);
    mbLimit(80);
    mbAlreadySent(79);

    $this->artisan('exams:notify-results', ['exam' => $exam->id])
        ->expectsOutputToContain('Sent 1')
        ->expectsOutputToContain('Bulk emails per day')
        ->assertSuccessful();
});

it('sends through Resend once it is chosen as the mailer', function () {
    config(['mail.default' => 'resend', 'services.resend.key' => 're_test_key']);

    /** @var Mailer $mailer */
    $mailer = Mail::mailer('resend');

    expect($mailer->getSymfonyTransport())->toBeInstanceOf(ResendTransport::class);
});
