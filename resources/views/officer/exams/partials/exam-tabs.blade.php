{{-- The exam's own pages, as one row of tabs, for those who set up exams. --}}
@if (auth()->user()->hasRight(\App\Enums\StaffRight::ManageExams))
    <nav class="tabs mb-5" aria-label="Exam pages" data-exam-tabs>
        <a href="{{ route('officer.exams.show', $exam) }}" class="tab {{ request()->routeIs('officer.exams.show') ? 'tab-on' : '' }}">Overview</a>
        <a href="{{ route('officer.exams.candidates.index', $exam) }}" class="tab {{ request()->routeIs('officer.exams.candidates.*') ? 'tab-on' : '' }}">{{ ucfirst(\App\Support\OrgType::people()) }}</a>
        <a href="{{ route('officer.exams.sittings.index', $exam) }}" class="tab {{ request()->routeIs('officer.exams.sittings.*') ? 'tab-on' : '' }}">Sittings</a>
        @if (auth()->user()->hasRight(\App\Enums\StaffRight::ViewResults))
        <a href="{{ route('results.exams.show', $exam) }}" class="tab {{ request()->routeIs('results.exams.show') ? 'tab-on' : '' }}">Results</a>
        @endif
    </nav>
@endif
