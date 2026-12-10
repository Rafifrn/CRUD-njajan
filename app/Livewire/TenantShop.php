<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesTenant;
use App\Models\Tenant;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/** Pengaturan Toko: jam buka/tutup + tutup sementara. Tenant always comes from the session user, never from state. */
class TenantShop extends Component
{
    use AuthorizesTenant;

    public string $opensAt = '';

    public string $closesAt = '';

    public bool $isClosed = false;

    public string $notice = '';

    public function mount(): void
    {
        $t = Auth::user()->tenant;
        $this->opensAt = $t->hhmm($t->opens_at) ?? '';
        $this->closesAt = $t->hhmm($t->closes_at) ?? '';
        $this->isClosed = $t->is_temporarily_closed;
    }

    protected function rules(): array
    {
        return Tenant::HOURS_RULES;
    }

    protected function messages(): array
    {
        return Tenant::HOURS_MESSAGES;
    }

    public function saveHours(): void
    {
        $this->validate();

        Auth::user()->tenant->update([
            'opens_at' => $this->opensAt ?: null,
            'closes_at' => $this->closesAt ?: null,
        ]);
        $this->notice = $this->opensAt ? 'Jam buka disimpan.' : 'Jam buka dikosongkan. Toko dianggap selalu buka.';
    }

    /** Flips the stored value (never trusts a client-sent boolean) and saves instantly. */
    public function toggleClosed(): void
    {
        $t = Auth::user()->tenant;
        $t->update(['is_temporarily_closed' => ! $t->is_temporarily_closed]);
        $this->isClosed = $t->is_temporarily_closed;
        $this->notice = $this->isClosed ? 'Toko ditutup sementara.' : 'Toko dibuka kembali.';
    }

    public function render()
    {
        return view('livewire.tenant-shop', ['tenant' => Auth::user()->tenant->refresh()]);
    }
}
