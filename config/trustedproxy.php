<?php

declare(strict_types=1);

/*
 * Which computers may tell the app a visitor's real address (the X-Forwarded-For header).
 * Behind a load balancer or another proxy, leave TRUSTED_PROXIES at "*". When the app is served
 * straight to the visitors, with nothing in front, set it to "none": otherwise a candidate could
 * claim to be on the exam centre's network. A comma-separated list (10.0.0.5,10.1.0.0/16) trusts
 * only those proxies. The exam-hall server sets "none" for its workers by itself.
 */
$proxies = trim((string) env('TRUSTED_PROXIES', '*'));

return [
    'proxies' => match (strtolower($proxies)) {
        '*', '**' => $proxies,
        '', 'none' => [],
        default => array_values(array_filter(array_map(trim(...), explode(',', $proxies)))),
    },
];
