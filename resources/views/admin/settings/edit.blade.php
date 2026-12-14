@extends('layouts.staff')

@section('title', 'System settings')

@php $muted = 'text-slate-600 dark:text-slate-300'; @endphp

@section('content')
<x-page-head title="System settings" subtitle="The rules the whole system follows. Each has a standard value and a range it must stay inside. Every change is recorded in the audit log." />

<x-form-errors />

<form method="POST" action="{{ route('admin.settings.update') }}" id="settings-form">
    @csrf
    @method('PUT')

    <div class="max-w-3xl space-y-6">
        @foreach ($groups as $group)
            <x-form-section :title="$group['title']" :hint="$group['text']">
                <div class="-my-2 divide-y divide-slate-200 dark:divide-slate-700">
                    @foreach ($group['items'] as $item)
                        @php($isSwitch = $item['min'] === 0 && $item['max'] === 1)
                        <div class="grid grid-cols-1 gap-x-6 gap-y-2 py-4 sm:grid-cols-[1fr_11rem]">
                            <div>
                                <label for="{{ $item['field'] }}" class="font-semibold">{{ $item['label'] }}</label>
                                @if ($item['help'])<p class="text-sm {{ $muted }}">{{ $item['help'] }}</p>@endif
                                <p class="mt-1 text-xs {{ $muted }}">
                                    @if ($isSwitch)
                                        Standard: {{ $item['default'] ? 'on' : 'off' }}
                                    @else
                                        Standard: {{ $item['default'] }} {{ $item['unit'] }} · allowed {{ $item['min'] }} to {{ $item['max'] }}
                                    @endif
                                    @if ($item['changed'] && $item['row'])<span class="chip chip-warn ml-1.5 align-middle">Changed</span> by {{ $item['row']->updatedBy?->name ?? 'someone' }}, {{ $item['row']->updated_at->format('j M Y') }}@endif
                                </p>
                            </div>
                            @if ($isSwitch)
                            <div class="flex items-center gap-3 sm:justify-end">
                                <input type="hidden" name="{{ $item['field'] }}" value="0">
                                <input id="{{ $item['field'] }}" name="{{ $item['field'] }}" type="checkbox" value="1" role="switch" class="switch"
                                       @checked((int) old($item['field'], $item['value']) === 1)
                                       onchange="this.nextElementSibling.textContent = this.checked ? 'On' : 'Off'">
                                <span class="w-16 text-sm font-semibold">{{ (int) old($item['field'], $item['value']) === 1 ? 'On' : 'Off' }}</span>
                            </div>
                            @else
                            <div class="flex items-center gap-2 sm:justify-end">
                                <input id="{{ $item['field'] }}" name="{{ $item['field'] }}" type="number" inputmode="numeric" min="{{ $item['min'] }}" max="{{ $item['max'] }}" step="1" required
                                       value="{{ old($item['field'], $item['value']) }}" class="field-sm w-24 text-right tabular-nums">
                                <span class="w-16 text-sm {{ $muted }}">{{ $item['unit'] }}</span>
                            </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </x-form-section>
        @endforeach
    </div>

    <div class="formbar flex flex-wrap items-center gap-3">
        <button type="submit" class="btn btn-primary px-7 py-3">Save settings</button>
        @if ($anyChanged)
            <button type="submit" form="reset-form" class="btn btn-neutral py-3" onclick="return confirm('Put every setting back to its standard value?')">Back to standard values</button>
        @endif
    </div>
</form>

<form method="POST" action="{{ route('admin.settings.reset') }}" id="reset-form">@csrf</form>

<div class="mt-8 max-w-3xl" data-backup-panel>
    <x-form-section title="Backups" hint="A full copy of the results, candidates, applications, questions and staff accounts, encrypted with the backup password.">
        @if (\App\Support\DatabaseBackup::isConfigured())
            <p class="text-sm {{ $muted }}">Download one after every exam and keep it off this server, for example on the office computer and a flash drive. The file can only be opened with the backup password, using <code>php artisan exams:restore</code>.</p>
            <p class="mt-1 text-sm {{ $muted }}">
                @if (filled(config('backup.token')))
                    A copy is also fetched every night and kept on GitHub for 30 days (Actions tab, "Nightly backup").
                @else
                    Nightly copies are off. Set BACKUP_TOKEN on the server and on GitHub to turn them on.
                @endif
            </p>
            <form method="POST" action="{{ route('admin.backup.download') }}" class="mt-4">
                @csrf
                <button type="submit" class="btn btn-outline">Download a backup</button>
            </form>
        @else
            <p class="text-sm font-semibold text-amber-800 dark:text-amber-300">Backups are not set up yet.</p>
            <p class="mt-1 text-sm {{ $muted }}">Set BACKUP_PASSWORD on the server (at least {{ \App\Support\DatabaseBackup::MIN_PASSWORD_LENGTH }} characters) and keep a copy of it somewhere safe. Without it, no backup can be opened.</p>
        @endif
    </x-form-section>
</div>
@endsection
