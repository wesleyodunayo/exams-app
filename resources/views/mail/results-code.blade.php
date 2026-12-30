<p>Hello {{ $name }},</p>
<p>Your code to see your exam results is:</p>
<p style="font-size:28px;font-weight:bold;letter-spacing:6px">{{ $code }}</p>
<p>It works once and expires in {{ $minutes }} minutes. If you did not ask for it, you can ignore this email: nobody can see your results without the code.</p>
<p>{{ \App\Support\Branding::current()->name() }}</p>
