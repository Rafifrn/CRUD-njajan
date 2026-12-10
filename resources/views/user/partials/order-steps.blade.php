{{-- Dipesan → Diproses → Siap diambil. Static markup; resources/js/order-live.js animates it only on a live status change. --}}
@php $step = ['pending' => 0, 'diproses' => 1, 'selesai' => 2][$status] ?? null; @endphp
@if ($step !== null)
<div class="order-steps" style="--fill: {{ $step / 2 }}" data-steps>
    <div class="order-steps__track" aria-hidden="true"><div class="order-steps__fill" data-steps-fill></div></div>
    <ol class="order-steps__list" aria-label="Progres pesanan">
        @foreach (['Dipesan', 'Diproses', 'Siap diambil'] as $i => $name)
            <li class="order-step" data-state="{{ $i < $step ? 'done' : ($i === $step ? 'current' : 'todo') }}" @if ($i === $step) aria-current="step" @endif>
                <span class="order-step__dot" aria-hidden="true" @if ($i === $step) data-step-dot @endif>
                    @if ($i === 2 && $step === 2)
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round" data-check><path d="M4 12l5 5L20 6" pathLength="1" /></svg>
                    @endif
                </span>
                <span class="order-step__label">{{ $name }}</span>
            </li>
        @endforeach
    </ol>
</div>
@endif
