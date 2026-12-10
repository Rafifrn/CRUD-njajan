<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\Auth;

class IsTenant
{
    public function handle($request, Closure $next)
    {
        $user = Auth::user();

        abort_unless($user?->role === 'tenant', 403, 'Akses ditolak.');
        // misconfigured account (no / deleted tenant) used to 500 on every tenant page
        abort_unless($user->tenant, 403, 'Akun kasir belum terhubung ke toko. Hubungi admin.');

        return $next($request);
    }
}
