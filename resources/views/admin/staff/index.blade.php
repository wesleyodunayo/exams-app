@extends('layouts.staff')

@section('title', 'Staff accounts')

@php
    $card = 'panel';
    $input = 'field-sm py-2';
    $muted = 'text-slate-500 dark:text-slate-400';
    $mini = 'btn-mini';
    $roleStyles = [
        'super_admin' => 'bg-purple-100 text-purple-800 dark:bg-purple-900 dark:text-purple-200',
        'exam_officer' => 'bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200',
        'question_author' => 'bg-teal-100 text-teal-800 dark:bg-teal-900 dark:text-teal-200',
        'reviewer' => 'bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200',
        'invigilator' => 'bg-pink-100 text-pink-800 dark:bg-pink-900 dark:text-pink-200',
        'committee' => 'bg-slate-200 text-slate-800 dark:bg-slate-700 dark:text-slate-200',
    ];
    $actionLabels = ['created' => 'created', 'updated' => 'updated', 'deactivated' => 'deactivated', 'reactivated' => 'reactivated', 'password_reset' => 'reset the password of', 'password_changed' => 'changed their own password'];
@endphp

@section('content')
<x-page-head title="Staff accounts" :subtitle="\App\Support\OrgType::caption('staff')">
    <x-slot:actions><a href="{{ route('admin.staff.create') }}" class="btn btn-primary">New account</a></x-slot:actions>
</x-page-head>

<form method="GET" action="{{ route('admin.staff.index') }}" class="mb-4 grid grid-cols-1 gap-2 sm:grid-cols-5">
    <input type="search" name="q" value="{{ request('q') }}" placeholder="Search name, email or {{ \App\Support\OrgType::idWord() }}" class="{{ $input }} sm:col-span-2">
    <select name="role" class="{{ $input }}">
        <option value="">All roles</option>
        @foreach (\App\Enums\StaffRole::cases() as $r)<option value="{{ $r->value }}" @selected(request('role') === $r->value)>{{ $r->label() }}</option>@endforeach
        <option value="none" @selected(request('role') === 'none')>No role</option>
    </select>
    <select name="status" class="{{ $input }}">
        <option value="all" @selected($status === 'all')>Active and inactive</option>
        <option value="active" @selected($status === 'active')>Active only</option>
        <option value="inactive" @selected($status === 'inactive')>Inactive only</option>
    </select>
    <button class="btn btn-outline btn-sm">Filter</button>
</form>

<section class="{{ $card }}">
    <div class="overflow-x-auto">
        <table class="ledger w-full text-left text-sm">
            <thead>
                <tr class="border-b border-slate-200 text-xs font-semibold text-slate-500 dark:border-slate-700 dark:text-slate-400">
                    <th class="py-2 pr-2">Name</th><th class="px-2 py-2">Role</th><th class="hidden px-2 py-2 md:table-cell">{{ ucfirst(\App\Support\OrgType::idWord()) }}</th><th class="px-2 py-2">Status</th><th class="hidden px-2 py-2 md:table-cell">Last sign-in</th><th></th>
                </tr>
            </thead>
            <tbody>
            @foreach ($users as $u)
                @php
                    $roles = array_filter(array_map(fn ($r) => \App\Enums\StaffRole::tryFrom((string) $r), [$u->role, ...($u->extra_roles ?? [])]));
                    [$given, $taken] = [count($u->given_rights ?? []), count($u->taken_rights ?? [])];
                @endphp
                <tr class="border-b border-slate-200 dark:border-slate-700">
                    <td class="py-2.5 pr-2"><div class="font-semibold">{{ $u->name }}@if ($u->id === auth()->id()) <span class="text-xs font-normal {{ $muted }}">(you)</span>@endif</div><div class="text-xs {{ $muted }}">{{ $u->email }}</div></td>
                    <td class="px-2 py-2.5">
                        <div class="flex flex-wrap gap-1">
                            @forelse ($roles as $role)
                                <span class="inline-block whitespace-nowrap rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $roleStyles[$role->value] ?? '' }}">{{ $role->label() }}</span>
                            @empty
                                <span class="text-xs text-red-600">No role</span>
                            @endforelse
                        </div>
                        @if ($given || $taken)<div class="mt-1 text-xs {{ $muted }}">{{ implode(', ', array_filter([$given ? $given.' '.\Illuminate\Support\Str::plural('right', $given).' given' : null, $taken ? $taken.' '.\Illuminate\Support\Str::plural('right', $taken).' taken away' : null])) }}</div>@endif
                    </td>
                    <td class="hidden px-2 py-2.5 font-mono md:table-cell text-xs">{{ $u->file_number ?? '–' }}</td>
                    <td class="px-2 py-2.5">
                        @if ($u->is_active)<span class="text-emerald-700 dark:text-emerald-400">Active</span>@else<span class="text-slate-500">Inactive</span>@endif
                        @if ($u->must_change_password)<div class="text-xs text-amber-700 dark:text-amber-400">Must set a new password</div>@endif
                    </td>
                    <td class="hidden px-2 py-2.5 text-xs md:table-cell {{ $muted }}">{{ $u->last_login_at ? \Illuminate\Support\Carbon::parse($u->last_login_at)->diffForHumans() : 'Never' }}</td>
                    <td class="py-2.5 pl-2 text-right"><a href="{{ route('admin.staff.edit', $u) }}" class="{{ $mini }}">Manage</a></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $users->links() }}</div>
</section>

<section class="{{ $card }} mt-5">
    <h2 class="mb-2 text-lg font-semibold">Recent activity</h2>
    @if ($log->isEmpty())
        <p class="text-sm {{ $muted }}">Nothing yet.</p>
    @else
        <ul class="space-y-1.5 text-sm">
            @foreach ($log as $entry)
                <li class="flex flex-wrap gap-x-2">
                    <span class="{{ $muted }}">{{ $entry->created_at->format('j M, g:i A') }}</span>
                    <b>{{ $entry->actor?->name ?? 'System' }}</b>
                    <span>{{ $actionLabels[$entry->action] ?? $entry->action }}</span>
                    @if ($entry->action !== 'password_changed')<b>{{ $entry->target?->name ?? '–' }}</b>@endif
                    @if ($entry->detail && $entry->action === 'updated')<span class="{{ $muted }}">· {{ $entry->detail }}</span>@endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
@endsection
