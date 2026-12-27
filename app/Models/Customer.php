<?php

namespace App\Models;

use App\Models\Concerns\StoresPlainDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use StoresPlainDate;

    protected $fillable = ['name', 'mobile', 'email', 'address', 'birthday', 'anniversary', 'gstin', 'note'];

    protected $hidden = ['share_pin'];

    protected $attributes = ['share_enabled' => true];

    protected function casts(): array
    {
        return ['birthday' => 'date', 'anniversary' => 'date', 'share_enabled' => 'boolean', 'reminded_at' => 'datetime'];
    }

    protected function plainDateColumns(): array
    {
        return ['birthday', 'anniversary'];
    }

    /** Khata lines (credit given / money received). */
    public function entries(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CustomerEntry::class);
    }

    /** Session flag that the khata PIN was entered. Tied to token + PIN, so a new link or PIN locks it again. */
    public function khataSessionKey(): string
    {
        return 'khata-ok.'.$this->id.'.'.md5($this->share_token.'|'.$this->share_pin);
    }

    public function khataLocked(): bool
    {
        return $this->share_pin && ! session()->get($this->khataSessionKey());
    }

    public function scopeSearch(Builder $q, ?string $term): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $q;
        }
        $digits = preg_replace('/\D/', '', $term);

        return $q->where(fn ($w) => $w->where('name', 'like', "%{$term}%")
            ->when(strlen($digits) >= 3, fn ($x) => $x->orWhere('mobile', 'like', "%{$digits}%")));
    }

    public function initials(): string
    {
        $p = preg_split('/\s+/', trim($this->name)) ?: [];

        return mb_strtoupper(mb_substr($p[0] ?? 'C', 0, 1).(count($p) > 1 ? mb_substr(end($p), 0, 1) : ''));
    }

    public function whatsappUrl(string $text = ''): ?string
    {
        return $this->mobile ? 'https://wa.me/91'.$this->mobile.($text !== '' ? '?text='.rawurlencode($text) : '') : null;
    }
}
