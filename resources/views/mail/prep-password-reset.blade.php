<p>Hello {{ $name }},</p>
<p>Someone asked to change the password for your practice tests account. If it was you, press the button and choose a new one. The link works for {{ $minutes }} minutes, once.</p>
<p><a href="{{ $url }}" style="display:inline-block;background:{{ \App\Support\Branding::current()->colour() ?? \App\Support\Branding::STANDARD_COLOUR }};color:#ffffff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:bold">Choose a new password</a></p>
<p style="color:#555555;font-size:13px">If the button does not work, copy this address into your browser: {{ $url }}<br>If you did not ask for this, ignore this email. Your password stays as it is.</p>
<p>{{ \App\Support\Branding::current()->name() }}</p>
