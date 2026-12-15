<div wire:poll.5s.visible class="space-y-6" x-data="{ cancelId: null, cancelKode: '', reason: '' }" x-on:order-cancelled.window="cancelId = null; reason = ''">
    <div>
        <h1 class="page-title">Semua Pesanan</h1>
        <p class="page-sub">Monitor semua order lintas tenant.</p>
    </div>

    <!-- Filter -->
    <div class="flex flex-col sm:flex-row gap-3">
        <input type="text" wire:model.live.debounce.300ms="search" placeholder="Cari kode / nama pelanggan..."
               class="field flex-1">
        <select wire:model.live="filterStatus" class="field">
            <option value="semua">Semua Status</option>
            <option value="menunggu_pembayaran">Menunggu pembayaran</option>
            <option value="pending">Pending</option>
            <option value="diproses">Diproses</option>
            <option value="selesai">Siap diambil</option>
            <option value="diambil">Selesai</option>
            <option value="dibatalkan">Dibatalkan</option>
        </select>
        <select wire:model.live="filterTenant" class="field">
            <option value="semua">Semua Tenant</option>
            @foreach ($tenants as $t)
                <option value="{{ $t->slug }}">{{ $t->name }}</option>
            @endforeach
        </select>
    </div>

    <!-- Tabel -->
    <div class="card overflow-x-auto">
        <table class="w-full text-sm">
            <thead>
                <tr class="table-head text-left">
                    <th class="px-5 py-4 font-bold">Kode</th>
                    <th class="px-5 py-4 font-bold">User</th>
                    <th class="px-5 py-4 font-bold">Tenant</th>
                    <th class="px-5 py-4 font-bold">Total</th>
                    <th class="px-5 py-4 font-bold">Bayar</th>
                    <th class="px-5 py-4 font-bold">Status</th>
                    <th class="px-5 py-4 font-bold text-right">Aksi</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($orders as $order)
                    <tr class="border-t border-warm-sand/60 hover:bg-sage-mist/40 transition">
                        <td class="px-5 py-4">
                            <p class="font-bold text-forest-shadow">{{ $order->kode }}@if ($order->queue_number) · @include('partials.queue-number', ['order' => $order, 'size' => 'sm'])@endif</p>
                            <p class="text-xs text-warm-gray">{{ $order->order_date->translatedFormat('d M H:i') }}</p>
                        </td>
                        <td class="px-5 py-4 text-forest-shadow">
                            <span class="block">{{ $order->customer_label }}</span>
                            @include('livewire.partials.walk-in-badge')
                        </td>
                        <td class="px-5 py-4 text-forest-shadow">{{ $order->tenant->name ?? '-' }}</td>
                        <td class="px-5 py-4 font-bold text-forest-shadow">Rp{{ number_format($order->total, 0, ',', '.') }}</td>
                        <td class="px-5 py-4">
                            @if ($order->payment_status === 'paid')
                                <span class="px-3 py-1 text-xs font-bold rounded-full bg-lime-glow text-coffee-bean">Lunas</span>
                            @else
                                <span class="px-3 py-1 text-xs font-bold rounded-full bg-amber-200 text-coffee-bean">Belum</span>
                            @endif
                        </td>
                        <td class="px-5 py-4">
                            @if ($order->status === 'dibatalkan')
                                <span class="px-3 py-1 text-xs font-bold rounded-full bg-red-100 text-red-800">Dibatalkan</span>
                            @else
                                <div class="flex items-center gap-2">
                                    <select wire:change="updateStatus({{ $order->id }}, $event.target.value)" aria-label="Status {{ $order->kode }}"
                                            class="field !py-1.5 text-xs">
                                        @if ($order->isAwaitingPayment())<option value="menunggu_pembayaran" selected disabled>Menunggu pembayaran</option>@endif
                                        @foreach (['pending', 'diproses', 'selesai', 'diambil'] as $s)
                                            <option value="{{ $s }}" {{ $order->display_status === $s ? 'selected' : '' }}>{{ $s === 'pending' ? 'Pending' : \App\Models\Order::statusLabel($s) }}</option>
                                        @endforeach
                                    </select>
                                    <button type="button" class="text-xs font-bold text-red-700 hover:underline min-h-9 px-1"
                                            @click="cancelId = {{ $order->id }}; cancelKode = @js($order->kode); reason = ''">Batalkan</button>
                                </div>
                            @endif
                        </td>
                        <td class="px-5 py-4 text-right whitespace-nowrap">
                            <button type="button" class="text-forest-shadow hover:underline font-bold text-xs min-h-9 px-1" wire:click="showDetail({{ $order->id }})"
                                    aria-label="Detail {{ $order->kode }}">Detail</button>
                            @if ($order->payment_status === 'paid' && $order->payment_group)
                                <a href="{{ route('struk', $order->payment_group) }}" class="text-forest-shadow hover:text-forest-shadow/80 font-bold text-xs ml-2">Struk</a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-5 py-12 text-center text-warm-gray">Tidak ada pesanan.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div>
        {{ $orders->links() }}
    </div>

    {{-- Order detail: source, cashier, payment (cash/change) and the status audit trail (GAP-1) --}}
    @if ($detail)
        @php
            $rp = fn ($n) => 'Rp'.number_format((float) $n, 0, ',', '.');
            $pay = $detail->payment;
            $cancel = $detail->cancelLog();
        @endphp
        <div class="fixed inset-0 z-[60] grid place-items-end sm:place-items-center sm:p-4" role="dialog" aria-modal="true" aria-labelledby="detail-t"
             wire:key="detail-{{ $detail->id }}" x-data x-trap.noscroll="true" @keydown.escape.window="$wire.closeDetail()">
            <div class="absolute inset-0 bg-coffee-bean/60" wire:click="closeDetail"></div>
            <div class="relative bg-white w-full sm:max-w-lg max-h-[90vh] overflow-y-auto rounded-t-2xl sm:rounded-2xl p-6 text-sm">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h2 id="detail-t" class="text-xl break-all">{{ $detail->kode }}</h2>
                        @if ($detail->queue_number)<p class="my-1">@include('partials.queue-number', ['order' => $detail, 'size' => 'lg'])</p>@endif
                        <p class="text-warm-gray">{{ $detail->order_date->translatedFormat('d M Y H:i') }} · {{ $detail->tenant->name ?? 'Tenant terhapus' }}</p>
                    </div>
                    <button type="button" class="grid place-items-center w-11 h-11 rounded-lg hover:bg-sage-mist shrink-0" wire:click="closeDetail" aria-label="Tutup detail"><x-icon name="x" /></button>
                </div>

                @if ($cancel)
                    <div class="mt-4 rounded-xl bg-red-50 border border-red-200 p-3 text-red-900" role="note">
                        <p class="font-bold">Dibatalkan oleh {{ $cancel->byUser->name ?? 'pengguna terhapus' }} · {{ $cancel->created_at?->translatedFormat('d M Y H:i') }}</p>
                        <p class="mt-1 break-words">Alasan: {{ $cancel->reason ?? '-' }}</p>
                    </div>
                @endif

                <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5 mt-4">
                    <dt class="text-warm-gray">Sumber</dt><dd class="font-semibold">{{ $detail->isWalkIn() ? 'Walk-in (kasir)' : 'Online' }}</dd>
                    <dt class="text-warm-gray">Pelanggan</dt><dd class="font-semibold break-words">{{ $detail->customer_label }}</dd>
                    @if ($detail->isWalkIn())
                        <dt class="text-warm-gray">Kasir</dt><dd class="font-semibold">{{ $detail->creator->name ?? 'pengguna terhapus' }}</dd>
                    @endif
                    <dt class="text-warm-gray">Status</dt><dd>@include('partials.order-status', ['status' => $detail->status])</dd>
                    <dt class="text-warm-gray">Pembayaran</dt>
                    <dd class="font-semibold">{{ $detail->payment_status === 'paid' ? 'Lunas' : 'Belum lunas' }}{{ $pay ? ' · '.$pay->methodLabel() : '' }}</dd>
                    @if ($pay && $pay->method === 'cash')
                        <dt class="text-warm-gray">Uang diterima</dt><dd class="font-semibold num">{{ $rp($pay->cash_received) }}</dd>
                        <dt class="text-warm-gray">Kembalian</dt><dd class="font-semibold num">{{ $rp($pay->change_amount) }}</dd>
                    @endif
                    @if ($pay?->receiver && $pay->receiver->id !== $detail->created_by)
                        <dt class="text-warm-gray">Diterima oleh</dt><dd class="font-semibold">{{ $pay->receiver->name }}</dd>
                    @endif
                </dl>

                <h3 class="font-bold mt-5 mb-2">Item</h3>
                <ul class="space-y-1">
                    @foreach ($detail->orderItems as $item)
                        <li class="flex justify-between gap-3"><span class="break-words">{{ $item->qty }}× {{ $item->name }}@if ($item->options_label)<span class="block text-xs text-warm-gray font-normal" data-item-options>{{ $item->options_label }}</span>@endif</span><span class="num shrink-0">{{ $rp($item->subtotal) }}</span></li>
                    @endforeach
                    <li class="flex justify-between font-bold border-t border-warm-sand pt-1 mt-1"><span>Total</span><span class="num">{{ $rp($detail->total) }}</span></li>
                </ul>

                <h3 class="font-bold mt-5 mb-2">Riwayat status</h3>
                @if ($detail->statusLogs->isEmpty())
                    <p class="text-warm-gray">Belum ada riwayat (pesanan lama).</p>
                @else
                    <ol class="space-y-2 border-l-2 border-warm-sand pl-4">
                        @foreach ($detail->statusLogs as $log)
                            <li>
                                <p class="font-semibold">
                                    {{ $log->from_status ? \App\Models\Order::statusLabel($log->from_status).' → ' : 'Dibuat · ' }}{{ \App\Models\Order::statusLabel($log->to_status) }}
                                </p>
                                <p class="text-warm-gray">{{ $log->created_at?->translatedFormat('d M Y H:i') }} · {{ $log->byUser->name ?? 'Sistem' }}</p>
                                @if ($log->reason)
                                    <p class="break-words">Alasan: {{ $log->reason }}</p>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                @endif
            </div>
        </div>
    @endif

    {{-- Admin cancel dialog: reason required, written to order_status_logs --}}
    <div x-show="cancelId" x-cloak class="fixed inset-0 z-[60] grid place-items-end sm:place-items-center sm:p-4" role="alertdialog" aria-modal="true" aria-labelledby="cancel-t" @keydown.escape.window="cancelId = null">
        <div class="absolute inset-0 bg-coffee-bean/60" @click="cancelId = null"></div>
        <form class="relative bg-white w-full sm:max-w-md rounded-t-2xl sm:rounded-2xl p-6" x-trap.noscroll="cancelId" @submit.prevent="$wire.cancel(cancelId, reason)">
            <h2 id="cancel-t" class="text-xl">Batalkan <span x-text="cancelKode"></span>?</h2>
            <p class="text-sm text-warm-gray mt-1">Pesanan batal tidak dihitung sebagai omzet. Alasan dicatat di riwayat status.</p>
            <label for="cancel-reason" class="block text-sm font-semibold mt-4 mb-2">Alasan pembatalan</label>
            <textarea id="cancel-reason" x-model="reason" rows="3" maxlength="255" required minlength="5"
                      class="field w-full @error('cancelReason') field-error @enderror" placeholder="Contoh: salah input menu oleh kasir"></textarea>
            @error('cancelReason')<p class="err">{{ $message }}</p>@enderror
            <div class="grid grid-cols-2 gap-2 mt-6">
                <button type="button" class="btn btn-soft" @click="cancelId = null">Kembali</button>
                <button type="submit" class="btn btn-danger" wire:loading.attr="disabled" wire:target="cancel">Ya, batalkan</button>
            </div>
        </form>
    </div>
</div>
