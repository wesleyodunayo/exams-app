@if ($exam->isInHall())
    <div class="mb-5 rounded-lg border border-blue-300 bg-blue-50 px-4 py-3 text-sm text-blue-900 dark:border-blue-700 dark:bg-blue-950 dark:text-blue-100" role="status" data-hall-banner>
        <b>This exam is at the exam hall.</b> You can look, but nothing here can change until its results come back.
        <a href="{{ route('officer.exams.show', $exam) }}" class="font-semibold underline">See the exam</a>
    </div>
@endif
