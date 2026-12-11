{{-- Cart contents, rendered twice (desktop aside + mobile sheet). resources/views/user/order.blade.php fills every [data-cart-*] node in render(). --}}
<div class="sheet__body px-4 py-2 lg:px-5" data-cart-scroll>
    <p data-cart-empty class="py-10 text-center text-sm text-warm-gray">Keranjang masih kosong.</p>
    <div data-cart-items class="divide-y divide-warm-sand/60"></div>
</div>
<div data-cart-foot class="hidden sheet__foot lg:px-5">
    <p data-cart-note class="mb-2 text-sm font-semibold text-red-800" role="status"></p>
    <div class="flex items-baseline justify-between">
        <span class="text-sm font-semibold text-warm-gray">Total</span>
        <span data-cart-total class="num text-2xl font-bold">Rp0</span>
    </div>
    <button type="button" data-checkout class="btn btn-primary mt-3 min-h-12 w-full font-bold">Checkout</button>
    <p data-cart-error class="mt-2 hidden text-sm text-red-700" role="alert"></p>
</div>
