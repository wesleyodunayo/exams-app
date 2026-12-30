<?php

namespace App\Http\Controllers\Prep;

use App\Http\Controllers\Controller;
use App\Models\PrepStudent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** A student who forgot their password gets a link by email to choose a new one. Only while email is switched on. */
class PasswordResetController extends Controller
{
    private const BROKER = 'prep_students';

    public function create(): View
    {
        return view('prep.forgot-password');
    }

    /** Says the same whether or not the address has an account, so nobody can find out who is a student. */
    public function send(Request $request): RedirectResponse
    {
        $request->validate(['email' => ['required', 'email']]);

        Password::broker(self::BROKER)->sendResetLink(['email' => strtolower(trim($request->input('email')))]);

        return back()->with('status', 'If that email address has an account, a link to choose a new password is on its way. Check the spam folder too.');
    }

    public function edit(Request $request, string $token): View
    {
        return view('prep.reset-password', ['token' => $token, 'email' => (string) $request->query('email')]);
    }

    public function update(Request $request): RedirectResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::min(8)->letters()->numbers()],
        ]);

        $status = Password::broker(self::BROKER)->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (PrepStudent $student, string $password) {
                // Signed out everywhere, in case someone else had the old password
                $student->forceFill(['password' => $password, 'remember_token' => Str::random(60), 'active_session_token_hash' => null])->save();
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'This link has expired or was already used. Ask for a new one.']);
        }

        return redirect()->route('prep.login')->with('status', 'Your new password is set. Sign in with it.');
    }
}
