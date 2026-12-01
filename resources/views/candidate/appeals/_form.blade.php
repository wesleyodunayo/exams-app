{{-- The request form, shared by staff candidates and interns. Needs $action and $cancel. --}}
@php $muted = 'text-slate-600 dark:text-slate-300'; @endphp
<form method="POST" action="{{ $action }}" class="space-y-5">
    @csrf

    <fieldset>
        <legend class="field-label">What do you think went wrong?</legend>
        <div class="mt-2 space-y-2">
            @foreach (\App\Models\Appeal::CATEGORIES as $value => $label)
                <label class="flex items-start gap-3 rounded-lg border border-slate-200 p-3 text-sm has-[:checked]:border-blue-700 has-[:checked]:bg-blue-50 dark:border-slate-700 dark:has-[:checked]:bg-slate-700">
                    <input type="radio" name="category" value="{{ $value }}" @checked(old('category') === $value) required class="mt-0.5">
                    <span>{{ $label }}</span>
                </label>
            @endforeach
        </div>
        @error('category')<p class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $message }}</p>@enderror
    </fieldset>

    <div>
        <label for="details" class="field-label">Tell us what happened</label>
        <textarea id="details" name="details" rows="5" maxlength="2000" required class="field" placeholder="For example: which question you mean, what you saw, and when.">{{ old('details') }}</textarea>
        <p class="field-hint">Do not put your PIN here. The exam office reads this.</p>
        @error('details')<p class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $message }}</p>@enderror
    </div>

    <div class="flex flex-wrap items-center gap-3">
        <button type="submit" class="btn btn-primary px-6 py-3">Send my request</button>
        <a href="{{ $cancel }}" class="btn btn-neutral py-3">Cancel</a>
    </div>
</form>
