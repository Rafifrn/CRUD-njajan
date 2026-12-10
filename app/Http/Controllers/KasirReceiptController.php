<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Http\Request;

class KasirReceiptController extends Controller
{
    /** 58mm print-friendly receipt for a walk-in order of the cashier's own tenant. */
    public function __invoke(Request $request, Order $order)
    {
        // 404 rather than 403 so order codes of other tenants cannot be probed
        abort_unless($order->isWalkIn() && $order->tenant_id === $request->user()->tenant_id, 404);

        $order->load(['orderItems', 'tenant', 'payment', 'creator']);

        return view('tenant.kasir-struk', compact('order'));
    }
}
