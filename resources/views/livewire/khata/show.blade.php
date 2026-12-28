@php $cur = \App\Models\Setting::get('currency_symbol', '₹'); @endphp
<div class="space-y-5 pb-24 sm:pb-0">
    <a href="{{ route('khata') }}" wire:navigate class="inline-flex items-center gap-1 text-sm font-semibold text-slate-500 hover:text-slate-800 dark:hover:text-slate-200">‹ Customer Khata</a>

    {{-- Header --}}
    <div class="card overflow-hidden">
        <div class="flex flex-col gap-5 p-5 sm:flex-row sm:items-center">
            <div class="flex min-w-0 flex-1 items-center gap-4">
                <span class="grid size-14 shrink-0 place-items-center rounded-2xl bg-gradient-to-br from-teal-500 to-cyan-700 text-lg font-extrabold text-white">{{ $customer->initials() }}</span>
                <div class="min-w-0">
                    <h2 class="truncate text-xl font-extrabold">{{ $customer->name }}</h2>
                    <p class="text-sm text-slate-500">@if ($customer->mobile)<a href="tel:{{ $customer->mobile }}" class="hover:underline">{{ $customer->mobile }}</a>@else No mobile @endif
                        @if ($due) · <span @class(['font-semibold', 'text-rose-600' => $due->lte(today()), 'text-amber-700 dark:text-amber-400' => $due->gt(today())])>{{ $due->isToday() ? 'due today' : ($due->isPast() ? 'late since '.$due->format('d M') : 'due '.$due->format('d M')) }}</span>@endif</p>
                </div>
            </div>
            <div class="sm:text-right">
                <p class="text-sm font-medium text-slate-500">{{ $balance > 0 ? 'You will get' : ($balance < 0 ? 'Advance you hold' : 'All settled') }}</p>
                <p @class(['text-4xl font-extrabold tabular-nums', 'text-rose-600 dark:text-rose-400' => $balance > 0, 'text-emerald-600 dark:text-emerald-400' => $balance <= 0])>{{ money(abs($balance)) }}</p>
                <p class="mt-1 text-xs text-slate-500">Gave {{ money($given) }} · Got {{ money($got) }}</p>
            </div>
        </div>
        <div class="flex flex-wrap gap-2 border-t border-slate-100 p-4 dark:border-slate-800">
            <button wire:click="openShare" class="btn-ghost py-2"><x-icon name="eye" class="size-4" /> Customer's page</button>
            <a href="{{ route('khata.pdf', $customer) }}" class="btn-ghost py-2"><x-icon name="doc" class="size-4" /> PDF</a>
            <button wire:click="editCustomer" class="btn-ghost py-2">Edit customer</button>
        </div>
    </div>

    @if ($reminder)
        <div class="card flex flex-col gap-3 p-4 sm:flex-row sm:items-center">
            <div class="min-w-0 flex-1"><p class="font-bold">Remind {{ explode(' ', $customer->name)[0] }} about {{ money($balance) }}</p><p class="text-xs text-slate-500">{{ $customer->reminded_at ? 'Last reminded '.$customer->reminded_at->diffForHumans() : 'Not reminded yet' }}</p></div>
            <x-tell-customer :customer="$customer" :text="$reminder" mark="markReminded()" class="sm:w-80" />
        </div>
    @endif

    {{-- Entries --}}
    <div class="card overflow-hidden">
        <div class="grid grid-cols-[1fr_auto_auto] gap-x-3 border-b border-slate-100 px-4 py-3 text-xs font-semibold text-slate-500 sm:px-5 dark:border-slate-800"><span>Entries ({{ $rows->count() }})</span><span class="w-16 text-right sm:w-28">You gave</span><span class="w-16 text-right sm:w-28">You got</span></div>
        @forelse ($rows as $e)
            <div wire:key="e-{{ $e->id }}" class="group grid grid-cols-[1fr_auto_auto] items-center gap-x-3 border-b border-slate-100 px-4 py-3 last:border-0 sm:px-5 dark:border-slate-800">
                <div class="min-w-0">
                    <p class="text-sm font-semibold">@if ($e->order && $e->order->status !== 'held')<a href="{{ \App\Support\Sales::advanced() ? route('orders.show', $e->order) : '#' }}" class="hover:underline">{{ $e->title() }}</a>@else{{ $e->title() }}@endif</p>
                    <p class="text-xs text-slate-500">{{ $e->date->format('d M Y') }}{{ $e->note ? ' · '.$e->note : '' }}{{ $e->due_date ? ' · due '.$e->due_date->format('d M') : '' }}</p>
                    <p class="mt-0.5 flex flex-wrap gap-x-3 text-xs"><span class="tabular-nums text-slate-400">Balance {{ \App\Services\Khata::balanceText($e->running) }}</span>
                        <button wire:click="notify({{ $e->id }})" class="font-semibold text-teal-700 hover:underline dark:text-teal-400">Send</button>
                        <button wire:click="edit({{ $e->id }})" class="font-semibold text-slate-600 hover:underline dark:text-slate-300">Edit</button>
                        @if ($e->photo_path)<a href="{{ route('khata.photo', $e) }}" target="_blank" class="font-semibold text-slate-600 hover:underline dark:text-slate-300">Photo</a>@endif
                        @can('delete-records') @if (! $e->order_id)<button wire:click="confirmDelete({{ $e->id }})" class="font-semibold text-slate-400 hover:text-rose-600">Delete</button>@endif @endcan</p>
                </div>
                <span class="w-16 text-right font-bold tabular-nums text-rose-600 sm:w-28 dark:text-rose-400">{{ $e->isCredit() ? money($e->amount) : '' }}</span>
                <span class="w-16 text-right font-bold tabular-nums text-emerald-600 sm:w-28 dark:text-emerald-400">{{ $e->isCredit() ? '' : money($e->amount) }}</span>
            </div>
        @empty
            <p class="px-5 py-12 text-center text-sm text-slate-500">No entries yet. Tap <b>You gave</b> to write the first credit.</p>
        @endforelse
    </div>

    {{-- You gave / You got: stuck to the bottom on phones --}}
    <div class="fixed inset-x-0 bottom-0 z-30 grid grid-cols-2 gap-3 border-t border-slate-200 bg-white/95 p-3 backdrop-blur sm:sticky sm:bottom-4 sm:rounded-2xl sm:border sm:shadow-lg dark:border-slate-800 dark:bg-slate-900/95">
        <button wire:click="open('credit')" class="rounded-xl bg-rose-600 py-3.5 text-base font-bold text-white transition hover:bg-rose-700">You gave {{ $cur }}</button>
        <button wire:click="open('payment')" class="rounded-xl bg-emerald-700 py-3.5 text-base font-bold text-white transition hover:bg-emerald-800">You got {{ $cur }}</button>
    </div>

    {{-- New entry --}}
    @if ($form)
        <x-modal :title="($editing ? 'Edit: ' : '').($form === 'credit' ? 'You gave on credit' : 'You got money')" size="max-w-md">
            <form wire:submit="save" class="space-y-4">
                @if ($editing?->order_id)<p class="rounded-xl bg-slate-100 p-3 text-sm dark:bg-slate-800">{{ money($editing->amount) }} from a bill. The amount and date come from the bill; you can change the due date and note.</p>@endif
                <div @class(['hidden' => $editing?->order_id])>
                    <label class="label" for="ke-amt">Amount</label>
                    <div class="relative">
                        <span class="pointer-events-none absolute inset-y-0 left-4 flex items-center text-2xl font-bold text-slate-400">{{ $cur }}</span>
                        <input id="ke-amt" wire:model="amount" type="number" min="0" step="0.01" inputmode="decimal" autofocus @class(['input py-3 pl-11 text-3xl font-extrabold tabular-nums', 'text-rose-600' => $form === 'credit', 'text-emerald-700' => $form === 'payment'])>
                    </div>
                    @error('amount') <p class="error">{{ $message }}</p> @enderror
                </div>
                @if ($form === 'payment')
                    <div class="grid grid-cols-4 gap-2" role="radiogroup" aria-label="Received by">
                        @foreach (\App\Models\OrderPayment::MODES as $m => [$label])
                            <label class="cursor-pointer rounded-xl py-2.5 text-center text-sm font-semibold ring-1 ring-slate-200 has-checked:bg-slate-900 has-checked:text-white has-focus-visible:outline-2 dark:ring-slate-700 dark:has-checked:bg-white dark:has-checked:text-slate-900"><input type="radio" wire:model="mode" value="{{ $m }}" class="sr-only">{{ $label }}</label>
                        @endforeach
                    </div>
                @endif
                <div class="grid grid-cols-2 gap-3">
                    <div @class(['hidden' => $editing?->order_id])><label class="label" for="ke-date">Date</label><input id="ke-date" wire:model="date" type="date" max="{{ today()->toDateString() }}" class="input">@error('date') <p class="error">{{ $message }}</p> @enderror</div>
                    @if ($form === 'credit')
                        <div><label class="label" for="ke-due">Will pay by <span class="font-normal text-slate-400">(optional)</span></label><input id="ke-due" wire:model="due_date" type="date" class="input">@error('due_date') <p class="error">{{ $message }}</p> @enderror</div>
                    @endif
                </div>
                <div><label class="label" for="ke-note">Note <span class="font-normal text-slate-400">(the customer can see this)</span></label><input id="ke-note" wire:model="note" class="input" maxlength="255" placeholder="{{ $form === 'credit' ? '2 kg birthday cake' : 'PhonePe, ref 4821' }}"></div>
                <div>
                    <label class="label" for="ke-photo">Photo of bill <span class="font-normal text-slate-400">(optional, only you see it)</span></label>
                    <input id="ke-photo" wire:model="photo" type="file" accept="image/*" class="block w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:font-semibold dark:file:bg-slate-800">
                    @if ($editing?->photo_path)<label class="mt-2 flex items-center gap-2 text-sm"><input type="checkbox" wire:model="removePhoto"> Remove the photo saved now</label>@endif
                    @error('photo') <p class="error">{{ $message }}</p> @enderror
                </div>
                <button wire:loading.attr="disabled" wire:target="save,photo" @class(['w-full rounded-xl py-3 text-base font-bold text-white disabled:opacity-50', 'bg-rose-600 hover:bg-rose-700' => $form === 'credit', 'bg-emerald-700 hover:bg-emerald-800' => $form === 'payment'])>Save</button>
            </form>
        </x-modal>
    @endif

    {{-- Saved → tell the customer --}}
    @if ($entry)
        <x-modal size="max-w-md">
            <div class="text-center">
                <span @class(['mx-auto grid size-14 place-items-center rounded-full', 'bg-rose-100 text-rose-600 dark:bg-rose-500/15' => $entry->isCredit(), 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15' => ! $entry->isCredit()])><x-icon name="check" class="size-7" /></span>
                <h2 class="mt-3 text-xl font-extrabold">{{ money($entry->amount) }} {{ $entry->isCredit() ? 'credit' : 'received' }}</h2>
                <p class="text-sm text-slate-500">Balance now {{ \App\Services\Khata::balanceText($balance) }}</p>
            </div>
            <p class="mb-2 mt-5 text-sm font-bold">Tell {{ explode(' ', $customer->name)[0] }}</p>
            <div class="rounded-2xl rounded-tl-sm bg-[#e7fbd9] p-4 text-sm leading-relaxed text-slate-800"><p class="whitespace-pre-line break-words">{{ $entryText }}</p></div>
            <x-tell-customer :customer="$customer" :text="$entryText" class="mt-4" />
            <button wire:click="cancel" class="btn-ghost mt-2 w-full justify-center">Done</button>
        </x-modal>
    @endif

    @if ($showCustomer)
        <x-modal title="Edit customer" size="max-w-sm">
            <form wire:submit="saveCustomer" class="space-y-4">
                <div><label class="label" for="kc-name">Name</label><input id="kc-name" wire:model="name" class="input" maxlength="80">@error('name') <p class="error">{{ $message }}</p> @enderror</div>
                <div><label class="label" for="kc-mob">Mobile</label><input id="kc-mob" wire:model="mobile" type="tel" inputmode="numeric" class="input">@error('mobile') <p class="error">{{ $message }}</p> @enderror</div>
                @error('customer') <p class="error">{{ $message }}</p> @enderror
                <div class="flex items-center gap-2">
                    @can('delete-records') @if ($rows->isEmpty())<button type="button" wire:click="deleteCustomer" wire:confirm="Delete {{ $customer->name }}?" class="btn-ghost text-rose-600">Delete</button>@else<span class="text-xs text-slate-500">To delete this customer, delete the entries first.</span>@endif @endcan
                    <button class="btn-primary ml-auto">Save</button>
                </div>
            </form>
        </x-modal>
    @endif

    {{-- Share link --}}
    @if ($showShare)
        <x-modal title="Customer's khata page" size="max-w-md">
            <label class="flex items-center justify-between gap-3 text-sm"><span><b>Page is {{ $customer->share_enabled ? 'on' : 'off' }}</b><br><span class="text-xs text-slate-500">{{ $customer->share_enabled ? 'Anyone with this link can see the entries and balance.' : 'The link does not open, and messages leave it out.' }}</span></span>
                <button type="button" wire:click="toggleShare" class="btn-ghost shrink-0 py-2">{{ $customer->share_enabled ? 'Turn off' : 'Turn on' }}</button></label>
            @if ($link)
                <div class="mt-4 flex gap-2" x-data="{ ok: false }">
                    <input readonly value="{{ $link }}" class="input min-w-0 flex-1 text-xs" aria-label="Link" @focus="$el.select()">
                    <button type="button" class="btn-primary shrink-0" @click="navigator.clipboard.writeText(@js($link)).then(() => { ok = true; setTimeout(() => ok = false, 1500) })" x-text="ok ? 'Copied' : 'Copy'">Copy</button>
                </div>
                <div class="mt-2 grid grid-cols-2 gap-2"><a href="{{ $link }}" target="_blank" class="btn-ghost justify-center">Open page</a><button wire:click="newLink" wire:confirm="Make a new link? The old one stops working." class="btn-ghost justify-center">New link</button></div>
                <div class="mt-5 border-t border-slate-100 pt-4 dark:border-slate-800">
                    <p class="text-sm font-bold">PIN {{ $customer->share_pin ? 'is set' : '(optional)' }}</p>
                    <form wire:submit="setPin" class="mt-2 flex gap-2"><input wire:model="pin" inputmode="numeric" maxlength="4" class="input w-28 text-center font-mono tracking-widest" placeholder="4 digits" aria-label="New PIN"><button class="btn-ghost">{{ $customer->share_pin ? 'Change' : 'Set PIN' }}</button>
                        @if ($customer->share_pin)<button type="button" wire:click="removePin" class="btn-ghost text-rose-600">Remove</button>@endif</form>
                    @error('pin') <p class="error">{{ $message }}</p> @enderror
                </div>
            @endif
        </x-modal>
    @endif

    @if ($confirmingDelete)
        <x-modal title="Delete this entry?" size="max-w-sm">
            <p class="text-sm text-slate-600 dark:text-slate-300">The balance changes at once, also on the customer's page.</p>
            <div class="mt-5 flex justify-end gap-2"><button wire:click="cancel" class="btn-ghost">Cancel</button><button wire:click="delete" class="btn bg-rose-600 text-white hover:bg-rose-700">Delete</button></div>
        </x-modal>
    @endif
</div>
