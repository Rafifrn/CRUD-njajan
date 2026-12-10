<div class="space-y-5" aria-busy="true">
    <span class="sr-only">Memuat menu</span>
    <div class="space-y-2"><div class="skeleton h-8 w-44"></div><div class="skeleton h-4 w-28"></div></div>
    <div class="skeleton h-12 w-full"></div>
    <div class="grid gap-3 md:grid-cols-2">
        @for ($i = 0; $i < 4; $i++)
            <div class="card p-3 flex gap-3">
                <div class="skeleton w-20 h-20 rounded-xl"></div>
                <div class="flex-1 space-y-2"><div class="skeleton h-4 w-2/3"></div><div class="skeleton h-4 w-1/3"></div><div class="skeleton h-8 w-1/2"></div></div>
            </div>
        @endfor
    </div>
</div>
