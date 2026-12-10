<?php

namespace App\Livewire\Concerns;

/**
 * Same as AuthorizesAdmin, for tenant (kasir) components: role tenant AND linked to an existing tenant.
 * Tenant scope always comes from auth()->user()->tenant, never from component state.
 */
trait AuthorizesTenant
{
    public function bootAuthorizesTenant(): void
    {
        $user = auth()->user();
        abort_unless($user?->role === 'tenant', 403, 'Akses ditolak.');
        abort_unless($user->tenant, 403, 'Akun kasir belum terhubung ke toko. Hubungi admin.');
    }
}
