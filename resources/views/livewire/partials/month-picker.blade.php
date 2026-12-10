{{-- Month picker: ‹ [select] ›. Expects $months (newest first) and the component's $bulan. --}}
@php $keys = array_keys($months); $i = array_search($bulan, $keys, true); @endphp
<div class="flex items-center gap-1 card p-1 w-full sm:w-auto" role="group" aria-label="Pilih bulan">
    <button type="button" wire:click="shiftMonth(-1)" @disabled($i === count($keys) - 1)
            class="grid place-items-center w-11 h-11 rounded-lg hover:bg-sage-mist disabled:opacity-30 disabled:cursor-not-allowed" aria-label="Bulan sebelumnya">
        <x-icon name="chevron" class="w-5 h-5 rotate-90" />
    </button>
    <label class="flex-1 sm:flex-none">
        <span class="sr-only">Bulan</span>
        <select wire:model.live="bulan" class="appearance-none w-full sm:w-48 min-h-11 rounded-lg px-3 text-center font-bold bg-transparent hover:bg-sage-mist focus:outline-none">
            @foreach ($months as $key => $label)
                <option value="{{ $key }}">{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <button type="button" wire:click="shiftMonth(1)" @disabled($i === 0)
            class="grid place-items-center w-11 h-11 rounded-lg hover:bg-sage-mist disabled:opacity-30 disabled:cursor-not-allowed" aria-label="Bulan berikutnya">
        <x-icon name="chevron" class="w-5 h-5 -rotate-90" />
    </button>
</div>
