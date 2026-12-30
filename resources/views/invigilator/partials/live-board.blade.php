@use('App\Services\LiveSitting')

@php
    $muted = 'text-slate-600 dark:text-slate-300';
    $chip = ['quiet' => 'chip-bad', 'away' => 'chip-warn', 'online' => 'chip-good', 'paused' => 'chip-warn', 'waiting' => 'chip-neutral', 'finished' => 'chip-info'];
    $edge = ['quiet' => 'border-red-600', 'away' => 'border-marker-400'];
    $howFinished = ['completed' => 'Submitted', 'time_expired' => 'Time ran out', 'admin' => 'Submitted by staff'];
    $clock = fn (int $s) => $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
@endphp

@if ($sitting->isPaused())
    <div class="mb-5 rounded-lg border-2 border-amber-400 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-600 dark:bg-amber-950 dark:text-amber-100" role="status">
        <b>This sitting is paused</b> since {{ $sitting->paused_at->format('g:i A') }}. Every clock is stopped. Resume it from the <a href="{{ route('invigilator.sittings.show', $sitting) }}" class="font-semibold underline">check-in page</a>.
    </div>
@endif

<section class="panel mb-5" aria-label="Summary">
    <dl class="grid grid-cols-3 gap-x-4 gap-y-4 sm:grid-cols-6">
        @foreach (LiveSitting::STATES as $state => $label)
            <div>
                <dt class="text-xs {{ $muted }}">{{ $label }}</dt>
                <dd class="font-display text-3xl font-bold leading-tight tabular-nums {{ in_array($state, ['quiet', 'away'], true) && $summary[$state] ? 'text-red-700 dark:text-red-400' : '' }}">{{ $summary[$state] }}</dd>
            </div>
        @endforeach
    </dl>
</section>

@if ($rows->isNotEmpty())
    <div class="mb-5 grid grid-cols-1 gap-5 lg:grid-cols-3" data-live-charts>
        <x-chart-card key="states" title="Right now" :subtitle="\App\Support\OrgType::caption('live_status')" :chart="$charts['states']" />
        <x-chart-card key="progress" title="How far along" :subtitle="\App\Support\OrgType::caption('live_progress')" :chart="$charts['progress']" />
        <x-chart-card key="time" title="Time left" :subtitle="\App\Support\OrgType::caption('live_time')" :chart="$charts['time']" />
    </div>
@endif

<section class="panel !p-0">
    @if ($rows->isEmpty())
        <p class="p-5 text-sm {{ $muted }}">Nobody has been admitted to this sitting yet.</p>
    @else
        <ul class="divide-y divide-slate-200 dark:divide-slate-700">
            @foreach ($rows as $row)
                @php
                    $r = $row['registration'];
                    $c = $row['candidate'];
                    $state = $row['state'];
                @endphp
                <li data-state="{{ $state }}" class="flex flex-wrap items-center gap-x-5 gap-y-2 border-l-4 px-5 py-3 {{ $edge[$state] ?? 'border-transparent' }}">
                    <div class="w-12 shrink-0 text-center" aria-label="Seat {{ $r->seat_number }}">
                        <div class="font-display text-2xl font-bold leading-none tabular-nums">{{ $r->seat_number }}</div>
                        <div class="mt-1 text-xs {{ $muted }}">Seat</div>
                    </div>

                    @if ($row['photos'])
                        <div class="w-16 shrink-0" data-photo>
                            @if ($row['photo'])
                                <a href="{{ \App\Support\Snapshots::url($row['photo']) }}" target="_blank" rel="noopener" title="Taken {{ $row['photo']->taken_at->format('g:i A') }}">
                                    <img src="{{ \App\Support\Snapshots::url($row['photo']) }}" alt="Latest photo of {{ $c?->full_name }}, taken {{ $row['photo']->taken_at->format('g:i A') }}" class="h-12 w-16 rounded object-cover" loading="lazy">
                                </a>
                            @elseif (in_array($row['camera'], ['refused', 'missing'], true))
                                <span class="chip chip-warn" data-camera-off>{{ \App\Support\Snapshots::CAMERA_LABELS[$row['camera']] }}</span>
                            @else
                                <span class="block h-12 w-16 rounded bg-slate-100 dark:bg-slate-700" aria-label="No photo yet"></span>
                            @endif
                        </div>
                    @endif

                    <div class="min-w-[11rem] flex-1">
                        <p class="font-semibold leading-tight">{{ $c?->full_name ?? '–' }}</p>
                        <p class="text-sm tabular-nums {{ $muted }}">{{ $c?->file_number ?? $c?->application_number }}</p>
                    </div>

                    <div class="w-48 shrink-0">
                        <span class="chip {{ $chip[$state] }}">{{ LiveSitting::STATES[$state] }}</span>
                        <p class="mt-1 text-xs {{ $muted }}">
                            @if ($state === 'finished')
                                {{ $howFinished[$row['submit_reason']] ?? 'Finished' }}{{ $row['finished_at'] ? ' at '.$row['finished_at']->format('g:i A') : '' }}
                            @elseif ($state === 'waiting')
                                Admitted, not signed in to the exam yet
                            @elseif ($state === 'quiet')
                                {{ $row['last_contact'] ? 'Last heard from '.$row['last_contact']->diffForHumans() : 'Not heard from yet' }}
                            @elseif ($row['times_away'])
                                Left the page {{ $row['times_away'] }} {{ Str::plural('time', $row['times_away']) }}
                            @endif
                        </p>
                        @if ($row['listens'])
                            <p class="mt-1 text-xs" data-sound>
                                @if ($row['noise_at'])
                                    <span class="chip chip-warn" data-noise>Noise at {{ $row['noise_at']->format('g:i A') }}</span>
                                @elseif (in_array($row['microphone'], ['refused', 'missing'], true))
                                    <span class="chip chip-warn" data-microphone-off>{{ \App\Support\SoundClips::MICROPHONE_LABELS[$row['microphone']] }}</span>
                                @endif
                                @if ($row['clips'])
                                    <span class="{{ $muted }}">{{ $row['clips'] }} {{ Str::plural('sound clip', $row['clips']) }}</span>
                                @endif
                            </p>
                        @endif
                    </div>

                    <div class="w-40 shrink-0">
                        @if ($row['total'])
                            <div class="flex h-2 overflow-hidden rounded-full bg-slate-200 dark:bg-slate-700" role="img" aria-label="{{ $row['answered'] }} of {{ $row['total'] }} answered">
                                <span class="block h-full bg-blue-600" style="width: {{ round($row['answered'] / $row['total'] * 100, 2) }}%"></span>
                            </div>
                            <p class="mt-1 text-xs tabular-nums {{ $muted }}">{{ $row['answered'] }} of {{ $row['total'] }} answered</p>
                        @endif
                    </div>

                    <div class="w-24 shrink-0 text-right">
                        @if ($row['seconds_left'] !== null)
                            <p class="font-display text-xl font-bold tabular-nums" @if ($state !== 'paused') data-seconds="{{ $row['seconds_left'] }}" @endif>{{ $clock($row['seconds_left']) }}</p>
                            <p class="text-xs {{ $muted }}">left</p>
                        @endif
                    </div>

                    <div class="flex w-full flex-wrap gap-2 sm:w-auto">
                        <a href="{{ route('registrations.history', $r) }}" class="btn-mini">History</a>
                        @if ($state !== 'waiting' && ($state !== 'finished' || ! $sitting->exam->results_released_at))
                            <a href="{{ route('invigilator.time.create', $r) }}" class="btn-mini">Give time back</a>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
</section>
