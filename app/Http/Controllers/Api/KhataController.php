<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\KhataController as WebKhata;
use App\Models\Customer;
use App\Models\CustomerEntry;
use App\Models\OrderPayment;
use App\Models\Setting;
use App\Models\User;
use App\Services\Khata;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Customer khata for the app — same rules and messages as the website (App\Services\Khata). */
class KhataController extends Controller
{
    /** GET /khata?show=due|late|advance|all&q= */
    public function index(Request $request)
    {
        $request->validate(['show' => ['nullable', 'in:due,late,advance,all'], 'q' => ['nullable', 'string', 'max:80']]);
        $o = Khata::overview((string) $request->q, $request->show ?? 'due');

        return response()->json([
            'totals' => $o['totals'], 'counts' => $o['counts'], 'upi_set' => (bool) Setting::get('khata_upi_id'),
            'data' => $o['rows']->map(fn ($r) => [
                'id' => $r['c']->id, 'name' => $r['c']->name, 'mobile' => $r['c']->mobile, 'balance' => $r['balance'],
                'next_due' => $r['due']?->toDateString(), 'late' => (bool) $r['late'], 'last_date' => ($r['last']?->date ?? $r['c']->created_at ?? today())->toDateString(), // no entries yet: the day they were added
            ])->values(),
        ]);
    }

    /** POST /khata/customers {name, mobile?} — opens the khata of that mobile, creating the customer if new. */
    public function storeCustomer(Request $request)
    {
        $request->merge(['name' => trim((string) $request->name), 'mobile' => User::normaliseMobile($request->mobile ?: null)]);
        $d = $request->validate(['name' => ['required', 'string', 'max:80'], 'mobile' => ['nullable', 'digits:10']]);
        $c = ! empty($d['mobile'])
            ? Customer::firstOrCreate(['mobile' => $d['mobile']], ['name' => $d['name']])
            : Customer::create(['name' => $d['name']]);

        return response()->json(['id' => $c->id, 'name' => $c->name, 'existing' => ! $c->wasRecentlyCreated], $c->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Customer $customer)
    {
        $rows = Khata::statement($customer);
        $balance = (float) ($rows->last()->running ?? 0);

        return response()->json([
            'customer' => ['id' => $customer->id, 'name' => $customer->name, 'mobile' => $customer->mobile],
            'balance' => $balance,
            'given' => Fmt::money($rows->where('type', 'credit')->sum('amount')),
            'got' => Fmt::money($rows->where('type', 'payment')->sum('amount')),
            'next_due' => $balance > 0 ? Khata::nextDue($rows)?->toDateString() : null,
            'reminded_at' => $customer->reminded_at ? \Illuminate\Support\Carbon::parse($customer->reminded_at)->toIso8601String() : null,
            'reminder' => $balance > 0 ? $this->message('reminder', $customer) : null,
            'share' => $this->shareInfo($customer),
            'pdf_url' => route('api.khata.pdf', $customer),
            'rows' => $rows->reverse()->values()->map(fn ($e) => $this->entry($e) + ['running' => $e->running]),
        ]);
    }

    /** POST /khata/{customer}/entries — type credit|payment, amount, date, due_date?, mode (payment), note?, photo? */
    public function store(Request $request, Customer $customer)
    {
        $d = $this->entryData($request, ['type' => ['required', 'in:credit,payment'],
            'mode' => ['required_if:type,payment', 'nullable', Rule::in(array_keys(OrderPayment::MODES))]]);

        $o = ['date' => $d['date'], 'note' => $d['note'] ?? null, 'photo' => $request->file('photo')];
        $e = $d['type'] === 'payment'
            ? Khata::payment($customer, (float) $d['amount'], $d['mode'], $request->user(), $o)
            : Khata::credit($customer, (float) $d['amount'], $request->user(), $o + ['due_date' => $d['due_date'] ?? null]);

        return response()->json([
            'data' => $this->entry($e), 'balance' => Khata::balance($customer), 'message' => $this->message($e->type, $customer, $e),
        ], 201);
    }

    /** PUT /khata/entries/{entry} (POST + _method=PUT with a photo) — amount, date, due_date?, mode?, note?, photo?, remove_photo? */
    public function update(Request $request, CustomerEntry $entry)
    {
        $d = $this->entryData($request, [
            'mode' => [Rule::requiredIf(! $entry->isCredit()), 'nullable', Rule::in(array_keys(OrderPayment::MODES))],
            'remove_photo' => ['nullable', 'boolean'],
        ]);
        $e = Khata::update($entry, ['photo' => $request->file('photo'), 'remove_photo' => $request->boolean('remove_photo')] + $d);

        return response()->json(['data' => $this->entry($e->fresh()), 'balance' => Khata::balance($e->customer), 'message' => $this->message($e->type, $e->customer, $e)]);
    }

    private function entryData(Request $request, array $extra): array
    {
        return $request->validate($extra + [
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date'],
            'note' => ['nullable', 'string', 'max:255'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ], ['due_date.after_or_equal' => 'The due date must be on or after the entry date.']);
    }

    /** PUT /khata/{customer} {name, mobile?} */
    public function updateCustomer(Request $request, Customer $customer)
    {
        $request->merge(['name' => trim((string) $request->name), 'mobile' => User::normaliseMobile($request->mobile ?: null)]);
        $d = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'mobile' => ['nullable', 'digits:10', Rule::unique('customers', 'mobile')->ignore($customer->id)],
        ], ['mobile.unique' => 'Another customer already has this mobile.']);
        $customer->update(['name' => $d['name'], 'mobile' => $d['mobile'] ?? null]);

        return response()->json(['ok' => true]);
    }

