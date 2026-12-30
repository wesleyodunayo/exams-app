<?php

namespace App\Http\Controllers\Officer;

use App\Http\Controllers\Controller;
use App\Models\PrepStudent;
use App\Services\PracticeTests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/** The students of practice tests: their access, their scores, and help when they forget a password. */
class PrepStudentController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->query('search'));

        $students = PrepStudent::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('name', "%{$search}%")->orWhereLike('email', "%{$search}%")))
            ->withMax('codes', 'access_ends_at')
            ->withCount(['attempts as finished_count' => fn ($q) => $q->whereNotNull('finished_at')])
            ->orderBy('name')
            ->paginate(50)->withQueryString();

        return view('officer.prep.students.index', compact('students', 'search'));
    }

    public function show(PrepStudent $student, PracticeTests $practice): View
    {
        return view('officer.prep.students.show', [
            'student' => $student,
            'codes' => $student->codes()->with('batch')->latest('used_at')->get(),
            'attempts' => $student->attempts()->with('test')->whereNotNull('finished_at')->latest('finished_at')->limit(100)->get(),
            'progress' => $practice->progressByTopic($student),
            'purchases' => $student->purchases()->where('status', 'paid')->latest('id')->get(),
        ]);
    }

    /** Turns a student's access off or back on. Turning it off signs them out. */
    public function access(Request $request, PrepStudent $student): RedirectResponse
    {
        $on = $request->boolean('is_active');
        $student->forceFill(['is_active' => $on] + ($on ? [] : ['active_session_token_hash' => null, 'remember_token' => null]))->save();

        return back()->with('status', $on ? 'Access turned back on.' : 'Access turned off. They have been signed out.');
    }

    /** Sets a new password for a student who forgot theirs, and signs them out everywhere. */
    public function password(Request $request, PrepStudent $student): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', Password::min(8)->letters()->numbers()]]);

        $student->forceFill(['password' => $data['password'], 'active_session_token_hash' => null, 'remember_token' => null])->save();

        return back()->with('status', 'New password set. Give it to the student; they sign in with it.');
    }
}
