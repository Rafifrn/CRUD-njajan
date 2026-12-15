<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateOrderRequest;
use App\Models\Order;
use App\Support\MyOrders;
use App\Support\QueueEta;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;

class OrderController extends Controller
{
    /**
     * PESANAN: order milik user yang login hari ini, tanpa yang sudah selesai (itu ada di Riwayat).
     */
    public function myOrders()
    {
        $orders = Order::with(['tenant', 'orderItems', 'payment'])
            ->where('user_id', Auth::id())
            ->whereDate('order_date', today())
            ->notCompleted()
            ->orderBy('created_at', 'desc')
            ->get();
        QueueEta::attach($orders);

        return view('user.pesanan', compact('orders'));
    }

    /**
     * Poll target of the user toaster: today's own orders, whitelisted fields only.
     */
    public function status()
    {
        // a poll must not use up the toast flashed by a checkout that is still redirecting
        session()->reflash();

        // `now` = the server clock the deadlines were computed against, so a wrong phone clock cannot skew the countdown
        return response()->json(['now' => QueueEta::nowMs(), 'orders' => MyOrders::today(Auth::user())->map(fn ($o) => MyOrders::row($o))->values()])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * HISTORY: semua histori order user.
     */
    public function history()
    {
        $orders = Order::with(['tenant', 'orderItems', 'payment'])
            ->where('user_id', Auth::id())
            ->orderBy('order_date', 'desc')
            ->paginate(15);

        return view('user.history', compact('orders'));
    }

    /**
     * Display the specified resource.
     */
    public function show(Order $order)
    {
        $order->load('user', 'tenant', 'orderItems');

        return view('admin.showOrder', compact('order'));
    }

    /**
     * Update status order (dipakai admin/tenant).
     */
    public function updateStatus(UpdateOrderRequest $request, Order $order)
    {
        $request->validate([
            'status' => 'required|in:pending,diproses,selesai,diambil,dibatalkan',
            'reason' => 'required_if:status,dibatalkan|nullable|string|min:5|max:255',
        ]);

        // an unpaid online order only ever leaves menunggu_pembayaran by payment (docs/adr/0004) or by cancelling
        if ($order->isAwaitingPayment() && $request->status !== 'dibatalkan') {
            return redirect()->back()->with('success', 'Pesanan belum dibayar: hanya bisa dibatalkan.');
        }

        if ($order->status !== 'dibatalkan' && $order->status !== $request->status) {
            $order->changeStatus($request->status, $request->user(), $request->input('reason'));
        }

        return redirect()->back()
            ->with('success', 'Status pesanan diperbarui.');
    }
}
