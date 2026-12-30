@extends('layouts.staff')

@section('title', 'Practice test students')

@php $muted = 'text-slate-500 dark:text-slate-400'; @endphp

@section('content')
<x-page-head title="Practice tests" :subtitle="\App\Support\OrgType::caption('prep_students')" />

@include('officer.prep._tabs')

<p class="mb-4 text-sm">Where students join: <a href="{{ route('prep.join') }}" class="font-mono font-semibold text-blue-700 hover:underline dark:text-blue-400" target="_blank">{{ route('prep.join') }}</a></p>

<section class="panel">
    <form method="GET" class="mb-4 flex gap-2">
        <label for="search" class="sr-only">Search by name or email</label>
        <input id="search" name="search" value="{{ $search }}" placeholder="Search by name or email" class="field">
        <button class="btn btn-neutral shrink-0">Search</button>
    </form>

    @if ($students->isEmpty())
        <p class="text-sm {{ $muted }}">{{ $search !== '' ? 'No student matches that search.' : 'No students yet.' }}</p>
    @else
        <div class="overflow-x-auto">
            <table class="ledger w-full text-left text-sm">
                <thead>
                    <tr class="border-b border-slate-200 text-xs font-semibold text-slate-500 dark:border-slate-700 dark:text-slate-400">
                        <th class="py-2 pr-2">Student</th><th class="px-2 py-2">Access until</th><th class="px-2 py-2 text-right">Tests finished</th><th class="px-2 py-2">Last seen</th><th></th>
                    </tr>
                </thead>
                <tbody>
                @foreach ($students as $student)
                    @php $endsAt = $student->codes_max_access_ends_at ? \Illuminate\Support\Carbon::parse($student->codes_max_access_ends_at) : null; @endphp
                    <tr class="border-b border-slate-200 dark:border-slate-700" data-prep-student="{{ $student->id }}">
                        <td class="py-2.5 pr-2"><span class="font-semibold">{{ $student->name }}</span><span class="block text-xs {{ $muted }}">{{ $student->email }}</span></td>
                        <td class="px-2 py-2.5">
                            @if (! $student->is_active)<span class="chip chip-bad">Turned off</span>
                            @elseif ($endsAt?->isFuture()){{ $endsAt->format('j M Y') }}
                            @else<span class="chip chip-muted">Ended</span>@endif
                        </td>
                        <td class="px-2 py-2.5 text-right tabular-nums">{{ $student->finished_count }}</td>
                        <td class="px-2 py-2.5">{{ $student->last_seen_at?->diffForHumans() ?? 'Never' }}</td>
                        <td class="py-2.5 pl-2 text-right"><a href="{{ route('officer.prep.students.show', $student) }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-400">Open</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $students->links() }}</div>
    @endif
</section>
@endsection
