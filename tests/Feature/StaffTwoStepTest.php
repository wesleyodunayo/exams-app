<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/* Two-step sign-in for staff: super admins must have it, anyone else may. */

beforeEach(function () {
    config(['auth.staff_two_factor_required' => true]);
});

function twoStepUser(string $role = 'super_admin', bool $withTwoStep = false, array $extra = []): User
{
    $user = User::factory()->create(['password' => 'Secret-pass1']);
    $user->forceFill(['role' => $role, 'is_active' => true, 'must_change_password' => false, ...$extra]
        + ($withTwoStep ? ['two_factor_secret' => TwoFactor::newSecret(), 'two_factor_recovery_codes' => TwoFactor::newRecoveryCodes()['hashes'], 'two_factor_confirmed_at' => now()] : []))->save();

    return $user->fresh();
}

function staffCode(User $user, int $stepsAhead = 0): string
{
    return TwoFactor::codeAt($user->two_factor_secret, intdiv(time(), 30) + $stepsAhead);
}

function signInStaff(User $user): void
{
    test()->post(route('login.store'), ['email' => $user->email, 'password' => 'Secret-pass1'])->assertSessionHasNoErrors();
}

it('sends a super admin without it to set it up before anything opens', function () {
    $admin = twoStepUser();
    signInStaff($admin);

    $this->get(route('staff.dashboard'))->assertRedirect(route('two-step.setup'));
    $this->get(route('results.index'))->assertRedirect(route('two-step.setup'));
    $this->get(route('two-step.setup'))->assertOk()->assertSee('<svg', false)->assertSee('Every super admin needs it');
    $secret = session('staff_two_step_pending_secret');

    $this->post(route('two-step.confirm'), ['code' => '000000'])->assertSessionHasErrors('code');
    $this->post(route('two-step.confirm'), ['code' => TwoFactor::codeAt($secret, intdiv(time(), 30))])->assertRedirect(route('two-step.recovery-codes'));
    $this->get(route('two-step.recovery-codes'))->assertOk()->assertSee('Keep these recovery codes');
    $this->get(route('staff.dashboard'))->assertOk();

    expect($admin->fresh()->two_factor_secret)->toBe($secret)
        ->and(AuditLog::where('action', 'staff.two_step_on')->exists())->toBeTrue();
});

it('asks for the code at each sign-in, and takes a recovery code once', function () {
    $admin = twoStepUser(withTwoStep: true);
    $recovery = TwoFactor::newRecoveryCodes();
    $admin->forceFill(['two_factor_recovery_codes' => $recovery['hashes']])->save();
    signInStaff($admin);

    $this->get(route('results.index'))->assertRedirect(route('two-step.challenge'));
    $this->get(route('two-step.setup'))->assertRedirect(route('two-step.challenge'));
    $this->delete(route('two-step.destroy'), ['two_step_password' => 'Secret-pass1'])->assertRedirect(route('two-step.challenge'));
    $this->post(route('two-step.verify'), ['code' => '000000'])->assertSessionHasErrors('code');
    $this->post(route('two-step.verify'), ['code' => staffCode($admin)]);
    $this->get(route('results.index'))->assertOk();

    $this->post(route('logout'));
    signInStaff($admin);
    $this->get(route('staff.dashboard'))->assertRedirect(route('two-step.challenge'));
    $this->post(route('two-step.verify'), ['code' => staffCode($admin)])->assertSessionHasErrors('code'); // used already
    $this->post(route('two-step.verify'), ['recovery_code' => $recovery['codes'][0]])->assertRedirect(route('account.password.edit'));
    expect($admin->fresh()->two_factor_recovery_codes)->toHaveCount(7);

    $this->post(route('logout'));
    signInStaff($admin);
    $this->post(route('two-step.verify'), ['recovery_code' => $recovery['codes'][0]])->assertSessionHasErrors('recovery_code');
});

it('stops guessing after five wrong codes', function () {
    $admin = twoStepUser(withTwoStep: true);
    signInStaff($admin);

    foreach (range(1, 5) as $try) {
        $this->post(route('two-step.verify'), ['code' => '000000']);
    }
    $this->post(route('two-step.verify'), ['code' => staffCode($admin)])->assertSessionHasErrors('code');
    $this->get(route('staff.dashboard'))->assertRedirect(route('two-step.challenge'));
});

it('does not let a temporary password alone past the code', function () {
    signInStaff(twoStepUser(withTwoStep: true, extra: ['must_change_password' => true]));

    $this->get(route('account.password.edit'))->assertRedirect(route('two-step.challenge'));
});

it('leaves other staff to choose, and lets them turn it off with their password', function () {
    $officer = twoStepUser('exam_officer');
    $this->actingAs($officer)->get(route('staff.dashboard'))->assertOk();
    $this->get(route('account.password.edit'))->assertOk()->assertSee(route('two-step.setup'));

    $officer = twoStepUser('exam_officer', withTwoStep: true);
    signInStaff($officer);
    $this->post(route('two-step.verify'), ['code' => staffCode($officer)]);
    $this->delete(route('two-step.destroy'), ['two_step_password' => 'wrong'])->assertSessionHasErrorsIn('twoStep', 'two_step_password');
    $this->delete(route('two-step.destroy'), ['two_step_password' => 'Secret-pass1'])->assertRedirect(route('account.password.edit'));
    expect($officer->fresh()->hasTwoFactor())->toBeFalse();
});

it('lets a super admin reset another person\'s, and the command line reset anyone\'s', function () {
    config(['auth.staff_two_factor_required' => false]);
    $officer = twoStepUser('exam_officer', withTwoStep: true);

    $this->actingAs(twoStepUser('exam_officer'))->post(route('admin.staff.reset-two-step', $officer))->assertForbidden();
    $this->actingAs(twoStepUser())->get(route('admin.staff.edit', $officer))->assertOk()->assertSee('Reset two-step sign-in');
    $this->post(route('admin.staff.reset-two-step', $officer))->assertSessionHas('status');
    expect($officer->fresh()->hasTwoFactor())->toBeFalse();

    $admin = twoStepUser(withTwoStep: true);
    $this->artisan('staff:reset-two-step', ['email' => strtoupper($admin->email)])->assertSuccessful();
    $this->artisan('staff:reset-two-step', ['email' => 'nobody@example.test'])->assertFailed();
    expect($admin->fresh()->hasTwoFactor())->toBeFalse();
});
