{{-- Marks staff took off a result, the form to take some off, and to give them back.
     Takes result (or null) and deductions, the App\Services\ScoreDeductions service. --}}
@php
    $muted = 'text-slate-500 dark:text-slate-400';
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    $staff = auth()->user();
    $mayTakeOff = $result && $deductions->allows($staff);
    $blocked = $mayTakeOff ? $deductions->blockedReason($staff) : null;
@endphp
@if ($result && ($mayTakeOff || $result->deductions->isNotEmpty()))
    <section class="panel" data-score-deductions>
        <h2 class="mb-2 text-lg font-semibold">Take marks off</h2>

        @if ($result->deductions->isNotEmpty())
            <ul class="mb-4 space-y-3 text-sm">
                @foreach ($result->deductions as $deduction)
                    <li class="rounded-lg bg-slate-100 px-3 py-2 dark:bg-slate-900">
                        <p class="font-semibold {{ $deduction->isCancelled() ? 'line-through '.$muted : '' }}">−{{ $num($deduction->marks) }} {{ (float) $deduction->marks == 1 ? 'mark' : 'marks' }}</p>
                        <p>{{ $deduction->reason }}</p>
                        <p class="text-xs {{ $muted }}">{{ $deduction->madeBy?->name ?? 'Someone' }}, {{ $deduction->madeAsLabel() }}, {{ $deduction->created_at->format('j M Y, g:i A') }}</p>
                        @if ($deduction->isCancelled())
                            <p class="mt-1 text-xs {{ $muted }}">Given back by {{ $deduction->cancelledBy?->name ?? 'someone' }} on {{ $deduction->cancelled_at->format('j M Y') }}: {{ $deduction->cancel_reason }}</p>
                        @elseif ($deductions->mayCancel($staff, $deduction))
                            <details class="mt-1">
                                <summary class="cursor-pointer text-xs font-semibold text-blue-700 dark:text-blue-400">Give these marks back</summary>
                                <form method="POST" action="{{ route('results.deductions.cancel', $deduction) }}" class="mt-2">
                                    @csrf
                                    <label for="cancel-{{ $deduction->id }}" class="mb-1 block text-sm font-semibold">Reason</label>
                                    <input id="cancel-{{ $deduction->id }}" name="cancel_reason" required maxlength="500" class="field">
                                    <button type="submit" class="btn btn-outline btn-sm mt-2 w-full">Give back</button>
                                </form>
                            </details>
                        @endif
                    </li>
                @endforeach
            </ul>
            @error('cancel_reason')<p class="mb-3 text-sm text-red-700 dark:text-red-300">{{ $message }}</p>@enderror
        @endif

        @if ($blocked)
            <p class="text-sm {{ $muted }}" data-deduction-blocked>{{ $blocked }}</p>
        @elseif ($mayTakeOff && (float) $result->total_marks > 0)
            <form method="POST" action="{{ route('results.deductions.store', $result) }}" data-confirm="Take these marks off? The {{ \App\Support\OrgType::person() }}'s score changes at once." data-confirm-ok="Take off">
                @csrf
                <p class="mb-3 text-sm {{ $muted }}">For example, for a long time away from the exam tab. The score is now {{ $num($result->total_marks) }} out of {{ $num($result->max_marks) }}.</p>
                @if ($result->penaltyApplied() > 0)
                    <p class="mb-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-200">The tab-away penalty has already taken off {{ $num($result->penaltyApplied()) }}.</p>
                @endif
                <label for="marks-{{ $result->id }}" class="mb-1 block text-sm font-semibold">Marks to take off</label>
                <input id="marks-{{ $result->id }}" name="marks" type="number" step="0.01" min="0.01" max="{{ (float) $result->total_marks }}" required value="{{ old('marks') }}" class="field">
                @error('marks')<p class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $message }}</p>@enderror
                <label for="reason-{{ $result->id }}" class="mb-1 mt-3 block text-sm font-semibold">Reason <span class="font-normal {{ $muted }}">(the {{ \App\Support\OrgType::person() }} can read it)</span></label>
                <textarea id="reason-{{ $result->id }}" name="deduction_reason" rows="2" required minlength="10" maxlength="500" class="field">{{ old('deduction_reason') }}</textarea>
                @error('deduction_reason')<p class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $message }}</p>@enderror
                <button type="submit" class="btn btn-outline btn-sm mt-2 w-full">Take marks off</button>
            </form>
        @endif
    </section>
@endif
