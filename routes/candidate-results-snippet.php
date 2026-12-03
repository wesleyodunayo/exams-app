<?php
// NOT a full file. Add ->middleware('mail.enabled') to these four routes in your existing
// routes/web.php (or wherever the my-results routes live). Keep your existing paths, names
// and any throttle middleware; only add the middleware call.

Route::get('/my-results/email', [MyResultsController::class, 'emailForm'])
    ->name('myresults.email')->middleware('mail.enabled');

Route::post('/my-results/email', [MyResultsController::class, 'send'])
    ->name('myresults.send')->middleware('mail.enabled');

Route::get('/my-results/verify', [MyResultsController::class, 'verifyForm'])
    ->name('myresults.verify')->middleware('mail.enabled');

Route::post('/my-results/verify', [MyResultsController::class, 'verify'])
    ->name('myresults.verify.submit')->middleware('mail.enabled');
