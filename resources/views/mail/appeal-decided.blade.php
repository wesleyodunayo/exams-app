<p>Hello {{ $name }},</p>
<p>The exam office has looked at your request <b>{{ $reference }}</b> for <b>{{ $examTitle }}</b> and recorded a decision.</p>
<p>{{ $howTo }}</p>
<p><a href="{{ $url }}" style="display:inline-block;background:{{ \App\Support\Branding::current()->colour() ?? \App\Support\Branding::STANDARD_COLOUR }};color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:bold">Read the decision</a></p>
<p style="color:#555555;font-size:13px">If the button does not work, copy this address into your browser: {{ $url }}<br>The decision and your result are private. We never put them in an email.</p>
<p>{{ \App\Support\Branding::current()->name() }}</p>
