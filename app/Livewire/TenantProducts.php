<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesTenant;
use App\Models\Makanan;
use App\Models\Minuman;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Services\SquareImage;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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

    public string $calories = '';

    public string $prepMinutes = '';

    /**
     * Option-group builder state. Client-editable, so every id in here is re-checked against the product's
     * own rows on save (syncGroups) and every field is re-validated.
     *
     * @var array<int, array{id:?int,k:string,name:string,selection:string,required:bool,options:array<int, array{id:?int,k:string,name:string,delta:string}>}>
     */
    public array $groups = [];

    /** Set when a client sync carried more groups/options than the limits allow (tampering): save() refuses. */
    #[Locked]
    public bool $groupsInvalid = false;

    // --- quick add row ---
    public string $qaName = '';

    public string $qaPrice = '';

    public string $qaCategory = 'makanan';

    public string $qaCalories = '';

    public string $qaPrepMinutes = '';

    #[Computed]
    public function tenant()
    {
        return Auth::user()->tenant;
    }

    private const CALORIES_RULE = 'required|integer|min:0|max:5000';

    private const PREP_RULE = 'required|integer|min:1|max:120';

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
            'calories' => self::CALORIES_RULE,
            'prepMinutes' => self::PREP_RULE,
            'groups' => 'array|max:'.ProductOptionGroup::MAX_GROUPS,
            'groups.*.name' => ['required', 'string', 'max:40', $this->uniqueLabel('Grup')],
            'groups.*.selection' => 'required|in:single,multiple',
            'groups.*.required' => 'boolean',
            'groups.*.options' => 'required|array|min:1|max:'.ProductOptionGroup::MAX_OPTIONS,
            'groups.*.options.*.name' => ['required', 'string', 'max:40', $this->uniqueLabel('Opsi')],
            'groups.*.options.*.delta' => 'required|integer|min:0|max:'.ProductOption::MAX_DELTA,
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
            'calories.required' => 'Kalori wajib diisi (boleh 0).',
            'calories.integer' => 'Kalori harus angka bulat, contoh 450.',
            'calories.min' => 'Kalori minimal 0.',
            'calories.max' => 'Kalori maksimal 5000 kkal.',
            'groups.max' => 'Maksimal '.ProductOptionGroup::MAX_GROUPS.' grup opsi per menu.',
            'groups.*.name.required' => 'Nama grup wajib diisi, contoh Ukuran.',
            'groups.*.name.max' => 'Nama grup maksimal 40 karakter.',
            'groups.*.selection.*' => 'Pilih satu atau boleh banyak.',
            'groups.*.options.required' => 'Tambahkan minimal 1 opsi.',
            'groups.*.options.min' => 'Tambahkan minimal 1 opsi.',
            'groups.*.options.max' => 'Maksimal '.ProductOptionGroup::MAX_OPTIONS.' opsi per grup.',
            'groups.*.options.*.name.required' => 'Nama opsi wajib diisi.',
            'groups.*.options.*.name.max' => 'Nama opsi maksimal 40 karakter.',
            'groups.*.options.*.delta.required' => 'Isi tambahan harga (0 jika gratis).',
            'groups.*.options.*.delta.integer' => 'Tambahan harga harus angka bulat, contoh 3000.',
            'groups.*.options.*.delta.min' => 'Tambahan harga tidak boleh negatif.',
            'groups.*.options.*.delta.max' => 'Tambahan harga maksimal Rp1.000.000.',
            'image.uploaded' => 'Foto gagal diunggah. Periksa koneksi lalu coba lagi.',
        ];
        foreach (['prepMinutes', 'qaPrepMinutes'] as $k) {
            $messages += [
                "$k.required" => 'Estimasi waktu siap wajib diisi, contoh 10 (menit).',
                "$k.integer" => 'Estimasi waktu harus angka bulat menit, contoh 10.',
                "$k.min" => 'Estimasi waktu minimal 1 menit.',
                "$k.max" => 'Estimasi waktu maksimal 120 menit.',
            ];
        }
        $messages += [
            'qaCalories.required' => 'Kalori wajib diisi (boleh 0).',
            'qaCalories.integer' => 'Kalori harus angka bulat.',
            'qaCalories.min' => 'Kalori minimal 0.',
            'qaCalories.max' => 'Kalori maksimal 5000 kkal.',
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

    /**
     * Case-insensitive duplicate check among siblings: group names per product, option names per group.
     * O(n): first index of each lowercased name per sibling list is built once per validation run (hash set).
     */
    private function uniqueLabel(string $what): Closure
    {
        $firstSeen = []; // "parent path" => [lowercased name => first index]

        return function (string $attribute, mixed $value, Closure $fail) use ($what, &$firstSeen) {
            $parts = explode('.', $attribute); // groups.{i}.name | groups.{i}.options.{j}.name
            $self = (int) ($what === 'Grup' ? $parts[1] : $parts[3]);
            $parent = $what === 'Grup' ? '' : $parts[1];
            $firstSeen[$parent] ??= (function () use ($what, $parent) {
                $map = [];
                $list = $what === 'Grup' ? $this->groups : ($this->groups[(int) $parent]['options'] ?? []);
                foreach ($list as $j => $row) {
                    $map[mb_strtolower(trim((string) ($row['name'] ?? '')))] ??= $j;
                }

                return $map;
            })();
            $needle = mb_strtolower(trim((string) $value));
            if (isset($firstSeen[$parent][$needle]) && $firstSeen[$parent][$needle] < $self) {
                $fail("$what “".trim((string) $value).'” dipakai dua kali. Pakai nama lain.');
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
        $this->calories = (string) $p->calories; // legacy NULL -> empty: the tenant must fill it before saving
        $this->prepMinutes = (string) $p->prep_minutes; // legacy NULL -> empty, same
        $this->groups = $p->optionGroups()->with('options')->get()->map(fn ($g) => [
            'id' => $g->id, 'k' => 'g'.$g->id, 'name' => $g->name, 'selection' => $g->selection, 'required' => $g->is_required,
            'options' => $g->options->map(fn ($o) => ['id' => $o->id, 'k' => 'o'.$o->id, 'name' => $o->name, 'delta' => (string) $o->price_delta])->all(),
        ])->all();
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
        $this->calories = trim($this->calories);
        $this->prepMinutes = trim($this->prepMinutes);
        if ($this->groupsInvalid) {
            $this->addError('groups', 'Terlalu banyak grup/opsi. Maksimal '.ProductOptionGroup::MAX_GROUPS.' grup dan '.ProductOptionGroup::MAX_OPTIONS.' opsi per grup.');
            $this->dispatch('form-invalid');

            return;
        }
        $this->groups = self::cleanGroups($this->groups);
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
            'calories' => (int) $this->calories,
            'prep_minutes' => (int) $this->prepMinutes,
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

        DB::transaction(function () use ($product, $data, $type) {
            $product->fill($data)->save();
            $this->syncGroups($product, $type);
        });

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
        $this->qaCalories = trim($this->qaCalories);
        $this->qaPrepMinutes = trim($this->qaPrepMinutes);
        $this->validate($this->productRules('qaName', 'qaPrice', 'qaCategory', array_keys(self::CATEGORIES), null, null) + ['qaCalories' => self::CALORIES_RULE, 'qaPrepMinutes' => self::PREP_RULE]);

        $type = $this->qaCategory === 'minuman' ? 'minuman' : 'makanan';
        $product = $this->newProduct($type, $this->qaName);
        $product->fill(['name' => $this->qaName, 'price' => (int) $this->qaPrice, 'calories' => (int) $this->qaCalories, 'prep_minutes' => (int) $this->qaPrepMinutes, 'is_available' => true]
            + ($type === 'makanan' ? ['category' => $this->qaCategory] : []))->save();

        $this->dispatch('toast', message: "{$this->qaName} ditambahkan. Tambah foto lewat Ubah.");
        $this->dispatch('quick-added');
        $this->reset('qaName', 'qaPrice', 'qaCalories', 'qaPrepMinutes');
    }

    private function newProduct(string $type, string $name): Model
    {
        $class = $this->model($type);
        $product = new $class;
        $product->tenant_id = $this->tenant()->id;
        $product->slug = Str::slug($name).'-'.Str::lower(Str::random(6));

        return $product;
    }

    // --- option groups builder -------------------------------------------------------

    private static function blankOption(): array
    {
        return ['id' => null, 'k' => Str::random(8), 'name' => '', 'delta' => '0'];
    }

    /** Quick-start chips pass a name ("Ukuran", "Topping/Add on", …); a blank group starts with one empty option row. */
    public function addGroup(string $name = ''): void
    {
        if (count($this->groups) >= ProductOptionGroup::MAX_GROUPS) {
            $this->dispatch('toast', message: 'Maksimal '.ProductOptionGroup::MAX_GROUPS.' grup opsi per menu.');

            return;
        }
        $this->groups[] = [
            'id' => null, 'k' => Str::random(8), 'name' => mb_substr(self::cleanName($name), 0, 40),
            'selection' => 'single', 'required' => false, 'options' => [self::blankOption()],
        ];
        $i = array_key_last($this->groups);
        $this->dispatch('focus-field', id: $name === '' ? "g-$i-name" : "g-$i-o-0-name");
    }

    public function removeGroup(int $g): void
    {
        unset($this->groups[$g]);
        $this->groups = array_values($this->groups);
    }

    public function addOption(int $g): void
    {
        if (! isset($this->groups[$g])) {
            return;
        }
        if (count($this->groups[$g]['options']) >= ProductOptionGroup::MAX_OPTIONS) {
            $this->dispatch('toast', message: 'Maksimal '.ProductOptionGroup::MAX_OPTIONS.' opsi per grup.');

            return;
        }
        $this->groups[$g]['options'][] = self::blankOption();
        $this->dispatch('focus-field', id: "g-$g-o-".array_key_last($this->groups[$g]['options']).'-name');
    }

    public function removeOption(int $g, int $o): void
    {
        if (isset($this->groups[$g]['options'][$o])) {
            unset($this->groups[$g]['options'][$o]);
            $this->groups[$g]['options'] = array_values($this->groups[$g]['options']);
        }
    }

    /**
     * Runs on every client sync of the builder tree. Bounds it BEFORE anything iterates it (render, cleanGroups,
     * validator: OWASP resource limits) and normalises a malformed shape instead of letting render() 500.
     */
    public function updatedGroups(): void
    {
        $this->groupsInvalid = false;
        if (! is_array($this->groups)) {
            $this->groups = [];
        }
        if (count($this->groups) > ProductOptionGroup::MAX_GROUPS) {
            $this->groupsInvalid = true;
            $this->groups = array_slice($this->groups, 0, ProductOptionGroup::MAX_GROUPS, true);
        }
        foreach ($this->groups as $gi => $g) {
            if (is_array($g) && is_array($g['options'] ?? null) && count($g['options']) > ProductOptionGroup::MAX_OPTIONS) {
                $this->groupsInvalid = true;
                $this->groups[$gi]['options'] = array_slice($g['options'], 0, ProductOptionGroup::MAX_OPTIONS, true);
            }
        }
        if ($this->groupsInvalid) {
            $this->addError('groups', 'Terlalu banyak grup/opsi. Maksimal '.ProductOptionGroup::MAX_GROUPS.' grup dan '.ProductOptionGroup::MAX_OPTIONS.' opsi per grup.');
        }
        if (! self::groupsCanonical($this->groups)) {
            $this->groups = self::cleanGroups($this->groups);
        }
    }

    /** True when every group/option has the exact shape the Blade view and validator rely on. */
    private static function groupsCanonical(array $groups): bool
    {
        foreach ($groups as $g) {
            if (! is_array($g) || ! is_string($g['k'] ?? null) || ! is_string($g['name'] ?? null) || ! is_string($g['selection'] ?? null) || ! is_bool($g['required'] ?? null) || ! is_array($g['options'] ?? null)) {
                return false;
            }
            foreach ($g['options'] as $o) {
                if (! is_array($o) || ! is_string($o['k'] ?? null) || ! is_string($o['name'] ?? null) || ! is_string($o['delta'] ?? null)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Rebuilds the client-supplied tree into the canonical shape (drops junk/non-scalars) before validation. */
    private static function cleanGroups(mixed $groups): array
    {
        $str = fn ($v) => is_scalar($v) ? mb_substr((string) $v, 0, 200) : ''; // cap length: the max:40 rule still rejects, but cleaning stays cheap
        $out = [];
        foreach (is_array($groups) ? $groups : [] as $g) {
            if (! is_array($g)) {
                continue;
            }
            $options = [];
            foreach (is_array($g['options'] ?? null) ? $g['options'] : [] as $o) {
                if (! is_array($o)) {
                    continue;
                }
                $delta = self::cleanPrice($str($o['delta'] ?? ''));
                $options[] = ['id' => isset($o['id']) && is_numeric($o['id']) ? (int) $o['id'] : null, 'k' => $str($o['k'] ?? Str::random(8)),
                    'name' => self::cleanName($str($o['name'] ?? '')), 'delta' => $delta === '' ? '0' : $delta];
            }
            $out[] = ['id' => isset($g['id']) && is_numeric($g['id']) ? (int) $g['id'] : null, 'k' => $str($g['k'] ?? Str::random(8)),
                'name' => self::cleanName($str($g['name'] ?? '')), 'selection' => $str($g['selection'] ?? 'single'),
                'required' => (bool) ($g['required'] ?? false), 'options' => $options];
        }

        return $out;
    }

    /**
     * Mirrors the builder onto the DB. Ids from the client only count when they already belong to THIS product
     * (otherwise the row is treated as new), so another tenant's group/option can never be adopted or edited.
     */
    private function syncGroups(Model $product, string $type): void
    {
        $existing = $product->optionGroups()->with('options')->get()->keyBy('id');
        $keep = [];

        foreach ($this->groups as $gi => $g) {
            $group = $existing[$g['id']] ?? new ProductOptionGroup(['product_type' => $type, 'product_id' => $product->id]);
            $group->fill(['name' => $g['name'], 'selection' => $g['selection'], 'is_required' => $g['required'], 'sort' => $gi])->save();
            $keep[] = $group->id;

            $have = $group->wasRecentlyCreated ? collect() : $group->options->keyBy('id');
            $keepOpts = [];
            foreach ($g['options'] as $oi => $o) {
                $opt = $have[$o['id']] ?? new ProductOption(['group_id' => $group->id]);
                $opt->fill(['name' => $o['name'], 'price_delta' => (int) $o['delta'], 'sort' => $oi])->save();
                $keepOpts[] = $opt->id;
            }
            ProductOption::where('group_id', $group->id)->whereNotIn('id', $keepOpts)->delete();
        }

        // cascade removes their options; order_items keep their own snapshot
        $existing->keys()->diff($keep)->whenNotEmpty(fn ($ids) => ProductOptionGroup::whereIn('id', $ids)->delete());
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
        $this->reset(['showForm', 'editId', 'editType', 'category', 'name', 'description', 'price', 'image', 'existingImage', 'removeImage', 'isAvailable', 'calories', 'prepMinutes', 'groups', 'groupsInvalid']);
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
        $groupCounts = collect(['makanan', 'minuman'])->mapWithKeys(fn ($t) => [$t => ProductOptionGroup::where('product_type', $t)
            ->whereIn('product_id', $this->model($t)::where('tenant_id', $tid)->select('id'))
            ->selectRaw('product_id, count(*) as n')->groupBy('product_id')->pluck('n', 'product_id')]);
        $row = fn (Model $p, string $type) => [
            'key' => $type.'-'.$p->id, 'type' => $type, 'id' => $p->id, 'name' => $p->name,
            'category' => $type === 'minuman' ? 'minuman' : $p->category,
            'price' => (int) $p->price, 'available' => (bool) $p->is_available, 'img' => $url($p->image),
            'calories' => $p->calories, 'prep' => $p->prep_minutes, 'groups' => $groupCounts[$type][$p->id] ?? 0,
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
