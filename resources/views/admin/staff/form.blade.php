@extends('layouts.staff')

@section('title', $mode === 'create' ? 'New account' : 'Manage account')

@php
    $input = 'field disabled:opacity-60';
    $label = 'field-label';
    $hint = 'mt-1 text-xs text-slate-500 dark:text-slate-400';
    $card = 'panel';
    $isSelf = $isSelf ?? false;
    $action = $mode === 'create' ? route('admin.staff.store') : route('admin.staff.update', $staff);
    $mainRole = old('role', $staff->role);
    $extraRoles = old('_token') && ! $isSelf ? old('extra_roles', []) : ($staff->extra_roles ?? []);
    $choices = \App\Enums\StaffRole::choicesFor($staff->role, ...($staff->extra_roles ?? []));
    $marks = old('_token') && ! $isSelf ? old('rights', []) : array_fill_keys($staff->given_rights ?? [], 'give') + array_fill_keys($staff->taken_rights ?? [], 'take');
@endphp

@section('content')
<x-page-head :title="$mode === 'create' ? 'New account' : $staff->name" :subtitle="$mode === 'create' ? \App\Support\OrgType::caption('staff_new') : null" :back="route('admin.staff.index')" back-label="Staff accounts" />

<div class="grid grid-cols-1 items-start gap-5 lg:grid-cols-3">
    <section class="{{ $card }} lg:col-span-2">
        @if ($errors->any())
            <div class="mb-3 rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-800 dark:bg-red-950 dark:text-red-300" role="alert">
                <ul class="list-disc pl-5">@foreach (collect($errors->all())->unique()->take(5) as $m)<li>{{ $m }}</li>@endforeach</ul>
            </div>
        @endif

        <form method="POST" action="{{ $action }}">
            @csrf
            @if ($mode === 'edit') @method('PUT') @endif

            <label for="name" class="{{ $label }} !mt-0">Full name</label>
            <input id="name" name="name" value="{{ old('name', $staff->name) }}" required maxlength="255" class="{{ $input }}">

            <label for="email" class="{{ $label }}">Email (used to sign in)</label>
            <input id="email" name="email" type="email" value="{{ old('email', $staff->email) }}" required maxlength="255" class="{{ $input }}">

            <label for="role" class="{{ $label }}">Main role</label>
            <select id="role" name="role" required class="{{ $input }}" @disabled($isSelf)>
                @if ($mode === 'create')<option value="">Choose a role</option>@endif
                @foreach ($choices as $r)
                    <option value="{{ $r->value }}" @selected($mainRole === $r->value)>{{ $r->label() }}: {{ $r->description() }}</option>
                @endforeach
            </select>
            @if ($isSelf)<p class="{{ $hint }}">You cannot change your own roles or rights, or switch yourself off. Ask another super admin.</p>@endif

            <fieldset class="mt-4" @disabled($isSelf) data-extra-roles>
                <legend class="{{ $label }} !mt-0">Other roles (optional)</legend>
                <p class="{{ $hint }} !mt-0 mb-2">Tick any other role this person also has. They can do what all their roles allow.</p>
                <div class="grid grid-cols-1 gap-x-4 gap-y-2 sm:grid-cols-2">
                    @foreach ($choices as $r)
                        <label class="flex items-start gap-2 text-sm">
                            <input type="checkbox" name="extra_roles[]" value="{{ $r->value }}" @checked(in_array($r->value, $extraRoles, true)) class="mt-0.5 h-4 w-4 shrink-0 accent-blue-700">
                            <span>{{ $r->label() }}</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>

            <label for="file_number" class="{{ $label }}">{{ ucfirst(\App\Support\OrgType::idWord()) }} (optional)</label>
            <input id="file_number" name="file_number" value="{{ old('file_number', $staff->file_number) }}" maxlength="30" class="{{ $input }} uppercase">
            <p class="{{ $hint }}">Fill this in if the person could also be {{ \App\Support\OrgType::aPerson() }} in an exam. It stops them from running or invigilating an exam they are sitting.</p>

            @if ($mode === 'edit' && ! $isSelf)
                <label class="mt-4 flex items-center gap-2 text-sm">
                    <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $staff->is_active)) class="h-4 w-4 accent-blue-700">
                    <span>Active (an inactive person cannot sign in)</span>
                </label>
            @endif

            <fieldset class="mt-6 border-t border-slate-200 pt-5 dark:border-slate-700" @disabled($isSelf) data-rights>
                <legend class="sr-only">Rights</legend>
                <h2 class="text-lg font-semibold">Rights</h2>
                <p class="{{ $hint }} mb-3">Roles bring rights with them. Here you can give this person a right their roles do not have, or take one away. A right taken away stays away, whatever their roles say.</p>
                <p class="hidden rounded-lg bg-slate-100 px-3 py-2 text-sm dark:bg-slate-900" data-rights-all>A super admin has every right, so there is nothing to give or take away.</p>
                <ul class="divide-y divide-slate-200 dark:divide-slate-700" data-rights-list>
                    @foreach (\App\Enums\StaffRight::available() as $right)
                        <li class="flex flex-col gap-2 py-3 sm:flex-row sm:items-start sm:justify-between sm:gap-5">
                            <div class="min-w-0">
                                <label for="right-{{ $loop->index }}" class="text-sm font-semibold">{{ $right->label() }}</label>
                                <p class="{{ $hint }} !mt-0.5">{{ $right->description() }}@if ($right->needs()) Comes with "{{ $right->needs()->label() }}".@endif</p>
                            </div>
                            <select id="right-{{ $loop->index }}" name="rights[{{ $right->value }}]" class="field-sm w-full shrink-0 py-2 sm:w-52" data-right="{{ $right->value }}">
                                <option value="">As their roles say</option>
                                <option value="give" @selected(($marks[$right->value] ?? null) === 'give')>Give</option>
                                <option value="take" @selected(($marks[$right->value] ?? null) === 'take')>Take away</option>
                            </select>
                        </li>
                    @endforeach
                </ul>
            </fieldset>

            @if ($mode === 'create')
                <p class="mt-4 rounded-lg bg-slate-50 px-3 py-2 text-sm dark:bg-slate-900">A temporary password is generated and shown once. The person must choose their own password the first time they sign in.</p>
            @endif

            <button type="submit" class="mt-5 btn btn-primary px-6">{{ $mode === 'create' ? 'Create account' : 'Save changes' }}</button>
        </form>
    </section>

    @if ($mode === 'edit')
        <aside class="space-y-5">
            <section class="{{ $card }}">
                <h2 class="mb-2 text-lg font-semibold">Account</h2>
                <dl class="space-y-1.5 text-sm">
                    <div class="flex justify-between gap-3"><dt class="text-slate-500">Status</dt><dd class="font-semibold">{{ $staff->is_active ? 'Active' : 'Inactive' }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-slate-500">Last sign-in</dt><dd class="font-semibold">{{ $staff->last_login_at ? \Illuminate\Support\Carbon::parse($staff->last_login_at)->format('j M Y, g:i A') : 'Never' }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-slate-500">Password</dt><dd class="font-semibold">{{ $staff->must_change_password ? 'Must be changed' : 'Set by the person' }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-slate-500">Two-step sign-in</dt><dd class="font-semibold">{{ $staff->hasTwoFactor() ? 'On' : 'Off' }}</dd></div>
                </dl>
            </section>

            @unless ($isSelf)
                <section class="{{ $card }}">
                    <h2 class="mb-2 text-lg font-semibold">Actions</h2>
                    <form method="POST" action="{{ route('admin.staff.reset-password', $staff) }}" data-confirm="Reset this person’s password? They will be signed out and given a new temporary password.">
                        @csrf
                        <button class="w-full rounded-lg border border-slate-400 px-4 py-2 text-sm font-semibold hover:bg-slate-100 dark:hover:bg-slate-700">Reset password</button>
                    </form>

                    @if ($staff->hasTwoFactor())
                        <form method="POST" action="{{ route('admin.staff.reset-two-step', $staff) }}" class="mt-2" data-confirm="Reset this person’s two-step sign-in? Do it only when they ask you in person or on a call: until they set it up again, their password alone lets them in.">
                            @csrf
                            <button class="w-full rounded-lg border border-slate-400 px-4 py-2 text-sm font-semibold hover:bg-slate-100 dark:hover:bg-slate-700">Reset two-step sign-in (lost phone)</button>
                        </form>
                    @endif

                    @if ($staff->is_active)
                        <form method="POST" action="{{ route('admin.staff.deactivate', $staff) }}" class="mt-2" data-confirm="Deactivate this account? They will be signed out straight away.">
                            @csrf
                            <button class="w-full rounded-lg border border-red-400 px-4 py-2 text-sm font-semibold text-red-700 hover:bg-red-50 dark:text-red-400 dark:hover:bg-slate-700">Deactivate account</button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('admin.staff.reactivate', $staff) }}" class="mt-2">
                            @csrf
                            <button class="btn btn-good w-full">Reactivate account</button>
                        </form>
                    @endif
                    <p class="mt-3 text-xs text-slate-500 dark:text-slate-400">Accounts are deactivated, never deleted, so the record of who did what stays intact.</p>
                </section>
            @endunless
        </aside>
    @endif
</div>

<script>
    (() => {
        // Show what the chosen roles bring, beside each right
        const rights = @json(collect($choices)->mapWithKeys(fn ($r) => [$r->value => $r->isAvailable() ? array_map(fn ($right) => $right->value, $r->rights()) : []]));
        const role = document.getElementById('role');
        const extras = [...document.querySelectorAll('[data-extra-roles] input')];

        function refresh() {
            const roles = [role.value, ...extras.filter(box => box.checked).map(box => box.value)];
            const isSuperAdmin = roles.includes('super_admin');

            extras.forEach(box => {
                box.closest('label').classList.toggle('hidden', box.value === role.value);
                if (box.value === role.value) box.checked = false;
            });
            document.querySelector('[data-rights-all]').classList.toggle('hidden', !isSuperAdmin);
            document.querySelector('[data-rights-list]').classList.toggle('hidden', isSuperAdmin);
            document.querySelectorAll('[data-right]').forEach(select => {
                const has = roles.some(name => (rights[name] || []).includes(select.dataset.right));
                select.options[0].textContent = 'As their roles say: ' + (has ? 'yes' : 'no');
            });
        }

        [role, ...extras].forEach(field => field.addEventListener('change', refresh));
        refresh();
    })();
</script>
@endsection
