<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesTenant;
use App\Models\Makanan;
use App\Models\Minuman;
use App\Services\SquareImage;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Tenant "Menu Saya". One 3-way category maps onto the two legacy tables:
 * Makanan/Jajanan -> makanans (category makanan|jajanan), Minuman -> minumen.
 * Every lookup is scoped by the session user's tenant, never by component state.
 */
class TenantProducts extends Component
{
    use AuthorizesTenant, WithFileUploads;

    public const CATEGORIES = ['makanan' => 'Makanan', 'jajanan' => 'Jajanan', 'minuman' => 'Minuman'];

    public string $search = '';

    public string $filter = 'semua'; // semua | makanan | jajanan | minuman | habis

    // --- add/edit drawer ---
    public bool $showForm = false;

    #[Locked]
    public ?int $editId = null;

    #[Locked]
    public ?string $editType = null; // makanan | minuman (table of the item being edited)

    public string $category = 'makanan';

    public string $name = '';

    public string $description = '';

    public string $price = '';

    public $image;

    #[Locked]
    public string $existingImage = '';

    public bool $removeImage = false;

    public bool $isAvailable = true;

    // --- quick add row ---
    public string $qaName = '';

    public string $qaPrice = '';

    public string $qaCategory = 'makanan';

    #[Computed]
    public function tenant()
    {
        return Auth::user()->tenant;
    }

    protected function rules(): array
    {
        // an item cannot move between the two tables while editing (its id would change)
        $categories = match ($this->editType) {
            'minuman' => ['minuman'],
            'makanan' => ['makanan', 'jajanan'],
            default => array_keys(self::CATEGORIES),
        };

        return $this->productRules('name', 'price', 'category', $categories, $this->editType, $this->editId) + [
            'description' => 'nullable|string|max:500',
            'isAvailable' => 'boolean',
            // validated on selection (updatedImage) so temporaryUrl() never sees a non-image
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:10240',
        ];
    }

    protected function messages(): array
    {
        $file = $this->image && method_exists($this->image, 'getClientOriginalName')
            ? Str::limit($this->image->getClientOriginalName(), 40) : 'ini';

        $messages = [
            'category.in' => 'Minuman tidak bisa dipindah ke Makanan/Jajanan (atau sebaliknya). Hapus menu ini lalu buat baru.',
            'description.max' => 'Deskripsi maksimal 500 karakter.',
            'image.image' => "File “{$file}” bukan gambar. Pilih foto JPG, PNG, atau WEBP.",
            'image.mimes' => "File “{$file}” bukan gambar. Pilih foto JPG, PNG, atau WEBP.",
            'image.max' => 'Ukuran foto maksimal 10 MB. Coba foto dengan resolusi lebih kecil.',
            'image.uploaded' => 'Foto gagal diunggah. Periksa koneksi lalu coba lagi.',
        ];
        foreach (['name' => 'price', 'qaName' => 'qaPrice'] as $n => $p) {
            $messages += [
                "$n.required" => 'Nama menu wajib diisi.',
                "$n.min" => 'Nama menu minimal 2 huruf.',
                "$n.max" => 'Nama menu maksimal 100 karakter.',
                "$p.required" => 'Harga wajib diisi.',
                "$p.integer" => 'Harga harus berupa angka bulat, contoh 15000.',
                "$p.min" => 'Harga minimal Rp100.',
                "$p.max" => 'Harga maksimal Rp10.000.000.',
            ];
        }

        return $messages;
    }

    private function productRules(string $nameKey, string $priceKey, string $catKey, array $categories, ?string $ignoreType, ?int $ignoreId): array
    {
        return [
            $catKey => ['required', Rule::in($categories)],
            $nameKey => ['required', 'string', 'min:2', 'max:100', $this->uniqueName($ignoreType, $ignoreId)],
            $priceKey => ['required', 'integer', 'min:100', 'max:10000000'],
        ];
    }

