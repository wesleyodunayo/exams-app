{{-- The exam centre's network addresses, shown only while the organisation has the restriction switched on. --}}
@if (\App\Support\CentreNetwork::enabled())
    <label for="allowed_networks" class="mb-1 mt-3 block text-sm font-semibold">{{ $label }}</label>
    <textarea id="allowed_networks" name="allowed_networks" rows="3" maxlength="2000" placeholder="192.168.10.0/24" class="{{ $input }} font-mono text-sm">{{ old('allowed_networks', \App\Support\CentreNetwork::format($value)) }}</textarea>
    <p class="mt-1 text-xs text-slate-600 dark:text-slate-300">
        {{ $hint }} One address or range per line, like 192.168.10.25 or 192.168.10.0/24.
        This computer's address right now is <b class="font-mono">{{ request()->ip() }}</b>.
    </p>
@endif
