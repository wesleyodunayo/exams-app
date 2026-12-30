{{-- What a candidate did during the exam: time away from the tab, events, photos and sound clips.
     Takes attempt, result, absences, events, snapshots, soundClips, and the routes that serve the photos and clips. --}}
@php $muted = 'text-slate-500 dark:text-slate-400'; @endphp
<aside class="panel">
    <h2 class="mb-2 text-lg font-semibold">Activity</h2>
    @if (count($absences))
        <h3 class="mb-1 text-sm font-semibold">Time away from the tab <span class="font-normal {{ $muted }}">(timed by the server)</span></h3>
        <p class="mb-2 text-sm" data-away-total>Away {{ count($absences) }} {{ count($absences) === 1 ? 'time' : 'times' }}, {{ \App\Services\TabAwayService::duration(array_sum(array_column($absences, 'seconds'))) }} in all.</p>
        <ul class="mb-4 space-y-1 text-sm">
            @foreach ($absences as $a)
                <li class="flex justify-between gap-3"><span>{{ $a['from']->format('g:i:s A') }}</span><span class="tabular-nums {{ ($result?->penalty_rule && $a['seconds'] > $result->penalty_rule['allowed_seconds']) ? 'font-bold text-amber-700 dark:text-amber-400' : $muted }}">{{ \App\Services\TabAwayService::duration($a['seconds']) }}</span></li>
            @endforeach
        </ul>
    @endif
    @if ($events->isEmpty())
        <p class="text-sm {{ $muted }}">Nothing recorded.</p>
    @else
        <ul class="space-y-1.5 text-sm">
            @foreach ($events as $e)
                <li class="flex justify-between gap-3"><span>{{ str_replace('_', ' ', $e->event_type) }}</span><span class="{{ $muted }}">{{ $e->created_at->format('g:i:s A') }}</span></li>
            @endforeach
        </ul>
    @endif
    <p class="mt-3 text-xs {{ $muted }}">Leaving the tab is recorded for review. It changes a score only through a tab-away penalty or marks staff take off, both shown on this page when there are any.</p>

    @if ($snapshots->isNotEmpty() || $attempt->camera)
        <h3 class="mb-2 mt-5 text-sm font-semibold" id="photos">Webcam photos</h3>
        @if ($snapshots->isEmpty())
            <p class="text-sm {{ $muted }}" data-camera-off>{{ \App\Support\Snapshots::CAMERA_LABELS[$attempt->camera] ?? 'No photos' }}: no photos were taken.</p>
        @else
            <div class="grid grid-cols-3 gap-2" data-photos>
                @foreach ($snapshots as $photo)
                    <a href="{{ route($photoRoute, $photo) }}" target="_blank" rel="noopener" class="block">
                        <img src="{{ route($photoRoute, $photo) }}" alt="Photo taken {{ $photo->taken_at->format('g:i:s A') }}" class="aspect-[4/3] w-full rounded object-cover" loading="lazy">
                        <span class="mt-0.5 block text-xs tabular-nums {{ $muted }}">{{ $photo->taken_at->format('g:i A') }}{{ $photo->reason === 'return' ? ', back on the tab' : '' }}</span>
                    </a>
                @endforeach
            </div>
            @if (in_array($attempt->camera, ['refused', 'missing'], true))
                <p class="mt-2 text-xs {{ $muted }}">The camera stopped: {{ strtolower(\App\Support\Snapshots::CAMERA_LABELS[$attempt->camera]) }}.</p>
            @endif
        @endif
        <p class="mt-2 text-xs {{ $muted }}">Photos are deleted {{ \App\Support\Snapshots::KEEP_DAYS }} days after they are taken.</p>
    @endif

    @if ($soundClips->isNotEmpty() || $attempt->microphone)
        <h3 class="mb-2 mt-5 text-sm font-semibold" id="sound">Sound clips</h3>
        @if ($soundClips->isEmpty())
            <p class="text-sm {{ $muted }}" data-microphone-off>
                {{ $attempt->microphone === 'working' ? 'Listened throughout: it stayed quiet, so no clips were kept.' : (\App\Support\SoundClips::MICROPHONE_LABELS[$attempt->microphone] ?? 'No microphone').': nothing was listened to.' }}
            </p>
        @else
            <ul class="space-y-2" data-sound-clips>
                @foreach ($soundClips as $clip)
                    <li>
                        <span class="block text-xs tabular-nums {{ $muted }}">{{ $clip->taken_at->format('g:i:s A') }} · {{ $clip->seconds }}s · loudness {{ $clip->loudness }}</span>
                        <audio controls preload="none" src="{{ route($soundRoute, $clip) }}" class="mt-0.5 w-full"></audio>
                    </li>
                @endforeach
            </ul>
            @if (in_array($attempt->microphone, ['refused', 'missing'], true))
                <p class="mt-2 text-xs {{ $muted }}">The microphone stopped: {{ strtolower(\App\Support\SoundClips::MICROPHONE_LABELS[$attempt->microphone]) }}.</p>
            @endif
        @endif
        <p class="mt-2 text-xs {{ $muted }}">Clips are kept only when there was talking or noise, and are deleted {{ \App\Support\SoundClips::KEEP_DAYS }} days after they are recorded.</p>
    @endif
</aside>
