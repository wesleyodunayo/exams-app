<p>Hello {{ $name }},</p>
<p>Your verification code for your internship application is:</p>
<p style="font-size:28px;font-weight:bold;letter-spacing:6px">{{ $code }}</p>
<p>It expires in {{ $minutes }} minutes. If you did not start an application, you can ignore this email.</p>
<p>{{ \App\Support\Branding::current()->name() }}</p>
