{{-- The start of an exam with one time limit for the whole exam. Swapped into the exam page without a reload. --}}
@php $duration = \Carbon\CarbonInterval::seconds($seconds)->cascade()->forHumans(['parts' => 2]); @endphp
<div data-screen="intro" data-title="{{ $exam->title }}" class="mx-auto max-w-xl pt-4">
    <div class="panel p-6 sm:p-8">
        <p class="text-sm font-semibold text-blue-700 dark:text-blue-300">Ready to start</p>
        <h1 id="screen-heading" tabindex="-1" class="mt-1 text-3xl focus:outline-none">{{ $exam->title }}</h1>

        <dl class="mt-6 divide-y divide-slate-200 text-sm dark:divide-slate-700">
            <div class="flex items-baseline justify-between gap-4 py-3"><dt class="text-slate-600 dark:text-slate-300">Questions</dt><dd class="font-display text-2xl font-bold">{{ $total }}</dd></div>
            <div class="flex items-baseline justify-between gap-4 py-3"><dt class="text-slate-600 dark:text-slate-300">Time for the whole exam</dt><dd class="font-display text-2xl font-bold">{{ $duration }}</dd></div>
        </dl>

        @foreach ($exam->sections->filter(fn ($s) => filled($s->instructions)) as $section)
            <div class="mt-4 rounded-lg bg-slate-100 p-4 text-sm leading-relaxed dark:bg-slate-900">
                <p class="font-semibold">{{ $section->title }}</p>
                <p class="mt-1 whitespace-pre-line">{{ $section->instructions }}</p>
            </div>
        @endforeach

        <p class="mt-5 text-sm text-slate-600 dark:text-slate-300">
            The clock starts when you press the button and keeps running until the time is up, when the exam is handed in for you.
            @if ($free)
                You can go back to any question, change your answer, and flag questions to look at again. Press <b>Finish exam</b> when you are done.
            @else
                You answer one question after another and cannot go back.
            @endif
        </p>

        <form id="begin-form" method="POST" action="{{ ($urls ?? \App\Support\ExamScreenUrls::real())['begin'] }}">
            @csrf
            <button type="submit" class="btn btn-primary mt-6 w-full py-3.5 text-lg">Start the exam</button>
        </form>
    </div>
</div>