    /** Unique per tenant across both tables, case-insensitive; soft-deleted items don't count. */
    private function uniqueName(?string $ignoreType, ?int $ignoreId): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignoreType, $ignoreId) {
            // shortcut: sqlite LOWER() folds ASCII only; MySQL's _ci collation handles the rest in production
            $needle = mb_strtolower(trim((string) $value));
            foreach (['makanan', 'minuman'] as $type) {
                $exists = $this->model($type)::where('tenant_id', $this->tenant()->id)
                    ->whereRaw('LOWER(TRIM(name)) = ?', [$needle])
                    ->when($type === $ignoreType && $ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
                    ->exists();
                if ($exists) {
                    $fail('Menu “'.trim((string) $value).'” sudah ada.');

                    return;
                }
            }
        };
    }

    /** @return class-string<Model> */
    private function model(string $type): string
    {
        return match ($type) {
            'makanan' => Makanan::class,
            'minuman' => Minuman::class,
            default => throw (new ModelNotFoundException)->setModel('product'),
        };
    }

    private function find(string $type, int $id): Model
    {
        return $this->model($type)::where('tenant_id', $this->tenant()->id)->findOrFail($id);
    }

    private function writable(): bool
    {
        if ($this->tenant()->is_active) {
            return true;
        }
        $this->dispatch('toast', message: 'Toko kamu sedang dinonaktifkan admin. Menu belum bisa diubah.');

        return false;
    }

    private static function cleanName(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name));
    }

    /**
     * Indonesian Rupiah input -> whole number string: "15.000", "Rp 15.000", "15.000,00" -> "15000".
     * A dot only counts as a thousands separator in groups of exactly 3 digits, so "10.5" / "1.50"
     * stay as typed and the integer rule rejects them instead of silently becoming Rp105 / Rp150.
     */
    private static function cleanPrice(string $price): string
    {
        $price = str_ireplace(['rp', ' '], '', trim($price));

        return preg_match('/^(\d+|\d{1,3}(?:\.\d{3})+)(?:,0{1,2})?$/', $price, $m)
            ? str_replace('.', '', $m[1])
            : $price;
    }

    private static function deleteFile(?string $path): void
    {
        if ($path && ! str_starts_with($path, 'http')) {
            Storage::disk('public')->delete($path);
        }
    }

    public function updatedImage(): void
    {
        $this->resetValidation('image');
        $this->removeImage = false;

        $ext = strtolower((string) $this->image?->getClientOriginalExtension());
        if (in_array($ext, ['heic', 'heif'], true)) {
            $this->image = null;
            $this->addError('image', 'Foto HEIC (format iPhone) belum didukung. Kirim sebagai JPG, atau di iPhone pilih Pengaturan › Kamera › Format › Paling Kompatibel.');

            return;
        }

        try {
            $this->validateOnly('image');
        } catch (ValidationException $e) {
            $this->image = null; // never render a preview for a rejected file
            throw $e;
        }
    }

    public function removePhoto(): void
    {
        $this->image = null;
        $this->removeImage = true;
        $this->resetValidation('image');
    }

    // --- drawer -------------------------------------------------------------------

    public function create(): void
    {
        $this->resetForm();
        $this->showForm = true;
    }

    public function edit(string $type, int $id): void
    {
        $p = $this->find($type, $id);
        $this->resetForm();
        $this->editType = $type;
        $this->editId = $p->id;
        $this->category = $type === 'minuman' ? 'minuman' : $p->category;
        $this->name = $p->name;
        $this->description = (string) $p->description;
        $this->price = (string) (int) $p->price;
        $this->existingImage = (string) $p->image;
        $this->isAvailable = (bool) $p->is_available;
        $this->showForm = true;
    }

    public function closeForm(): void
    {
        $this->resetForm();
    }

    public function save(): void
    {
        if (! $this->writable()) {
            return;
        }
        $this->name = self::cleanName($this->name);
        $this->price = self::cleanPrice($this->price);
        try {
            $this->validate();
        } catch (ValidationException $e) {
            $this->dispatch('form-invalid'); // drawer moves focus to the first invalid field
            throw $e;
        }

        $type = $this->editType ?? ($this->category === 'minuman' ? 'minuman' : 'makanan');
        $product = $this->editId ? $this->find($type, $this->editId) : $this->newProduct($type, $this->name);

        $data = [
            'name' => $this->name,
            'description' => $this->description !== '' ? $this->description : null,
            'price' => (int) $this->price,
            'is_available' => $this->isAvailable,
        ];
        if ($type === 'makanan') {
            $data['category'] = $this->category;
        }

        $old = $product->image;
        if ($this->image) {
            $data['image'] = SquareImage::store($this->image, 'produk');
        } elseif ($this->removeImage) {
            $data['image'] = null;
        }

        $product->fill($data)->save();

        if (array_key_exists('image', $data) && $old !== $data['image']) {
            self::deleteFile($old);
        }

        $this->dispatch('toast', message: $this->editId ? 'Perubahan disimpan.' : "{$this->name} ditambahkan.");
        $this->resetForm();
    }

    public function quickAdd(): void
    {
        if (! $this->writable()) {
            return;
        }
        $this->qaName = self::cleanName($this->qaName);
        $this->qaPrice = self::cleanPrice($this->qaPrice);
        $this->validate($this->productRules('qaName', 'qaPrice', 'qaCategory', array_keys(self::CATEGORIES), null, null));

        $type = $this->qaCategory === 'minuman' ? 'minuman' : 'makanan';
        $product = $this->newProduct($type, $this->qaName);
        $product->fill(['name' => $this->qaName, 'price' => (int) $this->qaPrice, 'is_available' => true]
            + ($type === 'makanan' ? ['category' => $this->qaCategory] : []))->save();

        $this->dispatch('toast', message: "{$this->qaName} ditambahkan. Tambah foto lewat Ubah.");
        $this->dispatch('quick-added');
        $this->reset('qaName', 'qaPrice');
    }

    private function newProduct(string $type, string $name): Model
    {
        $class = $this->model($type);
        $product = new $class;
        $product->tenant_id = $this->tenant()->id;
        $product->slug = Str::slug($name).'-'.Str::lower(Str::random(6));

        return $product;
    }

    // --- list actions ---------------------------------------------------------------

    public function toggleAvailable(string $type, int $id): void
    {
        $p = $this->find($type, $id);
        if (! $this->writable()) {
            return;
        }
        $p->update(['is_available' => ! $p->is_available]);

        $this->dispatch('toast',
            message: $p->name.' ditandai '.($p->is_available ? 'Tersedia' : 'Habis').'.',
            undo: ['type' => $type, 'id' => $p->id],
        );
    }

    public function delete(string $type, int $id): void
    {
        $p = $this->find($type, $id);
        if (! $this->writable()) {
            return;
        }
        // soft delete keeps the row for order history; the photo is no longer needed
        self::deleteFile($p->image);
        $p->forceFill(['image' => null])->save();
        $p->delete();

        if ($this->editId === $id && $this->editType === $type) {
            $this->resetForm();
        }
        $this->dispatch('toast', message: "{$p->name} dihapus.");
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'filter');
    }

    public function resetForm(): void
    {
        $this->reset(['showForm', 'editId', 'editType', 'category', 'name', 'description', 'price', 'image', 'existingImage', 'removeImage', 'isAvailable']);
        $this->resetValidation();
    }

    public function placeholder()
    {
        return view('livewire.partials.menu-skeleton');
    }

    public function render()
    {
        $tid = $this->tenant()->id;
        $url = fn (?string $img) => $img ? (str_starts_with($img, 'http') ? $img : asset('storage/'.$img)) : null;
        $row = fn (Model $p, string $type) => [
            'key' => $type.'-'.$p->id, 'type' => $type, 'id' => $p->id, 'name' => $p->name,
            'category' => $type === 'minuman' ? 'minuman' : $p->category,
            'price' => (int) $p->price, 'available' => (bool) $p->is_available, 'img' => $url($p->image),
        ];

        // shortcut: a tenant menu is tens of items, so filter/count in PHP; move to SQL if menus reach thousands
        $all = Makanan::where('tenant_id', $tid)->get()->map(fn ($p) => $row($p, 'makanan'))
            ->concat(Minuman::where('tenant_id', $tid)->get()->map(fn ($p) => $row($p, 'minuman')))
            ->sortBy(fn ($r) => mb_strtolower($r['name']))->values();

        $needle = mb_strtolower(trim($this->search));
        $items = $all
            ->when($needle !== '', fn ($c) => $c->filter(fn ($r) => str_contains(mb_strtolower($r['name']), $needle)))
            ->filter(fn ($r) => match ($this->filter) {
                'habis' => ! $r['available'],
                'makanan', 'jajanan', 'minuman' => $r['category'] === $this->filter,
                default => true,
            })->values();

        $counts = ['semua' => $all->count(), 'habis' => $all->where('available', false)->count()]
            + $all->countBy('category')->all();

        $preview = null;
        if ($this->image && ! $this->getErrorBag()->has('image') && $this->image->isPreviewable()) {
            $preview = $this->image->temporaryUrl();
        } elseif (! $this->removeImage) {
            $preview = $url($this->existingImage ?: null);
        }

        return view('livewire.tenant-products', [
            'tenant' => $this->tenant(),
            'all' => $all,
            'items' => $items,
            'counts' => $counts,
            'preview' => $preview,
        ]);
    }
}
