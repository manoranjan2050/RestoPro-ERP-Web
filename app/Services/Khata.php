<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerEntry;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Setting;
use App\Models\User;
use App\Support\Sales;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Customer khata (udhaar). Balance = credit given − payments received; positive = the customer owes the shop.
 *
 * Credit is NOT a sale in the cash books: money counts on the day it is received. A payment marked `in_sales` is added
 * to that day's Cash Collection (through Billing::syncDay), so the ledger and every report pick it up. It is unmarked
 * where the owner types the whole drawer total by hand, because that total already contains it.
 */
class Khata
{
    public const TEMPLATES = [
        'credit' => "Namaste {name} ji,\n{amount} credit added at {shop} on {date}.\nTotal due: {balance}\nSee your khata: {link}",
        'payment' => "Namaste {name} ji,\nWe received {amount} on {date}. Thank you!\nBalance due: {balance}\nSee your khata: {link}\n- {shop}",
        'reminder' => "Namaste {name} ji,\nA gentle reminder from {shop}: {balance} is due.\nSee details and pay by UPI: {link}\nThank you!",
    ];

    // ------------------------------------------------------------------ settings

    /** Add khata money to the day's Cash Collection? On by default with the POS, off when totals are typed by hand. */
    public static function countsInSales(): bool
    {
        return Setting::get('khata_in_sales', Sales::advanced() ? '1' : '0') === '1';
    }

    public static function cashierMayGiveCredit(): bool
    {
        return Setting::get('khata_cashier_credit', '1') === '1';
    }

    public static function mayGiveCredit(User $user): bool
    {
        return $user->role !== User::ROLE_CASHIER || self::cashierMayGiveCredit();
    }

    public static function template(string $kind): string
    {
        return trim((string) Setting::get('khata_msg_'.$kind)) ?: self::TEMPLATES[$kind];
    }

    // ------------------------------------------------------------------ entries

    /** @param array{date?: string, due_date?: ?string, note?: ?string, order_id?: ?int, photo?: ?UploadedFile} $opts */
    public static function credit(Customer $c, float $amount, User $by, array $opts = []): CustomerEntry
    {
        return self::add($c, 'credit', $amount, $by, $opts);
    }

    /** @param array{date?: string, note?: ?string, photo?: ?UploadedFile} $opts */
    public static function payment(Customer $c, float $amount, string $mode, User $by, array $opts = []): CustomerEntry
    {
        if (! array_key_exists($mode, OrderPayment::MODES)) {
            throw ValidationException::withMessages(['mode' => 'Choose how the money was received.']);
        }

        return self::add($c, 'payment', $amount, $by, $opts + ['mode' => $mode, 'in_sales' => self::countsInSales()]);
    }

    private static function add(Customer $c, string $type, float $amount, User $by, array $o): CustomerEntry
    {
        $amount = round($amount, 2);
        if ($amount <= 0 || $amount > 9999999) {
            throw ValidationException::withMessages(['amount' => 'Enter the amount.']);
        }
        $date = Carbon::parse($o['date'] ?? today())->toDateString();
        $note = trim((string) ($o['note'] ?? ''));
        $photo = $o['photo'] ?? null;

        return DB::transaction(function () use ($c, $type, $amount, $by, $o, $date, $note, $photo) {
            $e = CustomerEntry::create([
                'customer_id' => $c->id, 'type' => $type, 'amount' => $amount, 'date' => $date,
                'due_date' => $type === 'credit' && ! empty($o['due_date']) ? $o['due_date'] : null,
                'mode' => $o['mode'] ?? null, 'in_sales' => $o['in_sales'] ?? false, 'order_id' => $o['order_id'] ?? null,
                'note' => $note !== '' ? mb_substr($note, 0, 255) : null,
                'photo_path' => $photo?->store('bills/'.substr($date, 0, 7), CustomerEntry::PHOTO_DISK) ?: null,
                'created_by' => $by->id,
            ]);
            if ($e->in_sales) {
                Billing::syncDay($date);
            }

            return $e;
        });
    }

