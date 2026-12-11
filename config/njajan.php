<?php

return [
    /*
     * Omzet (revenue) is counted only from this date (Y-m-d, app timezone Asia/Jakarta) on;
     * months before it are not selectable. Set NJAJAN_REVENUE_START to the go-live date on deploy.
     * Unset or invalid: counting starts "today" (see App\Services\RevenueReport::start()).
     */
    'revenue_start' => env('NJAJAN_REVENUE_START'),

    /*
     * Largest total of one order (per tenant), in rupiah. Must fit orders.total decimal(10,2) (99.999.999,99).
     * Checkout and kasir reject anything above it up front with a 422 (OWASP: resource/business-logic limits).
     */
    'max_order_total' => (int) env('NJAJAN_MAX_ORDER_TOTAL', 99999999),

    /*
     * Minutes an order stays "Siap diambil" (status selesai) before it completes itself (status diambil, shown as "Selesai").
     * Applied by the orders:complete-ready scheduler command AND at read time (Order::active()/completed()).
     */
    'auto_complete_minutes' => (int) env('NJAJAN_AUTO_COMPLETE_MINUTES', 60),

    /*
     * Prep time (minutes) assumed for a product whose tenant has not entered "Estimasi waktu siap" yet (legacy menu rows).
     */
    'default_prep_minutes' => (int) env('NJAJAN_DEFAULT_PREP_MINUTES', 10),
];
