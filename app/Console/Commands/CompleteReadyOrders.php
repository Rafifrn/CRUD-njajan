<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Support\SafeLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class CompleteReadyOrders extends Command
{
    protected $signature = 'orders:complete-ready';

    protected $description = 'Complete orders that have been "Siap diambil" for njajan.auto_complete_minutes';

    public function handle(): int
    {
        try {
            $count = Order::completeExpired();
        } catch (Throwable $e) {
            Log::error('orders:complete-ready failed', SafeLog::context($e)); // never the message: it can embed SQL bindings
            $this->error('Gagal menyelesaikan pesanan otomatis.');

            return self::FAILURE;
        }

        if ($count > 0) {
            Log::info('orders:complete-ready', ['completed' => $count]);
        }
        $this->info("Pesanan diselesaikan otomatis: {$count}");

        return self::SUCCESS;
    }
}
