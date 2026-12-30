<?php

namespace App\Http\Controllers\Prep;

use App\Http\Controllers\Controller;
use App\Models\PrepStudent;
use App\Services\PracticeSales;
use App\Services\PracticeTests;
use App\Support\SingleDeviceSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** A new student joins with the access code they bought, their name, email and a password. */
class JoinController extends Controller
{
    private const MAX_TRIES = 10; // wrong codes per minute, per IP address

    public function create(PracticeSales $sales): View|RedirectResponse
    {
        if (Auth::guard('prep')->check()) {
            return redirect()->route('prep.home');
        }

        return view('prep.join', ['canBuy' => $sales->isOpen()]);
    }

    /** With a code, or, while students can pay online, without one: they then buy access on their page. */
    public function store(Request $request, PracticeTests $practice, PracticeSales $sales): RedirectResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);

        $data = $request->validate([
            'code' => [$sales->isOpen() ? 'nullable' : 'required', 'string', 'max:30'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email:rfc', 'max:255', 'unique:prep_students,email'],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
        ], ['email.unique' => 'You already have an account with this email address. Sign in, then add the code on your page.']);

        $throttleKey = 'prep-code:'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_TRIES)) {
            throw ValidationException::withMessages(['code' => 'Too many tries. Please wait '.RateLimiter::availableIn($throttleKey).' seconds and try again.']);
        }

        try {
            $student = DB::transaction(function () use ($data, $practice) {
                $student = PrepStudent::create(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
                if ((string) ($data['code'] ?? '') !== '') {
                    $practice->redeem($student, $data['code']);
                }

                return $student;
            });
        } catch (ValidationException $e) {
            RateLimiter::hit($throttleKey, 60);

            throw $e;
        }

        Auth::guard('prep')->login($student);
        $request->session()->regenerate();
        $student->forceFill(['active_session_token_hash' => SingleDeviceSession::hashToken(SingleDeviceSession::token($request))])->save();

        $endsAt = $student->accessEndsAt();

        return redirect()->route('prep.home')->with('status', $endsAt ? 'Welcome. Your access lasts until '.$endsAt->format('j M Y').'.' : 'Welcome. Choose the access to buy below.');
    }
}
