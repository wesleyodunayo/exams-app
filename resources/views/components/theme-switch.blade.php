{{-- Light, dark, or the device's setting. Remembered in this browser; resources/js/app.js does the switching. --}}
<div {{ $attributes->merge(['class' => 'theme-switch']) }} role="group" aria-label="Colour theme" data-theme-switch>
    @foreach (['light' => ['sun', 'Light'], 'dark' => ['moon', 'Dark'], 'system' => ['monitor', 'Same as this device']] as $choice => [$icon, $label])
        <button type="button" data-theme-choice="{{ $choice }}" aria-pressed="false" title="{{ $label }}">
            <x-icon :name="$icon" class="h-4 w-4" /><span class="sr-only">{{ $label }}</span>
        </button>
    @endforeach
</div>