    /**
     * Correct an entry. The type never changes; delete and add again for that. Credit from a bill keeps the bill's
     * amount and date, so only its due date and note can change here.
     * @param array{amount: float, date: string, due_date?: ?string, mode?: ?string, note?: ?string, photo?: ?UploadedFile, remove_photo?: bool} $d
     */
    public static function update(CustomerEntry $e, array $d): CustomerEntry
    {
        $new = ['note' => mb_substr(trim((string) ($d['note'] ?? '')), 0, 255) ?: null];
        if ($e->isCredit()) {
            $new['due_date'] = ! empty($d['due_date']) ? $d['due_date'] : null;
        }
        if (! $e->order_id) {
            $amount = round((float) $d['amount'], 2);
            if ($amount <= 0 || $amount > 9999999) {
                throw ValidationException::withMessages(['amount' => 'Enter the amount.']);
            }
            $new += ['amount' => $amount, 'date' => Carbon::parse($d['date'])->toDateString()];
            if (! $e->isCredit()) {
                if (! array_key_exists((string) ($d['mode'] ?? ''), OrderPayment::MODES)) {
                    throw ValidationException::withMessages(['mode' => 'Choose how the money was received.']);
                }
                $new['mode'] = $d['mode'];
            }
        }
        $photo = $d['photo'] ?? null;
        $old = $e->photo_path;
        if ($photo) {
            $new['photo_path'] = $photo->store('bills/'.substr((string) ($new['date'] ?? $e->date->toDateString()), 0, 7), CustomerEntry::PHOTO_DISK) ?: null;
        } elseif (! empty($d['remove_photo'])) {
            $new['photo_path'] = null;
        }

        DB::transaction(function () use ($e, $new) {
            $before = $e->date->toDateString();
            $e->update($new);
            if ($e->in_sales) { // the money may have moved to another day
                foreach (array_unique([$before, $e->date->toDateString()]) as $day) {
                    Billing::syncDay($day);
                }
            }
        });
        if ($old && array_key_exists('photo_path', $new)) {
            Storage::disk(CustomerEntry::PHOTO_DISK)->delete($old);
        }

        return $e;
    }

    /** Remove a customer from the book. Refused while the khata has entries, so no money record is lost. */
    public static function deleteCustomer(Customer $c): void
    {
        if ($c->entries()->exists()) {
            throw ValidationException::withMessages(['customer' => 'This khata has entries. Delete the entries first.']);
        }
        $c->delete();
    }

    /** Delete a hand-written entry. Credit from a bill goes away only when the bill is cancelled. */
    public static function delete(CustomerEntry $e): void
    {
        if ($e->order_id) {
            throw ValidationException::withMessages(['entry' => 'This credit belongs to a bill. Cancel the bill to remove it.']);
        }
        self::remove($e);
    }

    /** Called when a bill is cancelled: its credit leaves the khata (money already paid stays as an advance). */
    public static function removeForOrder(Order $order): void
    {
        CustomerEntry::where('order_id', $order->id)->get()->each(fn ($e) => self::remove($e));
    }

    private static function remove(CustomerEntry $e): void
    {
        DB::transaction(function () use ($e) {
            $e->delete();
            if ($e->in_sales) {
                Billing::syncDay($e->date);
            }
        });
        if ($e->photo_path) {
            Storage::disk(CustomerEntry::PHOTO_DISK)->delete($e->photo_path);
        }
    }

    // ------------------------------------------------------------------ balances

