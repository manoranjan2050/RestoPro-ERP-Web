<?php

namespace App\Http\Controllers;

use App\Livewire\Khata\Share;
use App\Models\Customer;
use App\Models\CustomerEntry;
use App\Models\Setting;
use App\Services\Khata;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Khata statement PDF (shop and customer) and the private bill photo. */
class KhataController extends Controller
{
    public function pdf(Customer $customer)
    {
        return $this->statement($customer);
    }

    public function publicPdf(string $token)
    {
        $c = Share::customer($token);
        if ($c->khataLocked()) {
            return redirect()->route('khata.share', $token); // ask for the PIN first
        }

        return $this->statement($c);
    }

    public function photo(CustomerEntry $entry)
    {
        $disk = Storage::disk(CustomerEntry::PHOTO_DISK);
        abort_unless($entry->photo_path && $disk->exists($entry->photo_path), 404);

        return $disk->response($entry->photo_path, null, ['Cache-Control' => 'private, max-age=3600']);
    }

    private function statement(Customer $c)
    {
        $rows = Khata::statement($c);
        $balance = (float) ($rows->last()->running ?? 0);
        $logo = Setting::get('business_logo');
        $disk = Storage::disk('public');

        return Pdf::loadView('khata.pdf', [
            'c' => $c, 'rows' => $rows, 'balance' => $balance,
            'given' => (float) $rows->where('type', 'credit')->sum('amount'), 'got' => (float) $rows->where('type', 'payment')->sum('amount'),
            'logo' => $logo && $disk->exists($logo) ? 'data:'.$disk->mimeType($logo).';base64,'.base64_encode($disk->get($logo)) : null,
        ])->setPaper('a4')->setOption('isFontSubsettingEnabled', true)
            ->download(Str::slug('khata '.$c->name).'-'.today()->toDateString().'.pdf');
    }
}
