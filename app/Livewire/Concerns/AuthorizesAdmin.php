<?php

namespace App\Livewire\Concerns;

/**
 * Livewire runs boot{TraitName}() on the initial render AND on every subsequent
 * action request, so this guards mount() and every mutating action — not only the route.
 * https://livewire.laravel.com/docs/4.x/security
 */
trait AuthorizesAdmin
{
    public function bootAuthorizesAdmin(): void
    {
        abort_unless(auth()->user()?->role === 'admin', 403, 'Akses ditolak.');
    }
}
