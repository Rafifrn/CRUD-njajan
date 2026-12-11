<div wire:poll.5s.visible class="space-y-6">
    <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
        <div>
            <h1 class="page-title">Pesanan — {{ $tenant->name }}</h1>
            <p class="page-sub">Tanggal: {{ \Carbon\Carbon::parse($tanggal)->translatedFormat('d F Y') }}</p>
        </div>
        <input type="date" wire:model.live="tanggal" class="field">
    </div>

    <!-- Tab aktif / nonaktif -->
    <div class="flex gap-2">
        <button wire:click="setTab('aktif')"
                class="px-6 py-2 rounded-full text-sm font-bold transition {{ $tab === 'aktif' ? 'bg-lime-glow text-coffee-bean' : 'bg-white border border-warm-sand text-forest-shadow hover:border-mauve-bark' }}">
            Aktif ({{ $ordersAktif->count() }})
        </button>
        <button wire:click="setTab('nonaktif')"
                class="px-6 py-2 rounded-full text-sm font-bold transition {{ $tab === 'nonaktif' ? 'bg-lime-glow text-coffee-bean' : 'bg-white border border-warm-sand text-forest-shadow hover:border-mauve-bark' }}">
            Selesai / Batal ({{ $ordersNonaktif->count() }})
        </button>
    </div>

    @if ($tab === 'aktif')
        @forelse ($ordersAktif as $order)
            <div class="card overflow-hidden {{ $order->isWalkIn() ? 'border-l-4 border-l-mauve-bark' : '' }}">
                <div class="px-6 py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-warm-sand/60 bg-sage-mist/60">
                    <div class="flex flex-wrap items-center gap-y-1">
                        @include('partials.queue-number', ['order' => $order, 'size' => 'lg'])
                        <span class="mx-2 text-warm-gray">•</span>
                        <span class="font-bold text-forest-shadow text-lg">{{ $order->kode }}</span>
                        <span class="text-warm-gray mx-2">•</span>
                        <span class="text-forest-shadow">{{ $order->customer_label }}</span>
                        <span class="text-warm-gray mx-2">•</span>
                        <span class="text-xs text-warm-gray">{{ $order->order_date->translatedFormat('H:i') }}</span>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        @include('livewire.partials.walk-in-badge')
                        @if ($order->payment_status === 'paid')
                            <span class="px-3 py-1 text-xs font-bold rounded-full bg-lime-glow text-coffee-bean">Lunas{{ $order->isWalkIn() && $order->payment ? ' · '.$order->payment->methodLabel() : '' }}</span>
                        @else
                            <span class="px-3 py-1 text-xs font-bold rounded-full bg-amber-200 text-coffee-bean">Belum Bayar</span>
                        @endif
                        @if ($order->status === 'pending')
                            <span class="px-3 py-1 text-xs font-bold rounded-full bg-sage-mist text-deep-forest">Menunggu</span>
                            @if ($order->stale_label)
                                {{-- Tertunda: not in the line any more (no countdown, number freed) but the tenant must follow it up --}}
                                <span data-stale-pending class="inline-flex items-center gap-1.5 px-3 py-1 text-xs font-bold rounded-full bg-amber-100 text-amber-900 ring-1 ring-amber-400"><x-icon name="alert" class="w-3.5 h-3.5 shrink-0" />{{ $order->stale_label }}</span>
                            @endif
                        @elseif ($order->status === 'diproses')
                            <span class="px-3 py-1 text-xs font-bold rounded-full bg-amber-200 text-coffee-bean">Diproses</span>
                            @if ($order->eta_seconds !== null)<x-eta-countdown :seconds="$order->eta_seconds" class="text-sm" />@endif
                        @elseif ($order->status === 'selesai')
                            <span class="px-3 py-1 text-xs font-bold rounded-full bg-emerald-50 text-emerald-900 ring-1 ring-emerald-200">Siap diambil</span>
                        @endif
                    </div>
                </div>
                <div class="px-6 py-5">
                    <ul class="space-y-2 text-sm text-forest-shadow">
                        @foreach ($order->orderItems as $item)
                            <li class="flex justify-between py-2 border-b border-warm-sand/40 last:border-0">
                                <span class="font-medium">{{ $item->qty }}× {{ $item->name }}@if ($item->options_label)<span class="block text-xs text-warm-gray font-normal" data-item-options>{{ $item->options_label }}</span>@endif</span>
                                <span class="font-bold">Rp{{ number_format($item->subtotal, 0, ',', '.') }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <div class="flex justify-between font-bold text-forest-shadow text-lg mt-4 pt-4 border-t border-warm-sand/60">
                        <span>Total</span>
                        <span>Rp{{ number_format($order->total, 0, ',', '.') }}</span>
                    </div>

                    <div class="flex flex-wrap gap-2 mt-5">
                        @if ($order->status === 'pending')
                            {{-- the main road goes through Diproses (it starts the customer's countdown); skipping it is the quiet option --}}
                            <button wire:click="updateStatus({{ $order->id }}, 'diproses')" data-primary-action="proses"
                                    class="px-5 py-2 rounded-full bg-lime-glow hover:bg-amber-400 text-coffee-bean font-bold transition">
                                Proses Pesanan
                            </button>
                            <button wire:click="updateStatus({{ $order->id }}, 'selesai')" data-skip-action
                                    class="px-4 py-2 rounded-full text-sm font-semibold text-warm-gray ring-1 ring-warm-sand hover:bg-sage-mist transition">
                                Langsung siap diambil
                            </button>
                        @elseif ($order->status === 'diproses')
                            <button wire:click="updateStatus({{ $order->id }}, 'selesai')" data-primary-action="siap"
                                    class="px-5 py-2 rounded-full bg-lime-glow hover:bg-amber-400 text-coffee-bean font-bold transition">
                                Siap diambil
                            </button>
                        @elseif ($order->status === 'selesai')
                            <button wire:click="updateStatus({{ $order->id }}, 'diambil')" data-primary-action="diambil"
                                    class="px-5 py-2 rounded-full bg-lime-glow hover:bg-amber-400 text-coffee-bean font-bold transition">
                                Sudah diambil
                            </button>
                        @endif
                    </div>
                </div>
            </div>
        @empty
            <div class="text-center py-16 card">
                <x-icon name="inbox" class="w-12 h-12 mx-auto text-warm-gray mb-3" />
                <p class="text-lg text-warm-gray">Tidak ada pesanan aktif hari ini.</p>
            </div>
        @endforelse
    @else
        @forelse ($ordersNonaktif as $order)
            <div class="card overflow-hidden opacity-70">
                <div class="px-6 py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-warm-sand/60">
                    <div class="flex flex-wrap items-center gap-y-1">
                        @include('partials.queue-number', ['order' => $order, 'size' => 'sm'])
                        <span class="mx-2 text-warm-gray">•</span>
                        <span class="font-bold text-forest-shadow">{{ $order->kode }}</span>
                        <span class="text-warm-gray mx-2">•</span>
                        <span class="text-forest-shadow">{{ $order->customer_label }}</span>
                        <span class="text-warm-gray mx-2">•</span>
                        <span class="text-xs text-warm-gray">{{ $order->order_date->translatedFormat('H:i') }}</span>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        @include('livewire.partials.walk-in-badge')
                        @if ($order->display_status === 'diambil')
                            <span class="px-3 py-1 text-xs font-bold rounded-full bg-emerald-700 text-white">Selesai</span>
                        @else
                            <span class="px-3 py-1 text-xs font-bold rounded-full bg-red-100 text-red-800">Dibatalkan</span>
                        @endif
                    </div>
                </div>
                <div class="px-6 py-5">
                    <ul class="space-y-1 text-sm text-forest-shadow">
                        @foreach ($order->orderItems as $item)
                            <li class="flex justify-between">
                                <span>{{ $item->qty }}× {{ $item->name }}@if ($item->options_label)<span class="block text-xs text-warm-gray font-normal" data-item-options>{{ $item->options_label }}</span>@endif</span>
                                <span>Rp{{ number_format($item->subtotal, 0, ',', '.') }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <div class="flex justify-between font-bold text-forest-shadow mt-3 pt-3 border-t border-warm-sand/60">
                        <span>Total</span>
                        <span>Rp{{ number_format($order->total, 0, ',', '.') }}</span>
                    </div>
                </div>
            </div>
        @empty
            <div class="text-center py-16 card">
                
                <p class="text-lg text-warm-gray">Belum ada pesanan selesai hari ini.</p>
            </div>
        @endforelse
    @endif
</div>
