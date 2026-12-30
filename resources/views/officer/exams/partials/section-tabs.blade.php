<nav class="tabs mb-5" aria-label="Sections">
    @foreach ($exam->sections as $s)
        @php $st = $statuses[$s->id] ?? ['have' => 0, 'need' => $s->question_count, 'ok' => false]; @endphp
        <a href="{{ route('officer.exams.sections.questions.edit', [$exam, $s]) }}"
           class="tab {{ $s->id === $section->id ? 'tab-on' : '' }}">
            {{ $s->position }}. {{ $s->title }}
            <span class="{{ $s->id === $section->id ? 'opacity-80' : ($st['ok'] ? 'text-emerald-700 dark:text-emerald-400' : 'text-amber-700 dark:text-amber-400') }}">{{ $st['have'] }}/{{ $st['need'] }}{{ $st['ok'] ? ' ✓' : '' }}</span>
        </a>
    @endforeach
</nav>
