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
            <option value="pending">Pending</option>
            <option value="diproses">Diproses</option>
            <option value="selesai">Selesai</option>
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
                            <p class="font-bold text-forest-shadow">{{ $order->kode }}</p>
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
                                        @foreach (['pending', 'diproses', 'selesai'] as $s)
                                            <option value="{{ $s }}" {{ $order->status === $s ? 'selected' : '' }}>{{ ucfirst($s) }}</option>
                                        @endforeach
                                    </select>
                                    <button type="button" class="text-xs font-bold text-red-700 hover:underline min-h-9 px-1"
                                            @click="cancelId = {{ $order->id }}; cancelKode = @js($order->kode); reason = ''">Batalkan</button>
                                </div>
                            @endif
                        </td>
                        <td class="px-5 py-4 text-right">
                            @if ($order->payment_status === 'paid' && $order->payment_group)
                                <a href="{{ route('struk', $order->payment_group) }}" class="text-forest-shadow hover:text-forest-shadow/80 font-bold text-xs">Struk</a>
                            @else
                                <span class="text-warm-gray text-xs">-</span>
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
