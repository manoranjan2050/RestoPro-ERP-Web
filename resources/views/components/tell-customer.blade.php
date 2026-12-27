@props(['customer', 'text', 'mark' => null])
{{-- WhatsApp + SMS buttons with the message already written. The person taps Send themselves, so it costs nothing extra. --}}
@if ($customer->mobile)
    <div {{ $attributes->merge(['class' => 'grid grid-cols-2 gap-2']) }}>
        <a href="{{ $customer->whatsappUrl($text) }}" target="_blank" rel="noopener" @if ($mark) @click="$wire.{{ $mark }}" @endif
           class="flex items-center justify-center gap-2 rounded-xl bg-[#25D366] px-3 py-3 text-sm font-bold text-emerald-950 shadow-sm transition hover:brightness-95">
            <svg class="size-5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2Zm5.3 14.2c-.2.6-1.3 1.2-1.8 1.2-.5.1-1 .1-3.3-.8-2.8-1.1-4.5-3.9-4.7-4.1-.1-.2-1.1-1.5-1.1-2.8 0-1.4.7-2 1-2.3.2-.3.5-.3.7-.3h.5c.2 0 .4 0 .6.5l.8 2c.1.2.1.4 0 .5l-.3.5-.4.4c-.1.1-.3.3-.1.6.2.3.8 1.3 1.6 2 1.1 1 2 1.3 2.3 1.4.3.1.5.1.6-.1l.9-1c.2-.3.4-.2.6-.1l1.9.9c.3.1.5.2.5.3.1.2.1.7-.1 1.2Z"/></svg> WhatsApp
        </a>
        <a href="{{ \App\Services\Khata::smsUrl($customer, $text) }}" @if ($mark) @click="$wire.{{ $mark }}" @endif
           class="flex items-center justify-center gap-2 rounded-xl bg-sky-600 px-3 py-3 text-sm font-bold text-white shadow-sm transition hover:bg-sky-700">
            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 10h8M8 14h5M21 12a8 8 0 0 1-8 8H4l2-3a8 8 0 1 1 15-5Z"/></svg> SMS
        </a>
    </div>
@else
    <p class="rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-500/10 dark:text-amber-300">Add this customer's mobile number to send WhatsApp or SMS.</p>
@endif
