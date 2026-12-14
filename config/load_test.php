<?php

declare(strict_types=1);

/*
 * Lets the server prepare or remove the load test sitting by itself when it starts
 * (php artisan exams:load-test --boot), for hosts with no shell such as Render's free plan.
 * Leave LOAD_TEST unset at all other times: then nothing happens.
 */
return [
    // "setup" creates the sitting if it is not there yet; "cleanup" removes it
    'action' => env('LOAD_TEST'),
    'candidates' => (int) env('LOAD_TEST_CANDIDATES', 100),
    'pin' => env('LOAD_TEST_PIN'),
];
