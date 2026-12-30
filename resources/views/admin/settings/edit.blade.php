@extends('layouts.staff')

@section('title', 'System settings')

@php
    $muted = 'text-slate-600 dark:text-slate-300';
    $changedCount = $groups->sum(fn (array $group) => $group['items']->where('changed', true)->count());
    $settingCount = $groups->sum(fn (array $group) => $group['items']->count());
    $isSwitch = fn (array $item) => $item['min'] === 0 && $item['max'] === 1;
    $sections = $groups->map(fn (array $group, string $key) => ['id' => 'group-'.$key, 'title' => $group['title'], 'changed' => $group['items']->where('changed', true)->count()])->values()
        ->push(['id' => 'backups', 'title' => 'Backups', 'changed' => 0]);
@endphp

@section('content')
<x-page-head title="System settings" :subtitle="\App\Support\OrgType::caption('settings')" />

<x-form-errors />

<div class="lg:grid lg:grid-cols-[13rem_minmax(0,1fr)] lg:gap-10">
    {{-- Where each group is: a sticky list on wide screens, a row of chips on small ones --}}
    <nav aria-label="Settings sections" class="mb-6 lg:mb-0">
        <ul class="flex gap-2 overflow-x-auto pb-1 lg:sticky lg:top-24 lg:flex-col lg:gap-0.5 lg:overflow-visible lg:pb-0" data-settings-nav>
            @foreach ($sections as $section)
                <li class="shrink-0">
                    <a href="#{{ $section['id'] }}" data-nav-for="{{ $section['id'] }}"
                       class="flex items-center justify-between gap-3 rounded-full border border-slate-200 bg-white px-3.5 py-1.5 text-sm font-semibold text-slate-700 hover:border-blue-300 hover:text-blue-700 lg:rounded-lg lg:border-transparent lg:bg-transparent lg:px-3 lg:py-2 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200 dark:hover:text-blue-300 lg:dark:border-transparent lg:dark:bg-transparent">
                        <span>{{ $section['title'] }}</span>
                        @if ($section['changed'])
                            <span class="grid h-5 min-w-5 place-items-center rounded-full bg-amber-100 px-1.5 text-xs font-bold text-amber-800 dark:bg-amber-900/60 dark:text-amber-200" title="{{ $section['changed'] }} changed from the standard">{{ $section['changed'] }}</span>
                        @endif
                    </a>
                </li>
            @endforeach
        </ul>
    </nav>

    <div class="min-w-0 max-w-3xl">
        {{-- Find a setting, and how many are not the standard --}}
        <div class="panel mb-6 flex flex-wrap items-center gap-x-5 gap-y-3 !py-4">
            <div class="relative min-w-56 flex-1">
                <svg viewBox="0 0 24 24" class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <input type="search" placeholder="Find a setting, for example PIN or password" aria-label="Find a setting" class="field-sm w-full !py-2 !pl-9" data-settings-search>
            </div>
            <p class="text-sm {{ $muted }}" data-settings-summary>
                {{ $settingCount }} settings ·
                @if ($changedCount)
                    <span class="font-semibold text-amber-800 dark:text-amber-300">{{ $changedCount }} not at the standard value</span>
                @else
                    all at the standard values
                @endif
            </p>
        </div>

        <p class="panel mb-6 hidden text-sm {{ $muted }}" data-settings-none>No setting matches. Try another word.</p>

        <form method="POST" action="{{ route('admin.settings.update') }}" id="settings-form">
            @csrf
            @method('PUT')

            <div class="space-y-6">
                @foreach ($groups as $groupKey => $group)
                    <section id="group-{{ $groupKey }}" class="panel scroll-mt-24" data-settings-group>
                        <h2 class="font-display text-xl font-bold">{{ $group['title'] }}</h2>
                        <p class="mt-1 max-w-prose text-sm {{ $muted }}">{{ $group['text'] }}</p>

                        @if ($groupKey === 'features')
                            {{-- Features: one card each, switched on or off --}}
                            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                                @foreach ($group['items'] as $item)
                                    @php $on = (int) old($item['field'], $item['value']) === 1; @endphp
                                    <label for="{{ $item['field'] }}" data-setting data-default="{{ $item['default'] }}" data-search="{{ strtolower($item['label'].' '.$item['help']) }}"
                                           class="flex cursor-pointer flex-col gap-2 rounded-xl border p-4 transition-colors has-[:checked]:border-blue-300 has-[:checked]:bg-blue-50/60 dark:has-[:checked]:border-blue-800 dark:has-[:checked]:bg-blue-950/30 {{ $item['changed'] ? 'border-amber-300 dark:border-amber-700' : 'border-slate-200 dark:border-slate-700' }}">
                                        <span class="flex items-start justify-between gap-3">
                                            <span class="font-semibold leading-snug">{{ $item['label'] }}</span>
                                            <input type="hidden" name="{{ $item['field'] }}" value="0">
                                            <input id="{{ $item['field'] }}" name="{{ $item['field'] }}" type="checkbox" value="1" role="switch" class="switch mt-0.5" data-initial="{{ $on ? 1 : 0 }}" @checked($on)>
                                        </span>
                                        @if ($item['help'])<span class="text-sm {{ $muted }}">{{ $item['help'] }}</span>@endif
                                        <span class="mt-auto pt-1 text-xs {{ $muted }}">
                                            <b class="font-semibold" data-switch-word>{{ $on ? 'On' : 'Off' }}</b> · standard {{ $item['default'] ? 'on' : 'off' }}
                                            @if ($item['changed'] && $item['row'])<br><span class="chip chip-warn mt-1.5">Changed</span> by {{ $item['row']->updatedBy?->name ?? 'someone' }}, {{ $item['row']->updated_at->format('j M Y') }}@endif
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                        @else
                            <div class="mt-3 divide-y divide-slate-200 dark:divide-slate-700">
                                @foreach ($group['items'] as $item)
                                    <div data-setting data-default="{{ $item['default'] }}" data-search="{{ strtolower($item['label'].' '.$item['help'].' '.$item['unit']) }}"
                                         class="grid grid-cols-1 gap-x-6 gap-y-2 border-l-2 py-4 pl-3 sm:grid-cols-[1fr_auto] {{ $item['changed'] ? 'border-l-amber-400 dark:border-l-amber-600' : 'border-l-transparent' }}">
                                        <div>
                                            <label for="{{ $item['field'] }}" class="font-semibold">{{ $item['label'] }}</label>
                                            @if ($item['help'])<p class="text-sm {{ $muted }}">{{ $item['help'] }}</p>@endif
                                            <p class="mt-1 text-xs {{ $muted }}">
                                                @if ($isSwitch($item))
                                                    Standard: {{ $item['default'] ? 'on' : 'off' }}
                                                @else
                                                    Standard: {{ $item['default'] }} {{ $item['unit'] }} · allowed {{ $item['min'] }} to {{ $item['max'] }}
                                                @endif
                                                @if ($item['changed'] && $item['row'])
                                                    <span class="chip chip-warn ml-1.5 align-middle">Changed</span> by {{ $item['row']->updatedBy?->name ?? 'someone' }}, {{ $item['row']->updated_at->format('j M Y') }}
                                                @endif
                                            </p>
                                        </div>
                                        <div class="flex flex-col items-start gap-1.5 sm:items-end">
                                            @if ($isSwitch($item))
                                                @php $on = (int) old($item['field'], $item['value']) === 1; @endphp
                                                <div class="flex items-center gap-3">
                                                    <input type="hidden" name="{{ $item['field'] }}" value="0">
                                                    <input id="{{ $item['field'] }}" name="{{ $item['field'] }}" type="checkbox" value="1" role="switch" class="switch" data-initial="{{ $on ? 1 : 0 }}" @checked($on)>
                                                    <span class="w-8 text-sm font-semibold" data-switch-word>{{ $on ? 'On' : 'Off' }}</span>
                                                </div>
                                            @else
                                                <div class="flex items-center gap-2">
                                                    <input id="{{ $item['field'] }}" name="{{ $item['field'] }}" type="number" inputmode="numeric" min="{{ $item['min'] }}" max="{{ $item['max'] }}" step="1" required
                                                           value="{{ old($item['field'], $item['value']) }}" data-initial="{{ $item['value'] }}" class="field-sm w-24 text-right tabular-nums">
                                                    <span class="w-20 text-sm {{ $muted }}">{{ \Illuminate\Support\Str::before($item['unit'], ' (') }}</span>
                                                </div>
                                            @endif
                                            <button type="button" class="hidden text-xs font-semibold text-blue-700 hover:underline dark:text-blue-300" data-use-standard>Use the standard</button>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </section>
                @endforeach
            </div>

            <div class="formbar flex flex-wrap items-center gap-3 lg:!mx-0 lg:mb-3 lg:rounded-xl lg:border lg:!px-4 lg:shadow-sm">
                <button type="submit" class="btn btn-primary px-5 py-2.5 sm:px-7 sm:py-3">Save settings</button>
                @if ($anyChanged)
                    <button type="submit" form="reset-form" class="btn btn-neutral py-2.5 sm:py-3" data-confirm="Put every setting back to its standard value?">Back to standard values</button>
                @endif
                <span class="text-sm font-semibold text-amber-800 dark:text-amber-300" aria-live="polite" data-unsaved></span>
            </div>
        </form>

        <form method="POST" action="{{ route('admin.settings.reset') }}" id="reset-form">@csrf</form>

        <section id="backups" class="panel mt-8 scroll-mt-24" data-backup-panel>
            <h2 class="font-display text-xl font-bold">Backups</h2>
            <p class="mt-1 max-w-prose text-sm {{ $muted }}">A full copy of the results, {{ \App\Support\OrgType::people() }}, applications, questions and staff accounts, encrypted with the backup password.</p>

            <div class="mt-4 rounded-xl border border-slate-200 p-4 dark:border-slate-700">
                @if (\App\Support\DatabaseBackup::isConfigured())
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div class="min-w-0 max-w-prose">
                            <p class="font-semibold">Download a copy</p>
                            <p class="mt-1 text-sm {{ $muted }}">Do it after every exam and keep it off this server, for example on the office computer and a flash drive. The file can only be opened with the backup password, using <code>php artisan exams:restore</code>.</p>
                            <p class="mt-2 text-sm">
                                @if (filled(config('backup.token')))
                                    <span class="chip chip-good">Nightly copies on</span> <span class="{{ $muted }}">kept on GitHub for 30 days (Actions tab, "Nightly backup").</span>
                                @else
                                    <span class="chip chip-muted">Nightly copies off</span> <span class="{{ $muted }}">Set BACKUP_TOKEN on the server and on GitHub to turn them on.</span>
                                @endif
                            </p>
                        </div>
                        <form method="POST" action="{{ route('admin.backup.download') }}">
                            @csrf
                            <button type="submit" class="btn btn-outline">Download a backup</button>
                        </form>
                    </div>
                @else
                    <p class="font-semibold text-amber-800 dark:text-amber-300">Backups are not set up yet.</p>
                    <p class="mt-1 text-sm {{ $muted }}">Set BACKUP_PASSWORD on the server (at least {{ \App\Support\DatabaseBackup::MIN_PASSWORD_LENGTH }} characters) and keep a copy of it somewhere safe. Without it, no backup can be opened.</p>
                @endif
            </div>

            <details class="group mt-4 rounded-xl border border-red-200 dark:border-red-900" @if ($errors->hasAny(['backup', 'backup_password', 'confirm'])) open @endif data-restore-backup>
                <summary class="flex cursor-pointer list-none items-center justify-between gap-3 p-4 font-semibold">
                    Restore from a backup
                    <svg viewBox="0 0 24 24" class="h-4 w-4 transition-transform group-open:rotate-180" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                </summary>
                <div class="border-t border-red-200 p-4 dark:border-red-900">
                    <div class="rounded-lg bg-red-50 px-4 py-3 text-sm text-red-900 dark:bg-red-950 dark:text-red-200">
                        <p class="font-semibold">This replaces everything on this site with what is in the backup.</p>
                        <p class="mt-1">Use it to bring an exam's results back from the exam-hall server. Anything changed here after that backup was taken from this site is lost, so download a backup of this site first.</p>
                    </div>
                    <form method="POST" action="{{ route('admin.backup.restore') }}" enctype="multipart/form-data" class="mt-4 grid max-w-lg grid-cols-1 gap-3" data-restore-form>
                        @csrf
                        <div>
                            <label for="backup" class="field-label">Backup file (.esbackup)</label>
                            <input id="backup" name="backup" type="file" accept=".esbackup" required class="field">
                            @error('backup')<p class="mt-1 text-sm text-red-700 dark:text-red-400">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="backup_password" class="field-label">Backup password</label>
                            <input id="backup_password" name="backup_password" type="password" required autocomplete="off" class="field">
                            @error('backup_password')<p class="mt-1 text-sm text-red-700 dark:text-red-400">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="confirm" class="field-label">Type REPLACE to confirm</label>
                            <input id="confirm" name="confirm" required autocomplete="off" class="field">
                            @error('confirm')<p class="mt-1 text-sm text-red-700 dark:text-red-400">{{ $message }}</p>@enderror
                        </div>
                        <div><button type="submit" class="btn btn-danger">Replace all data with this backup</button></div>
                    </form>
                </div>
            </details>
        </section>
    </div>