    public static function balance(Customer $c): float
    {
        return round((float) CustomerEntry::where('customer_id', $c->id)
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE -amount END), 0) as b")->value('b'), 2);
    }

    /** @return Collection<int, float> customer_id → balance, only customers who have a khata */
    public static function balances(): Collection
    {
        return CustomerEntry::query()->groupBy('customer_id')
            ->selectRaw("customer_id, SUM(CASE WHEN type = 'credit' THEN amount ELSE -amount END) as b")
            ->pluck('b', 'customer_id')->map(fn ($b) => round((float) $b, 2));
    }

    /** What customers owe the shop, and advances the shop is holding. @return array{due: float, advance: float} */
    public static function totals(?Collection $balances = null): array
    {
        $b = $balances ?? self::balances();

        return ['due' => round($b->filter(fn ($v) => $v > 0)->sum(), 2), 'advance' => round(-$b->filter(fn ($v) => $v < 0)->sum(), 2)];
    }

    /**
     * The khata home list: late first, then the biggest balance, then the newest customer.
     * "all" also holds customers without entries, so someone just added (or whose entries were deleted) is never lost.
     * @return array{rows: Collection, totals: array, counts: array, has_any: bool}
     */
    public static function overview(string $search = '', string $show = 'due'): array
    {
        $balances = self::balances();
        $entries = CustomerEntry::orderBy('date')->orderBy('id')->get(['id', 'customer_id', 'type', 'amount', 'date', 'due_date'])->groupBy('customer_id');
        $today = today();

        $rows = Customer::search($search)->latest('id')->get()->map(function ($c) use ($balances, $entries, $today) {
            $b = $balances[$c->id] ?? 0.0;
            $due = $b > 0 ? self::nextDue($entries[$c->id]) : null;

            return ['c' => $c, 'balance' => $b, 'due' => $due, 'late' => $due && $due->lte($today), 'last' => $entries->get($c->id)?->last()];
        });
        $late = $rows->where('late', true);
        $owing = $rows->filter(fn ($r) => $r['balance'] > 0);
        $advance = $rows->filter(fn ($r) => $r['balance'] < 0);
        $list = match ($show) {
            'late' => $late, 'advance' => $advance, 'all' => $rows, default => $owing,
        };

        return [
            'rows' => $list->sortBy([fn ($a, $b) => $b['late'] <=> $a['late'], fn ($a, $b) => $b['balance'] <=> $a['balance']])->values(),
            'totals' => self::totals($balances),
            'counts' => ['due' => $owing->count(), 'late' => $late->count(), 'advance' => $advance->count(), 'all' => $rows->count()],
            'has_any' => $balances->isNotEmpty() || Customer::exists(),
        ];
    }

    /**
     * Earliest promised date among credits still unpaid. Payments settle the oldest credit first.
     * @param Collection<int, CustomerEntry> $entries one customer's entries
     */
    public static function nextDue(Collection $entries): ?Carbon
    {
        $pool = (float) $entries->where('type', 'payment')->sum('amount');
        $due = null;
        foreach ($entries->where('type', 'credit')->sortBy([['date', 'asc'], ['id', 'asc']]) as $e) {
            $used = min($pool, (float) $e->amount);
            $pool = round($pool - $used, 2);
            if ((float) $e->amount - $used > 0.009 && $e->due_date && (! $due || $e->due_date->lt($due))) {
                $due = $e->due_date;
            }
        }

        return $due;
    }

    /** Entries oldest → newest, each with the running balance after it. */
    public static function statement(Customer $c): Collection
    {
        $run = 0.0;

        return $c->entries()->with('order')->orderBy('date')->orderBy('id')->get()->map(function ($e) use (&$run) {
            $run = round($run + ($e->isCredit() ? 1 : -1) * (float) $e->amount, 2);
            $e->running = $run;

            return $e;
        });
    }

    // ------------------------------------------------------------------ messages

    /** "₹1,250", or "₹50 advance" when the shop holds the customer's money. */
    public static function balanceText(float $b): string
    {
        return $b < 0 ? money(-$b).' advance' : money($b);
    }

    public static function message(string $kind, Customer $c, ?CustomerEntry $e = null): string
    {
        $link = self::shareUrl($c);
        $text = self::template($kind);
        if (! $link) { // link switched off: drop the line that mentions it
            $text = implode("\n", array_filter(explode("\n", $text), fn ($l) => ! str_contains($l, '{link}')));
        }

        return strtr($text, [
            '{name}' => $c->name, '{shop}' => (string) Setting::get('business_name'), '{amount}' => money($e->amount ?? 0),
            '{date}' => ($e?->date ?? today())->format('d M Y'), '{balance}' => self::balanceText(self::balance($c)),
            '{note}' => (string) $e?->note, '{link}' => (string) $link,
        ]);
    }

    /** Opens the phone's SMS app with the text ready; the shop taps Send. "Rs." because ₹ turns an SMS into Unicode parts. */
    public static function smsUrl(Customer $c, string $text): ?string
    {
        return $c->mobile ? 'sms:+91'.$c->mobile.'?body='.rawurlencode(str_replace('₹', 'Rs.', $text)) : null;
    }

    // ------------------------------------------------------------------ share page + UPI

    /** Private statement link; the token is made on first use. Null when switched off for this customer. */
    public static function shareUrl(Customer $c): ?string
    {
        if (! $c->share_enabled) {
            return null;
        }
        if (! $c->share_token) {
            $c->forceFill(['share_token' => Str::random(32)])->save();
        }

        return route('khata.share', $c->share_token);
    }

    public static function upiUrl(float $amount, string $note): ?string
    {
        $id = Setting::get('khata_upi_id');
        if (! $id || $amount <= 0) {
            return null;
        }

        return 'upi://pay?'.http_build_query([
            'pa' => $id, 'pn' => Setting::get('khata_upi_name') ?: Setting::get('business_name'),
            'am' => number_format($amount, 2, '.', ''), 'cu' => 'INR', 'tn' => mb_substr($note, 0, 50),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function qrSvg(string $text): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd)))->writeString($text);

        return trim(substr($svg, (int) strpos($svg, '<svg')));
    }
}
