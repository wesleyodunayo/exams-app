<p>Hello {{ $name }},</p>
<p>Your result for <b>{{ $examTitle }}</b> is now available.</p>
<p>{{ $howTo }}</p>
<p><a href="{{ $url }}" style="display:inline-block;background:{{ \App\Support\Branding::current()->colour() ?? \App\Support\Branding::STANDARD_COLOUR }};color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:bold">See my result</a></p>
<p style="color:#555555;font-size:13px">If the button does not work, copy this address into your browser: {{ $url }}<br>Your result is private. We never put it in an email.</p>
<p>{{ \App\Support\Branding::current()->name() }}</p>