</div>

<script>
(() => {
    const form = document.getElementById('settings-form');
    const settings = [...document.querySelectorAll('[data-setting]')];
    const valueOf = input => input.type === 'checkbox' ? (input.checked ? '1' : '0') : input.value;
    const control = row => row.querySelector('input[data-initial]');
    const unsaved = document.querySelector('[data-unsaved]');

    // Unsaved changes, the On/Off word, and "Use the standard" where a value is not the standard
    const refresh = () => {
        let count = 0;
        settings.forEach(row => {
            const input = control(row);
            const value = valueOf(input);
            if (value !== input.dataset.initial) count++;
            const word = row.querySelector('[data-switch-word]');
            if (word) word.textContent = input.checked ? 'On' : 'Off';
            const standard = row.querySelector('[data-use-standard]');
            if (standard) standard.classList.toggle('hidden', value === row.dataset.default);
        });
        unsaved.textContent = count ? (count === 1 ? '1 unsaved change' : count + ' unsaved changes') : '';
        form.dataset.dirty = count ? '1' : '';
    };
    form.addEventListener('input', refresh);
    form.addEventListener('change', refresh);
    document.querySelectorAll('[data-use-standard]').forEach(button => button.addEventListener('click', () => {
        const row = button.closest('[data-setting]');
        const input = control(row);
        if (input.type === 'checkbox') { input.checked = row.dataset.default === '1'; } else { input.value = row.dataset.default; }
        refresh();
        input.focus();
    }));
    refresh();

    // Warn before leaving with unsaved changes
    [form, document.getElementById('reset-form')].forEach(f => f.addEventListener('submit', () => { form.dataset.dirty = ''; }));
    window.addEventListener('beforeunload', event => { if (form.dataset.dirty) { event.preventDefault(); } });

    // Find a setting
    const search = document.querySelector('[data-settings-search]');
    const none = document.querySelector('[data-settings-none]');
    search.addEventListener('input', () => {
        const words = search.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
        let shown = 0;
        settings.forEach(row => {
            const match = words.every(word => row.dataset.search.includes(word));
            row.classList.toggle('hidden', !match);
            if (match) shown++;
        });
        document.querySelectorAll('[data-settings-group]').forEach(group => {
            group.classList.toggle('hidden', !group.querySelector('[data-setting]:not(.hidden)'));
        });
        document.querySelectorAll('[data-sample-panel], [data-backup-panel]').forEach(panel => panel.classList.toggle('hidden', words.length > 0));
        none.classList.toggle('hidden', shown > 0);
    });

    // Restoring takes a while: say so, and stop a second press
    document.querySelector('[data-restore-form]')?.addEventListener('submit', event => {
        const button = event.target.querySelector('button[type=submit]');
        button.disabled = true;
        button.textContent = 'Restoring… do not close this page';
    });

    // Mark the section being read in the list
    const links = new Map([...document.querySelectorAll('[data-nav-for]')].map(a => [a.dataset.navFor, a]));
    const active = ['lg:bg-blue-50!', 'lg:text-blue-800!', 'lg:dark:bg-blue-950/50!', 'lg:dark:text-blue-200!', 'border-blue-300!'];
    const observer = new IntersectionObserver(entries => {
        entries.filter(e => e.isIntersecting).forEach(entry => {
            links.forEach(link => { link.classList.remove(...active); link.removeAttribute('aria-current'); });
            const link = links.get(entry.target.id);
            if (link) { link.classList.add(...active); link.setAttribute('aria-current', 'true'); }
        });
    }, { rootMargin: '-20% 0px -70% 0px' });
    links.forEach((_, id) => { const el = document.getElementById(id); if (el) observer.observe(el); });
})();
</script>
@endsection
