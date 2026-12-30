@extends('layouts.staff')

@section('title', 'Your recovery codes')

@section('content')
<div class="mx-auto max-w-lg panel p-6">
    <span class="chip chip-good">Two-step sign-in is on</span>
    <h1 class="mt-3 text-2xl font-bold">Keep these recovery codes</h1>
    <p class="mt-1 text-sm text-slate-600 dark:text-slate-300">If you lose your phone, each of these lets you sign in once. Print them or keep them in a password manager, away from your phone.</p>

    <ul id="codes" class="mt-4 grid grid-cols-2 gap-2 font-mono text-lg">
        @foreach ($codes as $code)<li class="rounded-lg bg-slate-100 px-3 py-1.5 text-center dark:bg-slate-900">{{ $code }}</li>@endforeach
    </ul>

    <p class="mt-5 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100">They are shown <b>only once</b>.</p>

    <div class="mt-5 flex flex-wrap gap-2">
        <button type="button" class="btn btn-outline" onclick="navigator.clipboard?.writeText([...document.querySelectorAll('#codes li')].map(li => li.textContent).join('\n')); this.textContent = 'Copied'">Copy</button>
        <button type="button" class="btn btn-outline" onclick="window.print()">Print</button>
        <a href="{{ route('staff.dashboard') }}" class="btn btn-primary">I have kept them</a>
    </div>
</div>
@endsection
