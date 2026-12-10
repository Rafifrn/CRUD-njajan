<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class Tenant extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'description',
        'logo',
        'is_active',
        'opens_at',
        'closes_at',
        'is_temporarily_closed',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_temporarily_closed' => 'boolean',
    ];

    public const TZ = 'Asia/Jakarta';

    /** Shared by the tenant settings page and the admin form (properties opensAt / closesAt). Both set or both empty. */
    public const HOURS_RULES = [
        'opensAt' => ['nullable', 'required_with:closesAt', 'date_format:H:i'],
        'closesAt' => ['nullable', 'required_with:opensAt', 'date_format:H:i', 'different:opensAt'],
    ];

    public const HOURS_MESSAGES = [
        'opensAt.required_with' => 'Isi jam buka, atau kosongkan keduanya.',
        'closesAt.required_with' => 'Isi jam tutup, atau kosongkan keduanya.',
        'opensAt.date_format' => 'Jam buka tidak valid. Contoh: 08:00.',
        'closesAt.date_format' => 'Jam tutup tidak valid. Contoh: 17:00.',
        'closesAt.different' => 'Jam tutup tidak boleh sama dengan jam buka.',
    ];

    /** Single source of truth for "can this tenant take orders right now". Null hours = not set = open. */
    public function isOpenAt(Carbon $now): bool
    {
        if ($this->is_temporarily_closed) {
            return false;
        }
        $opens = $this->hhmm($this->opens_at);
        $closes = $this->hhmm($this->closes_at);
        if ($opens === null || $closes === null) {
            return true;
        }

        $t = $now->copy()->setTimezone(self::TZ)->format('H:i');

        // opens < closes: same-day window; otherwise it spans midnight (e.g. 18:00–02:00). Close minute is exclusive.
        return $opens < $closes ? ($t >= $opens && $t < $closes) : ($t >= $opens || $t < $closes);
    }

    public function isOpenNow(): bool
    {
        return $this->isOpenAt(now());
    }

    /** "Tutup sementara" | "Buka 08:00" while closed, null while open. */
    public function nextOpeningLabel(): ?string
    {
        if ($this->isOpenNow()) {
            return null;
        }

        return $this->is_temporarily_closed ? 'Tutup sementara' : 'Buka '.$this->hhmm($this->opens_at);
    }

    public function hasHours(): bool
    {
        return $this->hhmm($this->opens_at) !== null && $this->hhmm($this->closes_at) !== null;
    }

    /** 'H:i' from a TIME column value ('08:00:00' on MySQL, whatever was written on sqlite) or null. */
    public function hhmm(?string $time): ?string
    {
        return $time ? substr($time, 0, 5) : null;
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function makanans()
    {
        return $this->hasMany(Makanan::class);
    }

    public function minumen()
    {
        return $this->hasMany(Minuman::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }
}
