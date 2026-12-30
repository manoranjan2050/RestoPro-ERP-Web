<div class="space-y-5">
    {{-- Totals --}}
    <div class="relative overflow-clip rounded-3xl bg-gradient-to-br from-emerald-700 via-teal-700 to-cyan-800 p-5 text-white shadow-xl shadow-teal-900/20 sm:p-7">
        <div class="pointer-events-none absolute -right-12 -top-16 size-52 rounded-full bg-white/10"></div>
        <div class="relative flex flex-wrap items-end gap-x-10 gap-y-4">
            <div>
                <p class="text-sm font-medium text-white/85">You will get</p>
                <p class="mt-1 text-4xl font-extrabold tabular-nums sm:text-5xl">{{ money($totals['due']) }}</p>
                <p class="mt-1 text-sm text-white/85">from {{ $counts['due'] }} {{ Str::plural('customer', $counts['due']) }}</p>
            </div>
            @if ($totals['advance'] > 0)
                <div><p class="text-sm font-medium text-white/85">Advance you hold</p><p class="mt-1 text-2xl font-extrabold tabular-nums">{{ money($totals['advance']) }}</p></div>
            @endif
            <div class="ml-auto flex gap-2">
                @can('manage-settings')<button wire:click="openSettings" class="btn bg-white/15 text-white hover:bg-white/25"><x-icon name="cog" class="size-4" /> Khata settings</button>@endcan
                <button wire:click="add" class="btn bg-white text-teal-800 hover:bg-teal-50"><x-icon name="plus" class="size-4" /> Add customer</button>
            </div>
        </div>
    </div>

    @if (! $upi)
        @can('manage-settings')
            <button wire:click="openSettings" class="flex w-full items-center gap-3 rounded-2xl bg-amber-50 px-4 py-3 text-left text-sm text-amber-900 ring-1 ring-amber-200 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-500/30">
                <span class="flex-1"><b>Add your UPI ID</b> so customers can scan a QR and pay from their khata page.</span><span class="font-semibold">Add →</span>
            </button>
        @endcan
    @endif

    <div class="flex flex-wrap items-center gap-3">
        <div class="relative min-w-56 flex-1 sm:max-w-sm">
            <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-slate-400"><x-icon name="search" class="size-4" /></span>
            <input wire:model.live.debounce.300ms="search" type="search" class="input pl-9" placeholder="Search name or mobile" aria-label="Search">
        </div>
        <div class="flex gap-1 overflow-x-auto rounded-xl bg-slate-100 p-1 dark:bg-slate-800">
            @foreach (['due' => 'To collect', 'late' => 'Due now', 'advance' => 'Advance', 'all' => 'All'] as $k => $label)
                <button wire:click="$set('show', '{{ $k }}')" @class(['whitespace-nowrap rounded-lg px-3 py-1.5 text-sm font-semibold transition', 'bg-white shadow-sm dark:bg-slate-700' => $show === $k, 'text-slate-500' => $show !== $k])>{{ $label }} <span class="tabular-nums {{ $k === 'late' && $counts['late'] ? 'text-rose-600' : 'text-slate-400' }}">{{ $counts[$k] }}</span></button>
            @endforeach
        </div>
    </div>

    <div class="card overflow-hidden">
        @forelse ($rows as $r)
            <div wire:key="k-{{ $r['c']->id }}" class="flex items-center gap-3 border-b border-slate-100 px-4 py-3 last:border-0 sm:px-5 dark:border-slate-800">
                <a href="{{ route('khata.show', $r['c']) }}" wire:navigate class="flex min-w-0 flex-1 items-center gap-3">
                    <span class="grid size-11 shrink-0 place-items-center rounded-full bg-gradient-to-br from-teal-500 to-cyan-700 text-sm font-bold text-white">{{ $r['c']->initials() }}</span>
                    <span class="min-w-0 flex-1">
                        <span class="block truncate font-semibold">{{ $r['c']->name }}</span>
                        <span class="block truncate text-xs text-slate-500">
                            @if ($r['due'])<span @class(['font-semibold', 'text-rose-600' => $r['late'], 'text-amber-700 dark:text-amber-400' => ! $r['late']])>{{ $r['due']->isToday() ? 'Due today' : ($r['late'] ? 'Late since '.$r['due']->format('d M') : 'Due '.$r['due']->format('d M')) }}</span> · @endif
                            @if ($r['last']){{ $r['last']->type === 'credit' ? 'Gave' : 'Got' }} {{ money($r['last']->amount) }} on {{ $r['last']->date->format('d M') }}@else No entries yet @endif
                        </span>
                    </span>
                    <span class="shrink-0 text-right">
                        <span @class(['block text-lg font-extrabold tabular-nums', 'text-rose-600 dark:text-rose-400' => $r['balance'] > 0, 'text-emerald-600 dark:text-emerald-400' => $r['balance'] <= 0])>{{ money(abs($r['balance'])) }}</span>
                        <span class="block text-[11px] text-slate-500">{{ $r['balance'] > 0 ? 'you will get' : ($r['balance'] < 0 ? 'advance' : ($r['last'] ? 'settled' : 'no entries')) }}</span>
                    </span>
                </a>
                @if ($r['balance'] > 0 && $r['c']->mobile)
                    <a href="{{ $r['c']->whatsappUrl(\App\Services\Khata::message('reminder', $r['c'])) }}" target="_blank" rel="noopener" @click="$wire.markReminded({{ $r['c']->id }})"
                       class="shrink-0 rounded-xl bg-emerald-50 px-3 py-2 text-xs font-bold text-emerald-700 hover:bg-emerald-100 dark:bg-emerald-500/10 dark:text-emerald-300" title="{{ $r['c']->reminded_at ? 'Last reminded '.$r['c']->reminded_at->diffForHumans() : 'Never reminded' }}">Remind</a>
                @endif
            </div>
        @empty
            <div class="flex flex-col items-center gap-2 px-6 py-14 text-center">
                <span class="grid size-14 place-items-center rounded-2xl bg-teal-50 text-teal-600 dark:bg-teal-500/10"><x-icon name="wallet" class="size-7" /></span>
                <h3 class="text-lg font-bold">{{ ! $hasAny ? 'No khata yet' : ($search !== '' ? 'No customer matches' : 'Nothing here') }}</h3>
                <p class="max-w-md text-sm text-slate-500">{{ ! $hasAny ? 'Add a customer and write what you gave on credit. You can tell them on WhatsApp or SMS right after saving.' : ($show === 'late' ? 'Nobody has crossed their due date.' : 'Try another filter, or add a customer.') }}</p>
                <button wire:click="add" class="btn-primary mt-2">Add customer</button>
            </div>
        @endforelse
    </div>

    @if ($showForm)
        <x-modal title="Add customer to khata" size="max-w-md">
            <form wire:submit="saveCustomer" class="space-y-4">
                <div>
                    <label class="label" for="kc-mob">Mobile</label>
                    <input id="kc-mob" wire:model="mobile" class="input" inputmode="numeric" placeholder="10-digit mobile" autofocus>
                    @error('mobile') <p class="error">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="label" for="kc-name">Name</label>
                    <input id="kc-name" wire:model="name" class="input" maxlength="80">
                    @error('name') <p class="error">{{ $message }}</p> @enderror
                </div>
                <p class="text-xs text-slate-500">If this mobile is already in your customer list, their khata opens.</p>
                <div class="flex justify-end gap-2"><button type="button" wire:click="cancel" class="btn-ghost">Cancel</button><button class="btn-primary">Open khata</button></div>
            </form>
        </x-modal>
    @endif

    @if ($showSettings)
        <x-modal title="Khata settings">
            <form wire:submit="saveSettings" class="space-y-5">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label class="label" for="ks-upi">Your UPI ID</label>
                        <input id="ks-upi" wire:model="s.upi_id" class="input" placeholder="yourshop@okhdfcbank" autocapitalize="off">
                        @error('s.upi_id') <p class="error">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="label" for="ks-upin">Name on UPI</label>
                        <input id="ks-upin" wire:model="s.upi_name" class="input" placeholder="{{ \App\Models\Setting::get('business_name') }}">
                        @error('s.upi_name') <p class="error">{{ $message }}</p> @enderror
                    </div>
                </div>
                <p class="-mt-2 text-xs text-slate-500">Money goes straight to your bank. This app can't see UPI payments, so record each one with “You got”.</p>
                <label class="flex gap-3 text-sm"><input type="checkbox" wire:model="s.in_sales" class="mt-0.5 size-4 rounded border-slate-300 text-brand-500">
                    <span><b>Add khata money to the day's Cash Collection</b><br><span class="text-xs text-slate-500">Turn off if you type the full drawer total yourself, otherwise it is counted twice. Applies to new entries only.</span></span></label>
                <label class="flex gap-3 text-sm"><input type="checkbox" wire:model="s.cashier" class="mt-0.5 size-4 rounded border-slate-300 text-brand-500">
                    <span><b>Cashiers may give credit on bills</b></span></label>
                <div class="space-y-4 border-t border-slate-100 pt-4 dark:border-slate-800">
                    <p class="text-sm font-bold">Messages <span class="block text-xs font-normal text-slate-500">Write them in any language. Use {name} {amount} {date} {balance} {note} {shop} {link}. Clear a box to get the standard text back.</span></p>
                    @foreach (['credit' => 'When you give credit', 'payment' => 'When you get money', 'reminder' => 'Reminder'] as $k => $label)
                        <div>
                            <label class="label" for="ks-{{ $k }}">{{ $label }}</label>
                            <textarea id="ks-{{ $k }}" wire:model="s.{{ $k }}" rows="5" class="input text-sm"></textarea>
                            @error('s.'.$k) <p class="error">{{ $message }}</p> @enderror
                        </div>
                    @endforeach
                </div>
                <div class="flex justify-end gap-2"><button type="button" wire:click="cancel" class="btn-ghost">Cancel</button><button class="btn-primary">Save</button></div>
            </form>
        </x-modal>
    @endif
</div>
