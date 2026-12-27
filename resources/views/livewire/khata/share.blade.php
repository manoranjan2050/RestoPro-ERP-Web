<div class="mx-auto max-w-lg space-y-4">
    {{-- Shop --}}
    <div class="flex items-center gap-3">
        @if ($logo)<img src="{{ $logo }}" alt="" class="size-12 rounded-2xl object-cover shadow-sm">
        @else<span class="grid size-12 place-items-center rounded-2xl bg-gradient-to-br from-brand-500 to-rose-500 text-xl font-extrabold text-white">{{ mb_strtoupper(mb_substr($shop, 0, 1)) }}</span>@endif
        <div class="min-w-0"><p class="truncate text-lg font-extrabold">{{ $shop }}</p><p class="truncate text-xs text-slate-500">{{ $tagline ?: $address }}</p></div>
    </div>

    @if ($locked)
        <form wire:submit="unlock" class="card p-6 text-center">
            <div class="mx-auto grid size-14 place-items-center rounded-2xl bg-teal-50 text-teal-700 dark:bg-teal-500/10"><x-icon name="lock" class="size-7" /></div>
            <h1 class="mt-3 text-lg font-bold">Enter your 4-digit PIN</h1>
            <p class="mt-1 text-sm text-slate-500">Ask {{ $shop }} if you don't know it.</p>
            <input wire:model="pin" inputmode="numeric" maxlength="4" autocomplete="one-time-code" autofocus aria-label="PIN" class="input mx-auto mt-4 w-40 text-center font-mono text-2xl tracking-[0.5em]" placeholder="••••">
            @error('pin') <p class="error">{{ $message }}</p> @enderror
            <button class="btn-primary mt-4 w-40">Open khata</button>
        </form>
    @else
        {{-- Balance --}}
        <div @class(['relative overflow-clip rounded-3xl p-6 text-white shadow-xl', 'bg-gradient-to-br from-rose-600 via-rose-700 to-fuchsia-900 shadow-rose-900/20' => $balance > 0, 'bg-gradient-to-br from-emerald-700 to-teal-900 shadow-emerald-900/20' => $balance <= 0])>
            <div class="pointer-events-none absolute -right-14 -top-14 size-48 rounded-full bg-white/10"></div>
            <div class="relative">
                <h1 class="text-sm font-medium text-white/90">{{ $c->name }}</h1>
                <p class="mt-3 text-5xl font-extrabold tabular-nums">{{ money(abs($balance)) }}</p>
                <p class="mt-1 text-sm text-white/90">{{ $balance > 0 ? 'to pay'.($due ? ($due->isToday() ? ', due today' : ($due->isPast() ? ', was due '.$due->format('d M Y') : ' by '.$due->format('d M Y')) ) : '') : ($balance < 0 ? 'advance kept with us' : 'All settled. Thank you!') }}</p>
                <dl class="mt-5 grid grid-cols-2 gap-3 border-t border-white/20 pt-4 text-sm">
                    <div><dt class="text-white/80">Total credit</dt><dd class="font-bold tabular-nums">{{ money($given) }}</dd></div>
                    <div><dt class="text-white/80">You paid</dt><dd class="font-bold tabular-nums">{{ money($got) }}</dd></div>
                </dl>
            </div>
        </div>

        {{-- Pay --}}
        @if ($upi)
            <div class="card p-5 text-center">
                <h2 class="font-bold">Pay {{ money($balance) }} by UPI</h2>
                <div class="mx-auto mt-3 w-52 rounded-2xl bg-white p-3 ring-1 ring-slate-200 [&_svg]:h-auto [&_svg]:w-full" role="img" aria-label="UPI QR code for {{ money($balance) }}">{!! $qr !!}</div>
                <p class="mt-2 text-xs text-slate-500">Scan with any UPI app · {{ $upiId }}</p>
                <a href="{{ $upi }}" class="btn-primary mt-4 w-full justify-center py-3 sm:hidden">Open UPI app</a>
                <p class="mt-3 text-xs text-slate-500">After paying, tell the shop. They update your khata by hand.</p>
            </div>
        @endif

        {{-- Entries --}}
        <div class="card overflow-hidden">
            <h2 class="border-b border-slate-100 px-5 py-4 font-bold dark:border-slate-800">All entries</h2>
            @forelse ($rows as $e)
                <div wire:key="s-{{ $e->id }}" class="flex items-center gap-3 border-b border-slate-100 px-5 py-3 last:border-0 dark:border-slate-800">
                    <span @class(['grid size-9 shrink-0 place-items-center rounded-full text-lg font-bold', 'bg-rose-50 text-rose-600 dark:bg-rose-500/10' => $e->isCredit(), 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10' => ! $e->isCredit()]) aria-hidden="true">{{ $e->isCredit() ? '+' : '−' }}</span>
                    <div class="min-w-0 flex-1"><p class="truncate text-sm font-semibold">{{ $e->isCredit() ? ($e->order ? $e->title() : 'Credit') : 'You paid'.($e->mode ? ' · '.\App\Models\OrderPayment::MODES[$e->mode][0] : '') }}</p><p class="text-xs text-slate-500">{{ $e->date->format('d M Y') }}{{ $e->note ? ' · '.$e->note : '' }}</p></div>
                    <div class="shrink-0 text-right"><p @class(['font-bold tabular-nums', 'text-rose-600 dark:text-rose-400' => $e->isCredit(), 'text-emerald-700 dark:text-emerald-400' => ! $e->isCredit()])>{{ money($e->amount) }}</p><p class="text-[11px] tabular-nums text-slate-500">Balance {{ \App\Services\Khata::balanceText($e->running) }}</p></div>
                </div>
            @empty
                <p class="px-5 py-10 text-center text-sm text-slate-500">No entries yet.</p>
            @endforelse
        </div>

        <div class="grid grid-cols-2 gap-2">
            <a href="{{ route('khata.share.pdf', $token) }}" class="btn-ghost justify-center py-3"><x-icon name="doc" class="size-4" /> PDF</a>
            @if ($phone)<a href="tel:{{ $phone }}" class="btn-ghost justify-center py-3">Call shop</a>@endif
        </div>
        <p class="text-center text-xs text-slate-500">As of {{ now()->format('d M Y, h:i A') }}. Something wrong? Please call the shop.</p>
    @endif
</div>
