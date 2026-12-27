<?php

namespace App\Livewire\Khata;

use App\Models\Customer;
use App\Models\CustomerEntry;
use App\Models\Setting;
use App\Models\User;
use App\Services\Khata;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/** Customer khata home: who owes how much, who is late, one-tap reminders. */
#[Title('Customer Khata')]
class Index extends Component
{
    #[Url(as: 'q')]
    public string $search = '';
    #[Url]
    public string $show = 'due'; // due | late | advance | all

    public bool $showForm = false;
    public string $name = '';
    public string $mobile = '';

    public bool $showSettings = false;
    public array $s = [];

    public function add(): void
    {
        $this->resetValidation();
        $digits = preg_replace('/\D/', '', $this->search);
        $this->mobile = strlen($digits) === 10 ? $digits : '';
        $this->name = $digits === '' ? trim($this->search) : '';
        $this->showForm = true;
    }

    /** Opens the khata of that mobile number, creating the customer if new. */
    public function saveCustomer()
    {
        $this->name = trim($this->name);
        $this->mobile = (string) User::normaliseMobile($this->mobile ?: null);
        $this->validate(['name' => ['required', 'string', 'max:80'], 'mobile' => ['nullable', 'digits:10']]);
        $c = $this->mobile !== '' ? Customer::firstOrCreate(['mobile' => $this->mobile], ['name' => $this->name]) : Customer::create(['name' => $this->name]);

        return $this->redirectRoute('khata.show', $c, navigate: true);
    }

    public function markReminded(int $id): void
    {
        Customer::whereKey($id)->update(['reminded_at' => now()]);
    }

    public function openSettings(): void
    {
        Gate::authorize('manage-settings');
        $this->resetValidation();
        $this->s = [
            'upi_id' => (string) Setting::get('khata_upi_id'), 'upi_name' => (string) Setting::get('khata_upi_name'),
            'in_sales' => Khata::countsInSales(), 'cashier' => Khata::cashierMayGiveCredit(),
            'credit' => Khata::template('credit'), 'payment' => Khata::template('payment'), 'reminder' => Khata::template('reminder'),
        ];
        $this->showSettings = true;
    }

    public function saveSettings(): void
    {
        Gate::authorize('manage-settings');
        $this->s['upi_id'] = trim((string) $this->s['upi_id']);
        $this->validate([
            's.upi_id' => ['nullable', 'regex:/^[A-Za-z0-9._-]{2,}@[A-Za-z0-9.-]{2,}$/', 'max:100'],
            's.upi_name' => ['nullable', 'string', 'max:60'],
            's.in_sales' => ['boolean'], 's.cashier' => ['boolean'],
            's.credit' => ['nullable', 'string', 'max:600'], 's.payment' => ['nullable', 'string', 'max:600'], 's.reminder' => ['nullable', 'string', 'max:600'],
        ], ['s.upi_id.regex' => 'A UPI ID looks like name@bank.'], ['s.upi_name' => 'name', 's.credit' => 'message', 's.payment' => 'message', 's.reminder' => 'message']);

        Setting::put('khata_upi_id', $this->s['upi_id'] ?: null);
        Setting::put('khata_upi_name', trim((string) $this->s['upi_name']) ?: null);
        Setting::put('khata_in_sales', $this->s['in_sales'] ? '1' : '0');
        Setting::put('khata_cashier_credit', $this->s['cashier'] ? '1' : '0');
        foreach (array_keys(Khata::TEMPLATES) as $k) {
            $t = trim(str_replace("\r", '', (string) $this->s[$k]));
            Setting::put('khata_msg_'.$k, $t === '' || $t === Khata::TEMPLATES[$k] ? null : $t); // unchanged = follow the default
        }
        $this->showSettings = false;
        $this->dispatch('toast', message: 'Khata settings saved');
    }

    public function cancel(): void
    {
        $this->reset('showForm', 'showSettings', 'name', 'mobile');
        $this->resetValidation();
    }

    public function render()
    {
        $balances = Khata::balances();
        $entries = CustomerEntry::orderBy('date')->orderBy('id')->get(['id', 'customer_id', 'type', 'amount', 'date', 'due_date'])->groupBy('customer_id');
        $today = today();

        $rows = Customer::search($this->search)->whereIn('id', $balances->keys())->get()->map(function ($c) use ($balances, $entries, $today) {
            $b = $balances[$c->id];
            $due = $b > 0 ? Khata::nextDue($entries[$c->id]) : null;

            return ['c' => $c, 'balance' => $b, 'due' => $due, 'late' => $due && $due->lte($today), 'last' => $entries[$c->id]->last()];
        });
        $late = $rows->where('late', true);
        $list = match ($this->show) {
            'late' => $late,
            'advance' => $rows->filter(fn ($r) => $r['balance'] < 0),
            'all' => $rows,
            default => $rows->filter(fn ($r) => $r['balance'] > 0),
        };

        return view('livewire.khata.index', [
            'rows' => $list->sortBy([fn ($a, $b) => $b['late'] <=> $a['late'], fn ($a, $b) => $b['balance'] <=> $a['balance']])->values(),
            'totals' => Khata::totals($balances),
            'counts' => ['due' => $rows->filter(fn ($r) => $r['balance'] > 0)->count(), 'late' => $late->count(),
                'advance' => $rows->filter(fn ($r) => $r['balance'] < 0)->count(), 'all' => $rows->count()],
            'hasAny' => $balances->isNotEmpty(),
            'upi' => Setting::get('khata_upi_id'),
        ]);
    }
}
