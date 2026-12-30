<nav class="tabs mb-5" aria-label="Practice tests" data-prep-tabs>
    <a href="{{ route('officer.prep.tests.index') }}" class="tab {{ request()->routeIs('officer.prep.tests.*') ? 'tab-on' : '' }}">Tests</a>
    <a href="{{ route('officer.prep.codes.index') }}" class="tab {{ request()->routeIs('officer.prep.codes.*') ? 'tab-on' : '' }}">Access codes</a>
    <a href="{{ route('officer.prep.students.index') }}" class="tab {{ request()->routeIs('officer.prep.students.*') ? 'tab-on' : '' }}">Students</a>
    <a href="{{ route('officer.prep.packages.index') }}" class="tab {{ request()->routeIs('officer.prep.packages.*') ? 'tab-on' : '' }}">For sale</a>
    <a href="{{ route('bank.questions.index', ['bank' => 'practice']) }}" class="pill">Practice bank</a>
</nav>
