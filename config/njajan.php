<?php

return [
    /*
     * Omzet (revenue) is counted only from this date (Y-m-d, app timezone Asia/Jakarta) on;
     * months before it are not selectable. Set NJAJAN_REVENUE_START to the go-live date on deploy.
     * Unset or invalid: counting starts "today" (see App\Services\RevenueReport::start()).
     */
    'revenue_start' => env('NJAJAN_REVENUE_START'),
];
