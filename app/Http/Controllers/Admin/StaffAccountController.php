<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\StaffRight;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Models\StaffLog;
use App\Models\User;
use App\Support\OrgType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class StaffAccountController extends Controller
{
    public function index(Request $request): View
    {
        $role = $request->query('role');
        $status = $request->query('status', 'all');
        $term = trim((string) $request->query('q'));

        $users = User::query()
            ->when($role === 'none', fn ($q) => $q->whereNull('role'))
            ->when(StaffRole::tryFrom((string) $role), fn ($q, StaffRole $role) => $q->withRole($role))
            ->when($status === 'active', fn ($q) => $q->where('is_active', true))
            ->when($status === 'inactive', fn ($q) => $q->where('is_active', false))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', "%{$term}%")
                ->orWhere('email', 'like', "%{$term}%")
                ->orWhere('file_number', 'like', '%'.strtoupper($term).'%')))
            ->orderBy('name')
            ->paginate(10)
            ->withQueryString();

        return view('admin.staff.index', [
            'users' => $users,
            'status' => $status,
            'log' => StaffLog::with(['actor', 'target'])->latest('id')->limit(15)->get(),
        ]);
    }

    public function create(): View
    {
        return view('admin.staff.form', ['staff' => new User(['is_active' => true]), 'mode' => 'create']);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $temporary = $this->temporaryPassword();

        $user = new User;
        $user->forceFill([
            'name' => $data['name'],
            'email' => $data['email'],
            'role' => $data['role'],
            'extra_roles' => $data['extra_roles'],
            'given_rights' => $data['given_rights'],
            'taken_rights' => $data['taken_rights'],
            'file_number' => $data['file_number'],
            'password' => Hash::make($temporary),
            'is_active' => true,
            'must_change_password' => true,
            'email_verified_at' => now(),
        ])->save();

        StaffLog::record($user->id, 'created', implode('; ', ["{$user->name} as ".$user->roleLabel(), ...$this->rightChanges(new User, $user)]));

        return $this->flashCredentials($user, $temporary, 'created');
    }

    /** Shown once, straight after an account is created or a password is reset. */
    public function showCredentials(): RedirectResponse|View
    {
        $credentials = session('credentials');

        return $credentials
            ? view('admin.staff.credentials', compact('credentials'))
            : redirect()->route('admin.staff.index')->with('error', 'The temporary password is only shown once, straight after it is created. Use "Reset password" to issue a new one.');
    }

    public function edit(Request $request, User $staff): View
    {
        return view('admin.staff.form', ['staff' => $staff, 'mode' => 'edit', 'isSelf' => $staff->id === $request->user()->id]);
    }

    public function update(Request $request, User $staff): RedirectResponse
    {
        $isSelf = $staff->id === $request->user()->id;
        $data = $this->validated($request, $staff);

        // You cannot change your own roles or rights, or switch yourself off (that could lock everyone out)
        if ($isSelf) {
            foreach (['role', 'extra_roles', 'given_rights', 'taken_rights'] as $field) {
                $data[$field] = $staff->{$field};
            }
            $active = (bool) $staff->is_active;
        } else {
            $active = $request->boolean('is_active');
        }

        $this->guardLastSuperAdmin($staff, [$data['role'], ...($data['extra_roles'] ?? [])], $active);

        $before = clone $staff;
        $changes = [];
        foreach (['name' => 'name', 'email' => 'email', 'role' => 'main role', 'file_number' => OrgType::idWord()] as $field => $label) {
            if ((string) $staff->{$field} !== (string) $data[$field]) {
                $changes[] = "{$label}: ".($staff->{$field} ?: '–').' → '.($data[$field] ?: '–');
            }
        }
        if ((bool) $staff->is_active !== $active) {
            $changes[] = $active ? 'reactivated' : 'deactivated';
        }

        $staff->forceFill($data + ['is_active' => $active])->save();
        array_push($changes, ...$this->rightChanges($before, $staff));

        if (! $active) {
            $this->endSessions($staff);
        }
        if ($changes) {
            StaffLog::record($staff->id, 'updated', implode('; ', $changes));
        }

        return redirect()->route('admin.staff.index')->with('status', "{$staff->name} saved.");
    }

    public function deactivate(Request $request, User $staff): RedirectResponse
    {
        if ($staff->id === $request->user()->id) {
            return back()->with('error', 'You cannot deactivate your own account.');
        }
        $this->guardLastSuperAdmin($staff, [], false);

        $staff->forceFill(['is_active' => false])->save();
        $this->endSessions($staff);
        StaffLog::record($staff->id, 'deactivated', $staff->name);

        return back()->with('status', "{$staff->name} deactivated and signed out.");
    }

    public function reactivate(User $staff): RedirectResponse
    {
        $staff->forceFill(['is_active' => true])->save();
        StaffLog::record($staff->id, 'reactivated', $staff->name);

        return back()->with('status', "{$staff->name} reactivated.");
    }

    public function resetPassword(Request $request, User $staff): RedirectResponse
    {
        if ($staff->id === $request->user()->id) {
            return back()->with('error', 'To change your own password, use your account page (click your name at the top).');
        }

        $temporary = $this->temporaryPassword();
        $staff->forceFill(['password' => Hash::make($temporary), 'must_change_password' => true])->save();
        $this->endSessions($staff);
        StaffLog::record($staff->id, 'password_reset', $staff->name);

        return $this->flashCredentials($staff, $temporary, 'reset');
    }

    /** For someone who lost their phone and recovery codes. */
    public function resetTwoStep(Request $request, User $staff): RedirectResponse
    {
        if ($staff->id === $request->user()->id) {
            return back()->with('error', 'To set up your own again, use your account page (click your name at the top).');
        }

        $staff->forgetTwoFactor();
        $this->endSessions($staff);
        StaffLog::record($staff->id, 'two_step_reset', $staff->name);

        return back()->with('status', "{$staff->name}'s two-step sign-in is off and they are signed out.".($staff->mustHaveTwoFactor() ? ' They set it up again when they next sign in.' : ''));
    }

    // ---- Helpers ----

    private function flashCredentials(User $user, string $temporary, string $context): RedirectResponse
    {
        return redirect()->route('admin.staff.credentials')->with('credentials', [
            'name' => $user->name, 'email' => $user->email, 'password' => $temporary, 'context' => $context,
        ]);
    }

    private function validated(Request $request, ?User $staff = null): array
    {
        $request->merge(['file_number' => strtoupper(trim((string) $request->input('file_number')))]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($staff?->id)],
            'role' => ['required', Rule::in(array_map(fn ($r) => $r->value, StaffRole::choicesFor($staff?->role, ...($staff?->extra_roles ?? []))))],
            'extra_roles' => ['array'],
            'extra_roles.*' => [Rule::in(array_map(fn ($r) => $r->value, StaffRole::choicesFor($staff?->role, ...($staff?->extra_roles ?? []))))],
            'rights' => ['array'],
            'rights.*' => ['nullable', Rule::in(['give', 'take'])],
            'file_number' => ['nullable', 'string', 'max:30', 'regex:/^[A-Z0-9][A-Z0-9\/\-\. ]*$/', Rule::unique('users', 'file_number')->ignore($staff?->id)],
        ], [
            'email.unique' => 'Another account already uses this email address.',
            'file_number.unique' => 'Another account already has this '.OrgType::idWord().'.',
            'file_number.regex' => 'That '.OrgType::idWord().' has characters that are not allowed.',
        ]);

        $data['file_number'] = $data['file_number'] ?: null;
        $data['email'] = strtolower(trim($data['email']));
        $data['extra_roles'] = array_values(array_unique(array_diff($data['extra_roles'] ?? [], [$data['role']]))) ?: null;
        $data['given_rights'] = $this->rightsMarked('give', $data['rights'] ?? [], $staff?->given_rights);
        $data['taken_rights'] = $this->rightsMarked('take', $data['rights'] ?? [], $staff?->taken_rights);
        unset($data['rights']);

        // A super admin has every right, so there is nothing to give or take
        if (in_array(StaffRole::SuperAdmin->value, [$data['role'], ...($data['extra_roles'] ?? [])], true)) {
            $data['given_rights'] = $data['taken_rights'] = null;
        }

        return $data;
    }

    /**
     * The rights marked to give or take. Those the organisation does not use now are not on the form, so
     * they stay as they were.
     *
     * @param  array<string, ?string>  $marks
     * @param  list<string>|null  $current
     * @return list<string>|null
     */
    private function rightsMarked(string $mark, array $marks, ?array $current): ?array
    {
        $rights = array_filter(StaffRight::cases(), fn (StaffRight $right) => $right->isAvailable()
            ? ($marks[$right->value] ?? null) === $mark
            : in_array($right->value, $current ?? [], true));

        return array_values(array_map(fn (StaffRight $right) => $right->value, $rights)) ?: null;
    }

    /**
     * What changed in a person's other roles and rights, in words for the log.
     *
     * @return list<string>
     */
    private function rightChanges(User $before, User $after): array
    {
        $changes = [];
        $words = [
            'extra_roles' => ['role added', 'role removed', StaffRole::class],
            'given_rights' => ['right given', 'right no longer given', StaffRight::class],
            'taken_rights' => ['right taken away', 'right no longer taken away', StaffRight::class],
        ];

        foreach ($words as $field => [$added, $removed, $enum]) {
            [$old, $new] = [$before->{$field} ?? [], $after->{$field} ?? []];
            foreach ([$added => array_diff($new, $old), $removed => array_diff($old, $new)] as $what => $values) {
                if ($values !== []) {
                    $changes[] = $what.': '.implode(', ', array_map(fn (string $value) => $enum::tryFrom($value)?->label() ?? $value, $values));
                }
            }
        }

        return $changes;
    }

    /**
     * There must always be at least one active super admin.
     *
     * @param  list<?string>  $newRoles
     */
    private function guardLastSuperAdmin(User $staff, array $newRoles, bool $willBeActive): void
    {
        $losesPower = $staff->hasStaffRole(StaffRole::SuperAdmin) && (! in_array(StaffRole::SuperAdmin->value, $newRoles, true) || ! $willBeActive);

        if ($losesPower && ! User::withRole(StaffRole::SuperAdmin)->where('is_active', true)->where('id', '!=', $staff->id)->exists()) {
            throw ValidationException::withMessages(['role' => 'This is the only active super admin. Make someone else a super admin first.']);
        }
    }

    /** Sign a person out everywhere (works when sessions are kept in the database, the Laravel default). */
    private function endSessions(User $user): void
    {
        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }
    }

    /** 12 characters with capitals, lower case and digits, without look-alike characters. */
    private function temporaryPassword(): string
    {
        $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789'];
        $chars = [];

        foreach ($sets as $set) {
            for ($i = 0; $i < 3; $i++) {
                $chars[] = $set[random_int(0, strlen($set) - 1)];
            }
        }

        $all = implode('', $sets);
        for ($i = 0; $i < 3; $i++) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }

        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }
}
