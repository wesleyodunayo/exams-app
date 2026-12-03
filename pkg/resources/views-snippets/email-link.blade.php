{{-- Replace the "email me a code" link on the results login page (resources/views/candidate/results/request.blade.php, or wherever grep found it) with: --}}

@if (\App\Support\MailGate::enabled())
    {{-- your existing "email me a code" link, unchanged --}}
@else
    <p>Lost your PIN? Please contact the exam office.</p>
@endif


{{-- In the staff results page, wrap the existing "Notify candidates" form/button: --}}

@if (\App\Support\MailGate::enabled())
    {{-- your existing notify form/button, unchanged --}}
@endif
