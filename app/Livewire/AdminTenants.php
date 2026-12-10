<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesAdmin;
use App\Models\Tenant;
use App\Services\SquareImage;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\WithFileUploads;

class AdminTenants extends Component
{
    use AuthorizesAdmin, WithFileUploads;

    public ?int $editId = null;

    public string $name = '';

    public string $description = '';

    public string $slug = '';

    public $logo;

    public string $existingLogo = '';

    public bool $isActive = true;

    public string $opensAt = '';

    public string $closesAt = '';

    public bool $isTemporarilyClosed = false;

    protected function messages(): array
    {
        return [
            'image.max' => 'Ukuran gambar maksimal 1 MB.',
            'image.dimensions' => 'Gambar harus persegi (rasio 1:1).',
            'logo.max' => 'Ukuran logo maksimal 10 MB.',
        ] + Tenant::HOURS_MESSAGES;
    }

    protected function rules(): array
    {
        return [
            'name' => 'required|min:2',
            'description' => 'nullable',
            'logo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:10240',
        ] + Tenant::HOURS_RULES;
    }

    public function edit(int $id): void
    {
        $t = Tenant::findOrFail($id);
        $this->resetValidation();
        $this->editId = $t->id;
        $this->name = $t->name;
        $this->description = $t->description ?? '';
        $this->slug = $t->slug;
        $this->existingLogo = $t->logo ?? '';
        $this->isActive = (bool) $t->is_active;
        $this->opensAt = $t->hhmm($t->opens_at) ?? '';
        $this->closesAt = $t->hhmm($t->closes_at) ?? '';
        $this->isTemporarilyClosed = $t->is_temporarily_closed;
        $this->logo = null;
    }

    public function save(): void
    {
        $this->validate();

        $data = [
            'name' => $this->name,
            'description' => $this->description,
            'is_active' => $this->isActive,
            'opens_at' => $this->opensAt ?: null,
            'closes_at' => $this->closesAt ?: null,
            'is_temporarily_closed' => $this->isTemporarilyClosed,
        ];

        if ($this->logo) {
            $data['logo'] = SquareImage::store($this->logo, 'tenants');
        }

        if ($this->editId) {
            $t = Tenant::findOrFail($this->editId);
            $t->update($data + ['slug' => $this->slug]);
        } else {
            $data['slug'] = Str::slug($this->name).'-'.Str::lower(Str::random(5));
            Tenant::create($data);
        }

        $this->resetForm();
    }

    public function delete(int $id): void
    {
        Tenant::findOrFail($id)->delete();
        if ($this->editId === $id) {
            $this->resetForm();
        }
    }

    public function toggleActive(int $id): void
    {
        $t = Tenant::findOrFail($id);
        $t->update(['is_active' => ! $t->is_active]);
    }

    public function resetForm(): void
    {
        $this->reset(['editId', 'name', 'description', 'slug', 'logo', 'existingLogo', 'isActive', 'opensAt', 'closesAt', 'isTemporarilyClosed']);
        $this->isActive = true;
    }

    public function render()
    {
        return view('livewire.admin-tenants', [
            'tenants' => Tenant::withCount(['makanans', 'minumen', 'orders'])->orderBy('name')->get(),
        ]);
    }
}
