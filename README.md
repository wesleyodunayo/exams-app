# Mail switch package (ExamSphere)

Lets you turn email off until a sending domain is ready, without 500 errors.

## Files in this zip (copy into your project, same paths)

| File | Action |
| --- | --- |
| `app/Support/MailGate.php` | New |
| `app/Http/Middleware/EnsureMailEnabled.php` | New |
| `app/Http/Controllers/Candidate/MyResultsController.php` | Replace (only `issueCode()` changed: send is wrapped in try/catch) |
| `config/settings.php` | Replace (adds `mail.enabled`, default 0 = off) |
| `routes/results.php` | Replace your staff results routes file (use your original file name; adds the gate to `notify`) |
| `routes/candidate-results-snippet.php` | Reference only: add `->middleware('mail.enabled')` to your four my-results email routes |
| `resources/views-snippets/email-link.blade.php` | Reference only: the two view edits |

## Manual edit: register the middleware alias

In `bootstrap/app.php`, inside `->withMiddleware(function (Middleware $middleware) { ... })`, add:

```php
$middleware->alias([
    'mail.enabled' => \App\Http\Middleware\EnsureMailEnabled::class,
]);
```

If you already have an `alias([...])` call, add the line to it instead.

## Render environment

```
MAIL_MAILER=log
```

Mail sent by accident is written to the log instead of timing out on SMTP.

## Check these

1. `Settings::int('mail.enabled')` must read the default from `config/settings.php` like your other settings. It should, since it works the same way as the others.
2. Update the flash-message key (`status`) in the middleware if your layouts show a different key.
3. The verify route paths and names in the snippet are guesses. Match them to your existing routes.
4. Search the project for `Mail::` and `Notification::`. The intern email OTP flow also needs the `mail.enabled` middleware (or manual verification by admin staff) while mail is off.
5. If `ResultController@notify` also sends SMS, gating the route blocks that too. Split the method so only the email part is skipped.

## Turning email on later

Buy a domain, verify it in Resend, set `MAIL_MAILER=resend`, `RESEND_API_KEY`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`, then set "Send emails from the system" to 1 in System settings.

## Not included

The tab-away penalty settings are parked until the mail work is finished.
