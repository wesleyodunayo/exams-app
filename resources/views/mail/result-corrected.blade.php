<p>Hello {{ $name }},</p>
<p>An answer key used in <b>{{ $examTitle }}</b> was corrected, and your result has been checked again. It has been updated.</p>
<p>{{ $howTo }}</p>
<p><a href="{{ $url }}" style="display:inline-block;background:{{ \App\Support\Branding::current()->colour() ?? \App\Support\Branding::STANDARD_COLOUR }};color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:bold">See my result</a></p>
<p style="color:#555555;font-size:13px">If the button does not work, copy this address into your browser: {{ $url }}<br>Your result is private. We never put it in an email.</p>
<p>{{ \App\Support\Branding::current()->name() }}</p>