    /** DELETE /khata/{customer} — owner only, and only when the khata is empty. */
    public function destroyCustomer(Customer $customer)
    {
        Gate::authorize('delete-records');
        Khata::deleteCustomer($customer);

        return response()->json(['ok' => true]);
    }

    /** GET /khata/entries/{entry}/message — to send the message for an older entry again. */
    public function entryMessage(CustomerEntry $entry)
    {
        return response()->json($this->message($entry->type, $entry->customer, $entry));
    }

    public function destroy(CustomerEntry $entry)
    {
        Gate::authorize('delete-records');
        $customer = $entry->customer;
        Khata::delete($entry);

        return response()->json(['ok' => true, 'balance' => Khata::balance($customer)]);
    }

    public function reminded(Customer $customer)
    {
        $customer->forceFill(['reminded_at' => now()])->save();

        return response()->json(['ok' => true]);
    }

    /** POST /khata/{customer}/share {enabled?, regenerate?, pin?, remove_pin?} */
    public function share(Request $request, Customer $customer)
    {
        $d = $request->validate([
            'enabled' => ['nullable', 'boolean'], 'regenerate' => ['nullable', 'boolean'],
            'pin' => ['nullable', 'digits:4'], 'remove_pin' => ['nullable', 'boolean'],
        ]);
        if (isset($d['enabled'])) {
            $customer->share_enabled = $request->boolean('enabled');
        }
        if ($request->boolean('regenerate')) {
            $customer->share_token = Str::random(32);
        }
        if (! empty($d['pin'])) {
            $customer->share_pin = Hash::make($d['pin']);
        } elseif ($request->boolean('remove_pin')) {
            $customer->share_pin = null;
        }
        $customer->save();

        return response()->json($this->shareInfo($customer));
    }

    public function pdf(Customer $customer)
    {
        return app(WebKhata::class)->pdf($customer);
    }

    public function photo(CustomerEntry $entry)
    {
        return app(WebKhata::class)->photo($entry);
    }

    private function entry(CustomerEntry $e): array
    {
        return [
            'id' => $e->id, 'type' => $e->type, 'title' => $e->title(), 'amount' => Fmt::money($e->amount),
            'date' => $e->date->toDateString(), 'due_date' => $e->due_date?->toDateString(), 'mode' => $e->mode, 'note' => $e->note,
            'order_id' => $e->order_id, 'photo_url' => $e->photo_path ? route('api.khata.photo', $e) : null,
        ];
    }

    /** SMS text uses "Rs." because ₹ turns an SMS into short, costlier Unicode parts. */
    private function message(string $kind, Customer $c, ?CustomerEntry $e = null): array
    {
        $text = Khata::message($kind, $c, $e);

        return ['text' => $text, 'sms' => str_replace('₹', 'Rs.', $text)];
    }

    private function shareInfo(Customer $c): array
    {
        return ['url' => Khata::shareUrl($c), 'enabled' => (bool) $c->share_enabled, 'has_pin' => (bool) $c->share_pin];
    }
}
