<?php

namespace App\Livewire\Khata;

use App\Models\Customer;
use App\Models\CustomerEntry;
use App\Models\OrderPayment;
use App\Models\User;
use App\Services\Khata;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;

/** One customer's khata: You gave / You got, then WhatsApp or SMS with the message ready, and the share link. */
class Show extends Component
{
    use WithFileUploads;

    public Customer $customer;

    public ?string $form = null; // credit | payment
    public $amount = '';
    public string $date = '';
    public string $due_date = '';
    public string $mode = 'cash';
    public string $note = '';
    public $photo;
    /** Entry being corrected (null = new). */
    public ?int $editingId = null;
    public bool $removePhoto = false;

    public bool $showCustomer = false;
    public string $name = '';
    public string $mobile = '';

    /** Entry just saved — shows the "tell the customer" box. */
    public ?int $notifyId = null;
    public ?int $confirmingDelete = null;

    public bool $showShare = false;
    public string $pin = '';

    public function mount(Customer $customer): void
    {
        $this->customer = $customer;
    }

    public function open(string $type): void
    {
        $this->resetForm();
        $this->form = $type === 'payment' ? 'payment' : 'credit';
        $this->date = today()->toDateString();
        $b = Khata::balance($this->customer);
        $this->amount = $this->form === 'payment' && $b > 0 ? rtrim(rtrim(number_format($b, 2, '.', ''), '0'), '.') : '';
    }

    public function edit(int $id): void
    {
        $e = $this->customer->entries()->findOrFail($id);
        $this->resetForm();
        $this->editingId = $e->id;
        $this->form = $e->type;
        $this->amount = rtrim(rtrim(number_format((float) $e->amount, 2, '.', ''), '0'), '.');
        $this->date = $e->date->toDateString();
        $this->due_date = $e->due_date?->toDateString() ?? '';
        $this->mode = $e->mode ?? 'cash';
        $this->note = (string) $e->note;
    }

    public function save(): void
    {
        $this->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'due_date' => ['nullable', 'date', 'after_or_equal:date'],
            'mode' => [Rule::requiredIf($this->form === 'payment'), Rule::in(array_keys(OrderPayment::MODES))],
            'note' => ['nullable', 'string', 'max:255'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ], ['due_date.after_or_equal' => 'The due date must be on or after the entry date.'], ['due_date' => 'due date']);

        if ($this->editingId) {
            Khata::update($this->customer->entries()->findOrFail($this->editingId), [
                'amount' => (float) $this->amount, 'date' => $this->date, 'due_date' => $this->due_date ?: null, 'mode' => $this->mode,
                'note' => $this->note, 'photo' => $this->photo ?: null, 'remove_photo' => $this->removePhoto,
            ]);
            $this->resetForm();
            $this->dispatch('toast', message: 'Entry updated');

            return;
        }
        $o = ['date' => $this->date, 'note' => $this->note, 'photo' => $this->photo ?: null];
        $e = $this->form === 'payment'
            ? Khata::payment($this->customer, (float) $this->amount, $this->mode, Auth::user(), $o)
            : Khata::credit($this->customer, (float) $this->amount, Auth::user(), $o + ['due_date' => $this->due_date ?: null]);
        $this->resetForm();
        $this->notifyId = $e->id;
    }

    /** Send the message for an older entry again. */
    public function notify(int $id): void
    {
        $this->notifyId = $this->customer->entries()->findOrFail($id)->id;
    }

    public function markReminded(): void
    {
        $this->customer->forceFill(['reminded_at' => now()])->save();
    }

    public function confirmDelete(int $id): void
    {
        Gate::authorize('delete-records');
        $this->confirmingDelete = $this->customer->entries()->whereNull('order_id')->findOrFail($id)->id;
    }

    public function delete(): void
    {
        Gate::authorize('delete-records');
        try {
            Khata::delete($this->customer->entries()->findOrFail($this->confirmingDelete));
            $this->dispatch('toast', message: 'Entry deleted');
        } catch (ValidationException $e) {
            $this->dispatch('toast', message: $e->getMessage());
        }
        $this->confirmingDelete = null;
    }

    // ------------------------------------------------------------------ customer

    public function editCustomer(): void
    {
        $this->resetValidation();
        $this->name = $this->customer->name;
        $this->mobile = (string) $this->customer->mobile;
        $this->showCustomer = true;
    }

    public function saveCustomer(): void
    {
        $this->name = trim($this->name);
        $this->mobile = (string) User::normaliseMobile($this->mobile ?: null);
        $this->validate([
            'name' => ['required', 'string', 'max:80'],
            'mobile' => ['nullable', 'digits:10', Rule::unique('customers', 'mobile')->ignore($this->customer->id)],
        ], ['mobile.unique' => 'Another customer already has this mobile.']);
        $this->customer->update(['name' => $this->name, 'mobile' => $this->mobile ?: null]);
        $this->showCustomer = false;
        $this->dispatch('toast', message: 'Customer updated');
    }

    public function deleteCustomer()
    {
        Gate::authorize('delete-records');
        Khata::deleteCustomer($this->customer);

        return $this->redirectRoute('khata', navigate: true);
    }

    // ------------------------------------------------------------------ share link

    public function openShare(): void
    {
        $this->pin = '';
        $this->resetValidation();
        Khata::shareUrl($this->customer);
        $this->showShare = true;
    }

    public function toggleShare(): void
    {
        $this->customer->forceFill(['share_enabled' => ! $this->customer->share_enabled])->save();
        Khata::shareUrl($this->customer);
    }

    /** Old link stops working at once. */
    public function newLink(): void
    {
        $this->customer->forceFill(['share_token' => Str::random(32)])->save();
        $this->dispatch('toast', message: 'New link made. The old one no longer opens.');
    }

    public function setPin(): void
    {
        $this->validate(['pin' => ['required', 'digits:4']], [], ['pin' => 'PIN']);
        $this->customer->forceFill(['share_pin' => Hash::make($this->pin)])->save();
        $this->pin = '';
        $this->dispatch('toast', message: 'PIN set. Tell it to the customer yourself.');
    }

    public function removePin(): void
    {
        $this->customer->forceFill(['share_pin' => null])->save();
        $this->dispatch('toast', message: 'PIN removed');
    }

    public function cancel(): void
    {
        $this->resetForm();
        $this->reset('notifyId', 'confirmingDelete', 'showShare', 'pin', 'showCustomer', 'name', 'mobile');
    }

    public function render()
    {
        $rows = Khata::statement($this->customer);
        $balance = (float) ($rows->last()->running ?? 0);
        $entry = $this->notifyId ? CustomerEntry::with('order')->find($this->notifyId) : null;

        return view('livewire.khata.show', [
            'rows' => $rows->reverse()->values(),
            'balance' => $balance,
            'given' => (float) $rows->where('type', 'credit')->sum('amount'),
            'got' => (float) $rows->where('type', 'payment')->sum('amount'),
            'due' => $balance > 0 ? Khata::nextDue($rows) : null,
            'reminder' => $balance > 0 ? Khata::message('reminder', $this->customer) : null,
            'entry' => $entry,
            'entryText' => $entry ? Khata::message($entry->type, $this->customer, $entry) : null,
            'editing' => $this->editingId ? $rows->firstWhere('id', $this->editingId) : null,
            'link' => $this->showShare ? Khata::shareUrl($this->customer) : null,
        ])->title($this->customer->name.' · Khata');
    }

    private function resetForm(): void
    {
        $this->reset('form', 'amount', 'date', 'due_date', 'mode', 'note', 'photo', 'editingId', 'removePhoto');
        $this->resetValidation();
    }
}
