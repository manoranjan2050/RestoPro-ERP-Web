<?php

namespace App\Models;

use App\Models\Concerns\StoresPlainDate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One khata line. Always create/delete through App\Services\Khata so the day's Cash Collection stays right. */
class CustomerEntry extends Model
{
    use StoresPlainDate;

    public const PHOTO_DISK = 'local';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['date' => 'date', 'due_date' => 'date', 'amount' => 'decimal:2', 'in_sales' => 'boolean'];
    }

    protected function plainDateColumns(): array
    {
        return ['date', 'due_date'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function isCredit(): bool
    {
        return $this->type === 'credit';
    }

    public function title(): string
    {
        return $this->isCredit()
            ? ($this->order ? 'Bill '.$this->order->ref() : 'Credit given')
            : 'Payment received'.($this->mode ? ' · '.(OrderPayment::MODES[$this->mode][0] ?? $this->mode) : '');
    }
}
