<?php

use App\Http\Middleware\CandidateAuth;
use App\Models\AuditLog;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamRegistration;
use App\Models\ExamSection;
use App\Models\ExamSession;
use App\Models\StaffCandidate;
use App\Models\User;
use App\Support\CentreNetwork;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/* Keeping an exam to the exam centre's network, while the organisation has that switched on. */

const CENTRE = '192.168.10.0/24';

/** @return array{exam: Exam, sitting: ExamSession, registration: ExamRegistration, pin: string} */
function networkExam(?array $examRanges = [CENTRE], ?array $sittingRanges = null): array
{
    $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Grade Level 08', 'code' => 'GL08']);
    $exam = Exam::create(['exam_category_id' => $category->id, 'title' => 'Annual Assessment', 'cycle_year' => 2026, 'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'allowed_networks' => $examRanges]);
    ExamSection::create(['exam_id' => $exam->id, 'position' => 1, 'title' => 'General Knowledge', 'question_count' => 3, 'seconds_per_question' => 60, 'marks_per_question' => 1]);
    $sitting = ExamSession::create(['exam_id' => $exam->id, 'name' => 'Session 1', 'capacity' => 10, 'starts_at' => now()->subMinutes(30), 'ends_at' => now()->addHours(2), 'allowed_networks' => $sittingRanges]);
    $candidate = StaffCandidate::create(['file_number' => 'C/1', 'surname' => 'Okoro', 'first_name' => 'Ada']);
    $registration = ExamRegistration::create(['exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id, 'seat_number' => '1', 'status' => 'registered', 'admitted_at' => now()->subMinutes(20)]);

    return ['exam' => $exam, 'sitting' => $sitting, 'registration' => $registration, 'pin' => $registration->issuePin()];
}

function restrictNetworks(bool $on = true): void
{
    app(Settings::class)->save([CentreNetwork::SETTING => $on ? 1 : 0], null);
}

function signInFrom(string $ip, array $w)
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->post(route('candidate.login.store'), ['exam_number' => 'C/1', 'pin' => $w['pin']]);
}

function networkOfficer(): User
{
    $user = User::factory()->create();
    $user->forceFill(['role' => 'exam_officer', 'is_active' => true, 'must_change_password' => false])->save();

    return $user;
}

// ---- Signing in

it('lets candidates sign in from anywhere while the restriction is switched off', function () {
    $w = networkExam();

    signInFrom('41.58.1.20', $w)->assertRedirect(route('candidate.dashboard'));
});

it('lets candidates sign in only from the exam centre\'s addresses once it is switched on', function () {
    restrictNetworks();
    $w = networkExam();

    signInFrom('41.58.1.20', $w)->assertSessionHasErrors(['exam_number' => CentreNetwork::REFUSED]);

    // The right PIN from the wrong place is not a wrong PIN
    expect($w['registration']->fresh()->pin_failed_attempts)->toBe(0)
        ->and(AuditLog::where('action', 'candidate.network_refused')->sole()->summary)->toContain('41.58.1.20');

    signInFrom('192.168.10.37', $w)->assertRedirect(route('candidate.dashboard'));
});

it('uses a sitting\'s own addresses in place of the exam\'s', function () {
    restrictNetworks();
    $w = networkExam(examRanges: [CENTRE], sittingRanges: ['10.20.0.0/16']);

    signInFrom('192.168.10.37', $w)->assertSessionHasErrors('exam_number');
    signInFrom('10.20.5.9', $w)->assertRedirect(route('candidate.dashboard'));
});

it('lets candidates sign in from anywhere when no addresses are listed', function () {
    restrictNetworks();
    $w = networkExam(examRanges: null);

    signInFrom('41.58.1.20', $w)->assertRedirect(route('candidate.dashboard'));
});

// ---- During the exam

it('stops a candidate who moves off the centre\'s network part way, telling the exam page to reload first', function () {
    restrictNetworks();
    $w = networkExam();
    $session = [CandidateAuth::SESSION_KEY => $w['registration']->id];

    $this->withServerVariables(['REMOTE_ADDR' => '192.168.10.37'])->withSession($session)->get(route('candidate.dashboard'))->assertOk();

    // The exam page's own request: told to reload, still signed in so the reason can be shown
    $this->withServerVariables(['REMOTE_ADDR' => '41.58.1.20'])->withSession($session)
        ->getJson(route('candidate.exam.state'))->assertStatus(409)->assertJson(['reload' => true]);

    $this->withServerVariables(['REMOTE_ADDR' => '41.58.1.20'])->withSession($session)
        ->get(route('candidate.exam.take'))->assertRedirect(route('candidate.login'))
        ->assertSessionHasErrors(['exam_number' => CentreNetwork::REFUSED])
        ->assertSessionMissing(CandidateAuth::SESSION_KEY);

    // One line in the audit log, however often the page asked
    expect(AuditLog::where('action', 'candidate.network_refused')->count())->toBe(1);
});

// ---- Setting it up

it('saves the addresses an exam officer lists, and refuses anything that is not one', function () {
    restrictNetworks();
    $w = networkExam(examRanges: null);
    $officer = networkOfficer();
    $form = ['name' => 'Session 2', 'venue' => 'ICT Lab', 'starts_at' => now()->addDay()->format('Y-m-d H:i'), 'ends_at' => now()->addDay()->addHours(3)->format('Y-m-d H:i'), 'capacity' => 40];

    $this->actingAs($officer)->post(route('officer.exams.sittings.store', $w['exam']), $form + ['allowed_networks' => "192.168.10.0/24\nlab computers\n10.0.0.0/40"])
        ->assertSessionHasErrors(['allowed_networks' => 'These are not network addresses: lab, computers, 10.0.0.0/40. Write one per line, like 192.168.10.25 or 192.168.10.0/24.']);

    $this->actingAs($officer)->post(route('officer.exams.sittings.store', $w['exam']), $form + ['allowed_networks' => "192.168.10.0/24\n 10.20.5.9 , 2001:db8::/32\n192.168.10.0/24"])
        ->assertSessionHasNoErrors();

    expect(ExamSession::where('name', 'Session 2')->sole()->allowed_networks)->toBe(['192.168.10.0/24', '10.20.5.9', '2001:db8::/32']);
});

it('keeps the stored addresses when a sitting is saved while the restriction is off', function () {
    $w = networkExam(sittingRanges: ['10.20.0.0/16']);
    $sitting = $w['sitting'];

    $this->actingAs(networkOfficer())->get(route('officer.exams.sittings.edit', [$w['exam'], $sitting]))->assertDontSee('allowed_networks');
    $this->actingAs(networkOfficer())->put(route('officer.exams.sittings.update', [$w['exam'], $sitting]), [
        'name' => 'Session 1', 'starts_at' => $sitting->starts_at->format('Y-m-d H:i'), 'ends_at' => $sitting->ends_at->format('Y-m-d H:i'), 'capacity' => 20,
    ])->assertSessionHasNoErrors();

    expect($sitting->fresh()->allowed_networks)->toBe(['10.20.0.0/16'])->and($sitting->fresh()->capacity)->toBe(20);
});

// ---- Whose word about the address counts

it('ignores a forwarded address when the app trusts no proxy, as on the exam-hall server', function () {
    config(['trustedproxy.proxies' => []]);
    restrictNetworks();
    $w = networkExam();

    test()->withHeaders(['X-Forwarded-For' => '192.168.10.37'])
        ->withServerVariables(['REMOTE_ADDR' => '41.58.1.20'])
        ->post(route('candidate.login.store'), ['exam_number' => 'C/1', 'pin' => $w['pin']])
        ->assertSessionHasErrors(['exam_number' => CentreNetwork::REFUSED]);
});

it('believes the forwarded address only from a trusted proxy', function (array|string $proxies, string $proxy, bool $believed) {
    config(['trustedproxy.proxies' => $proxies]);
    restrictNetworks();
    $w = networkExam();

    $response = test()->withHeaders(['X-Forwarded-For' => '192.168.10.37'])
        ->withServerVariables(['REMOTE_ADDR' => $proxy])
        ->post(route('candidate.login.store'), ['exam_number' => 'C/1', 'pin' => $w['pin']]);

    $believed ? $response->assertRedirect(route('candidate.dashboard')) : $response->assertSessionHasErrors('exam_number');
})->with([
    'any proxy, behind a load balancer' => ['*', '10.0.0.5', true],
    'the listed proxy' => [['10.0.0.0/24'], '10.0.0.5', true],
    'a computer that is not the listed proxy' => [['10.0.0.0/24'], '41.58.1.20', false],
]);

it('reads the trusted proxies from TRUSTED_PROXIES', function () {
    $before = $_SERVER['TRUSTED_PROXIES'] ?? null;
    $read = function (string $setting): array|string {
        $_SERVER['TRUSTED_PROXIES'] = $setting;

        return (require config_path('trustedproxy.php'))['proxies'];
    };

    try {
        expect($read('*'))->toBe('*')
            ->and($read('None'))->toBe([])
            ->and($read(' 10.0.0.5, 10.1.0.0/16 ,'))->toBe(['10.0.0.5', '10.1.0.0/16']);
    } finally {
        if ($before === null) {
            unset($_SERVER['TRUSTED_PROXIES']);
        } else {
            $_SERVER['TRUSTED_PROXIES'] = $before;
        }
    }
});
