<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Enlace para el cliente</x-slot>
        <x-slot name="description">Quien tenga este enlace puede ver y proponer cambios sin contraseña durante {{ $linkDays }} días. Nada cambia en el bot hasta que nosotros lo apliquemos.</x-slot>
        <div x-data="{ copied: false }" style="display:flex;flex-wrap:wrap;gap:.5rem">
            <x-filament::input.wrapper style="flex:1;min-width:16rem">
                <x-filament::input type="text" readonly x-ref="link" :value="$shareUrl" aria-label="Enlace para el cliente" x-on:focus="$el.select()" />
            </x-filament::input.wrapper>
            <x-filament::button color="gray" x-on:click="navigator.clipboard.writeText($refs.link.value); copied = true; setTimeout(() => copied = false, 2000)">
                <span x-text="copied ? 'Copiado' : 'Copiar enlace'">Copiar enlace</span>
            </x-filament::button>
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">Propuestas recibidas</x-slot>
        @forelse ($proposals as $proposal)
            <div style="display:flex;gap:1rem;align-items:center;justify-content:space-between;padding:.75rem 0;{{ $loop->first ? '' : 'border-top:1px solid rgb(128 128 128 / .2)' }}">
                <div style="min-width:0">
                    <strong>{{ $proposal->author_name }}</strong>
                    <span style="opacity:.7">{{ $proposal->submitted_at?->timezone(config('app.timezone'))->format('d/m/Y g:i a') }}</span>
                    @if (filled($proposal->note))
                        <p style="opacity:.8;overflow-wrap:anywhere">{{ \Illuminate\Support\Str::limit($proposal->note, 180) }}</p>
                    @endif
                </div>
                <x-filament::button tag="a" color="gray" :href="route('bot-flows.review', $proposal)" target="_blank">Ver cambios</x-filament::button>
            </div>
        @empty
            <p style="opacity:.7">Todavía no hay propuestas. Cuando el cliente envíe una, aparece aquí.</p>
        @endforelse
    </x-filament::section>
</x-filament-panels::page>
