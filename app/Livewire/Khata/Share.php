<?php

namespace App\Livewire\Khata;

use App\Models\Customer;
use App\Models\Setting;
use App\Services\Khata;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Public, read-only khata for one customer: /k/{token}. No login. Shows only their balance and entries, with a UPI QR.
 * Never show other customers, their mobile/address, bill photos or who made the entry.
 */
#[Layout('components.layouts.public')]
class Share extends Component
{
    #[Locked]
    public string $token;

    public string $pin = '';

    public function mount(string $token): void
    {
        $this->token = $token;
        self::customer($token);
    }

    public static function customer(string $token): Customer
    {
        $c = strlen($token) >= 20 ? Customer::where('share_token', $token)->where('share_enabled', true)->first() : null;
        abort_unless($c, 404);

        return $c;
    }

    public function unlock(): void
    {
        $c = self::customer($this->token);
        $this->resetErrorBag();
        $key = 'khata-pin:'.$c->id.'|'.request()->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $this->addError('pin', 'Too many tries. Wait '.ceil(RateLimiter::availableIn($key) / 60).' minute(s).');

            return;
        }
        if (! preg_match('/^\d{4}$/', $this->pin) || ! Hash::check($this->pin, (string) $c->share_pin)) {
            RateLimiter::hit($key, 10 * 60);
            $this->pin = '';
            $this->addError('pin', 'Wrong PIN.');

            return;
        }
        RateLimiter::clear($key);
        session()->put($c->khataSessionKey(), true);
        $this->pin = '';
    }

    public function render()
    {
        $c = self::customer($this->token);
        $logo = Setting::get('business_logo');
        $locked = $c->khataLocked();
        $data = [
            'c' => $c, 'locked' => $locked,
            'shop' => (string) Setting::get('business_name'), 'tagline' => Setting::get('business_tagline'),
            'phone' => preg_replace('/[^0-9+]/', '', (string) Setting::get('business_phone')),
            'address' => Setting::get('business_address'),
            'logo' => $logo && Storage::disk('public')->exists($logo) ? route('media', $logo) : null,
        ];
        if (! $locked) {
            $rows = Khata::statement($c);
            $balance = (float) ($rows->last()->running ?? 0);
            $upi = Khata::upiUrl($balance, 'Khata '.$c->name);
            $data += [
                'rows' => $rows->reverse()->values(), 'balance' => $balance,
                'given' => (float) $rows->where('type', 'credit')->sum('amount'), 'got' => (float) $rows->where('type', 'payment')->sum('amount'),
                'due' => $balance > 0 ? Khata::nextDue($rows) : null,
                'upi' => $upi, 'upiId' => Setting::get('khata_upi_id'), 'qr' => $upi ? Khata::qrSvg($upi) : null,
            ];
        }

        return view('livewire.khata.share', $data)->layoutData(['footer' => 'Private khata'])->title($locked ? 'Khata' : $c->name.' · Khata');
    }
}
