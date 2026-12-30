<?php

use App\Mail\ApplicantOtpMail;
use App\Models\Intake;
use App\Models\User;
use App\Support\SingleDeviceSession;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('offers the three ways in from the front door', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee(route('candidate.login'), false)
        ->assertSee(route('login'), false)
        ->assertSee('Check my internship application');
});

it('offers the application when a registration window is open', function () {
    Intake::create(['name' => 'Internship Intake 2027', 'year' => 2027, 'opens_at' => now()->subDay(), 'closes_at' => now()->addWeek()]);

    $this->get('/')
        ->assertOk()
        ->assertSee(route('intern.register'), false)
        ->assertSee('Apply for the internship')
        ->assertSee('Internship Intake 2027');
});

it('shows every staff role a dashboard with the sidebar', function () {
    foreach (['super_admin', 'exam_officer', 'question_author', 'reviewer', 'invigilator', 'committee'] as $role) {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false])->save();

        $this->actingAs($user)->get(route('staff.dashboard'))
            ->assertOk()
            ->assertSee('Skip to content')
            ->assertSee('Sign out');
    }
});

it('normalizes a staff email when signing in', function () {
    $user = User::factory()->create([
        'email' => 'ADA@EXAMPLE.COM',
        'password' => 'Password123',
    ]);
    $user->forceFill([
        'role' => 'exam_officer',
        'is_active' => true,
        'must_change_password' => false,
    ])->save();

    $this->post(route('login.store'), [
        'email' => '  ADA@EXAMPLE.COM  ',
        'password' => 'Password123',
    ])->assertRedirect(route('staff.dashboard'));

    $this->assertAuthenticatedAs($user);
});

it('ends an older staff session when another device becomes active', function () {
    $user = User::factory()->create();
    $user->forceFill([
        'role' => 'exam_officer',
        'is_active' => true,
        'must_change_password' => false,
    ])->save();

    $firstDeviceToken = 'staff-first-device';
    $secondDeviceToken = 'staff-second-device';

    $this->withSession([SingleDeviceSession::SESSION_KEY => $firstDeviceToken])
        ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('staff.dashboard'));

    expect($user->fresh()->active_session_token_hash)->toBe(SingleDeviceSession::hashToken($firstDeviceToken));

    $this->withSession([SingleDeviceSession::SESSION_KEY => $secondDeviceToken])
        ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('staff.dashboard'));

    expect($user->fresh()->active_session_token_hash)->toBe(SingleDeviceSession::hashToken($secondDeviceToken));

    $this->actingAs($user->fresh())->withSession([SingleDeviceSession::SESSION_KEY => $firstDeviceToken])
        ->get(route('staff.dashboard'))->assertRedirect(route('login'));
    $this->assertGuest('web');
});

it('carries the ExamSphere name and no hospital branding', function () {
    $pages = [
        '/', route('login'), route('candidate.login'), route('intern.login'),
    ];

    foreach ($pages as $url) {
        $html = $this->get($url)->assertOk()->getContent();

        expect($html)->toContain('ExamSphere')
            ->and(strtolower($html))->not->toContain('uath')
            ->and(strtolower($html))->not->toContain('teaching hospital')
            ->and(strtolower($html))->not->toContain('university of');
    }
});

it('sends the verification email under the ExamSphere name', function () {
    $mail = new ApplicantOtpMail('Ada', '123456', 15);

    expect($mail->envelope()->subject)->toBe('Your ExamSphere verification code');
    $mail->assertSeeInHtml('ExamSphere');
    $mail->assertDontSeeInHtml('UATH');
    $mail->assertDontSeeInHtml('Teaching Hospital');
});

it('ships the ExamSphere emblem and uses it', function () {
    foreach (['brand/examsphere-tile.png', 'favicon-32.png', 'apple-touch-icon.png'] as $file) {
        expect(file_exists(public_path($file)))->toBeTrue("Missing public/{$file}");
    }

    $this->get('/')->assertOk()->assertSee('brand/examsphere-tile.png', false)->assertSee('favicon-32.png', false)->assertSee('Every Exam. One Platform.');
    $this->get('/no-such-page')->assertNotFound()->assertSee('brand/examsphere-tile.png', false)->assertSee('Every Exam. One Platform.');
});
