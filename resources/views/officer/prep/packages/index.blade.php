@extends('layouts.staff')

@section('title', 'Practice tests for sale')

@php $muted = 'text-slate-500 dark:text-slate-400'; @endphp

@section('content')
<x-page-head title="Practice tests" :subtitle="\App\Support\OrgType::caption('prep_packages')">
    <x-slot:actions>
        <a href="{{ route('officer.prep.packages.create') }}" class="btn btn-primary btn-sm">Put access on sale</a>
    </x-slot:actions>
</x-page-head>

@include('officer.prep._tabs')

@unless ($salesOpen)
    <div class="mb-5 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100" data-sales-closed>
        Students cannot pay online yet. Set PAYSTACK_SECRET_KEY on the server first. Until then, nothing here is shown to students; codes still work.
    </div>
@endunless

<section class="panel mb-5">
    @if ($packages->isEmpty())
        <p class="text-sm {{ $muted }}">Nothing on sale yet.</p>
    @else
        <div class="overflow-x-auto">
            <table class="ledger w-full text-left text-sm">
                <thead>
                    <tr class="border-b border-slate-200 text-xs font-semibold text-slate-500 dark:border-slate-700 dark:text-slate-400">
                        <th class="py-2 pr-2">Name</th><th class="px-2 py-2">Opens</th><th class="px-2 py-2 text-right">Days</th><th class="px-2 py-2 text-right">Price</th><th class="px-2 py-2 text-right">Sold</th><th class="px-2 py-2">State</th><th></th>
                    </tr>
                </thead>
                <tbody>
                @foreach ($packages as $package)
                    <tr class="border-b border-slate-200 dark:border-slate-700" data-prep-package="{{ $package->id }}">
                        <td class="py-2.5 pr-2 font-semibold">{{ $package->name }}</td>
                        <td class="px-2 py-2.5">{{ $package->coverLabel() }}</td>
                        <td class="px-2 py-2.5 text-right tabular-nums">{{ $package->days }}</td>
                        <td class="px-2 py-2.5 text-right tabular-nums">{{ $package->priceLabel() }}</td>
                        <td class="px-2 py-2.5 text-right tabular-nums">{{ $package->sold_count }}</td>
                        <td class="px-2 py-2.5">@if ($package->is_on_sale)<span class="chip chip-good">On sale</span>@else<span class="chip chip-muted">Not on sale</span>@endif</td>
                        <td class="py-2.5 pl-2 text-right"><a href="{{ route('officer.prep.packages.edit', $package) }}" class="font-semibold text-blue-700 hover:underline dark:text-blue-400">Edit</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <p class="mt-3 text-xs {{ $muted }}">Each sale makes an access code, already used for the student, in the batch "Sold online: …" under Access codes.</p>
    @endif
</section>

<section class="panel" data-prep-purchases>
    <h2 class="mb-3 text-lg font-semibold">Recent payments</h2>
    @if ($purchases->isEmpty())
        <p class="text-sm {{ $muted }}">None yet.</p>
    @else
        <ul class="divide-y divide-slate-200 text-sm dark:divide-slate-700">
            @foreach ($purchases as $purchase)
                <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                    <span>
                        <span class="font-semibold">{{ $purchase->amountLabel() }}</span> for {{ $purchase->package_name }}
                        <span class="block {{ $muted }}">
                            {{ $purchase->created_at->format('j M Y, g:i A') }} ·
                            @if ($purchase->student)<a href="{{ route('officer.prep.students.show', $purchase->student) }}" class="text-blue-700 hover:underline dark:text-blue-400">{{ $purchase->student->name }}</a>@endif
                            {{ $purchase->channel ? ' · '.str_replace('_', ' ', $purchase->channel) : '' }} · <span class="font-mono">{{ $purchase->reference }}</span>
                        </span>
                    </span>
                    @if ($purchase->isPaid())<span class="chip chip-good">Paid</span>@else<span class="chip chip-bad" title="{{ $purchase->note }}">Did not go through</span>@endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
@endsection
