@extends('layouts.staff')

@section('title', 'Live view · '.$sitting->name)

@section('content')
<x-page-head :title="'Live view · '.$sitting->exam->title" :subtitle="$sitting->name.($sitting->venue ? ' · '.$sitting->venue : '').' · '.$sitting->starts_at->format('D j M, g:i A').' to '.$sitting->ends_at->format('g:i A')" :back="route('invigilator.sittings.show', $sitting)" back-label="Check-in">
    <x-slot:actions>
        <label class="flex items-center gap-2 text-sm font-semibold"><input type="checkbox" id="live-attention" class="h-5 w-5 accent-blue-700"> Only those who need attention</label>
    </x-slot:actions>
</x-page-head>

<p class="mb-4 text-sm text-slate-600 dark:text-slate-300" aria-live="polite">
    <span id="live-updated">Updated {{ now()->format('g:i:s A') }}</span>. This page updates itself every {{ \App\Services\LiveSitting::REFRESH_SECONDS }} seconds.
    "No contact" means the {{ \App\Support\OrgType::person() }}'s exam page has not checked in for {{ \App\Services\LiveSitting::QUIET_AFTER_SECONDS }} seconds: walk over and look at their computer.
</p>

<div id="live-board" data-chart-still data-url="{{ route('invigilator.sittings.live.board', $sitting) }}">
    @include('invigilator.partials.live-board')
</div>

<script>
    (() => {
        const board = document.getElementById('live-board');
        const updated = document.getElementById('live-updated');
        const attention = document.getElementById('live-attention');

        const clock = s => {
            const h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), sec = String(s % 60).padStart(2, '0');
            return h ? `${h}:${String(m).padStart(2, '0')}:${sec}` : `${m}:${sec}`;
        };

        const filter = () => board.querySelectorAll('[data-state]').forEach(row => {
            row.hidden = attention.checked && !['quiet', 'away'].includes(row.dataset.state);
        });

        async function refresh() {
            if (document.hidden) {
                return;
            }
            try {
                const response = await fetch(board.dataset.url, { headers: { Accept: 'text/html' }, credentials: 'same-origin' });
                // Signed out, or no longer allowed: let the full page show why
                if (response.redirected || [401, 403, 419].includes(response.status)) {
                    location.reload();
                    return;
                }
                if (!response.ok) {
                    throw new Error(response.status);
                }
                board.innerHTML = await response.text();
                board.dispatchEvent(new CustomEvent('ems:content', { bubbles: true }));
                filter();
                updated.textContent = 'Updated ' + new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit' });
            } catch {
                updated.textContent = 'Could not update just now. Trying again';
            }
        }

        // Between updates the clocks count down here
        setInterval(() => board.querySelectorAll('[data-seconds]').forEach(el => {
            const left = Math.max(0, Number(el.dataset.seconds) - 1);
            el.dataset.seconds = left;
            el.textContent = clock(left);
        }), 1000);

        setInterval(refresh, {{ \App\Services\LiveSitting::REFRESH_SECONDS * 1000 }});
        document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
        attention.addEventListener('change', filter);
    })();
</script>
@endsection
