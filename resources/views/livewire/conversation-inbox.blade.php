<div class="rfx-inbox {{ $selected ? 'rfx-inbox--open' : '' }}" wire:poll.10s>
    <style>
        /* Bandeja al estilo WhatsApp Web: chats a la izquierda, conversación a la derecha. */
        .rfx-inbox { --ib-border: #d1d7db; --ib-bg: #ffffff; --ib-bar: #f0f2f5; --ib-hover: #f5f6f6; --ib-active: #f0f2f5; --ib-text: #111b21; --ib-muted: #667781; --ib-green: #25d366; --ib-chip: #e7fce3; --ib-chip-text: #008069; }
        .dark .rfx-inbox { --ib-border: #2a3942; --ib-bg: #111b21; --ib-bar: #202c33; --ib-hover: #202c33; --ib-active: #2a3942; --ib-text: #e9edef; --ib-muted: #8696a0; --ib-chip: #0a332c; --ib-chip-text: #00a884; }
        .rfx-inbox { display: grid; grid-template-columns: minmax(18rem, 24rem) 1fr; height: calc(100vh - 11rem); min-height: 32rem; border: 1px solid var(--ib-border); border-radius: .75rem; overflow: hidden; background: var(--ib-bg); color: var(--ib-text); font-family: "Segoe UI", Helvetica, Arial, sans-serif; }
        .rfx-inbox__list { display: flex; flex-direction: column; border-right: 1px solid var(--ib-border); min-width: 0; }
        .rfx-inbox__search { padding: .6rem .75rem .4rem; background: var(--ib-bg); }
        .rfx-inbox__search input { width: 100%; padding: .5rem .9rem; border: 0; border-radius: .5rem; background: var(--ib-bar); color: var(--ib-text); font-size: .875rem; outline: none; }
        .rfx-inbox__chips { display: flex; gap: .4rem; padding: .2rem .75rem .6rem; flex-wrap: wrap; }
        .rfx-inbox__chip { border: 0; border-radius: 1rem; padding: .3rem .8rem; font-size: .8rem; background: var(--ib-bar); color: var(--ib-muted); cursor: pointer; }
        .rfx-inbox__chip--on { background: var(--ib-chip); color: var(--ib-chip-text); font-weight: 600; }
        .rfx-inbox__chip b { margin-left: .25rem; background: #ea0038; color: #fff; border-radius: 1rem; padding: 0 .4rem; font-size: .7rem; }
        .rfx-inbox__items { flex: 1; overflow-y: auto; }
        .rfx-inbox__item { display: flex; gap: .75rem; align-items: center; width: 100%; padding: .65rem .75rem; border: 0; background: none; text-align: left; cursor: pointer; color: inherit; }
        .rfx-inbox__item:hover { background: var(--ib-hover); }
        .rfx-inbox__item--active { background: var(--ib-active); }
        .rfx-inbox__avatar { flex: none; width: 3rem; height: 3rem; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: 600; font-size: 1rem; color: #fff; background: #6a7175; }
        .rfx-inbox__body { flex: 1; min-width: 0; border-bottom: 1px solid var(--ib-border); padding-bottom: .65rem; margin-bottom: -.65rem; }
        .rfx-inbox__row { display: flex; justify-content: space-between; gap: .5rem; align-items: baseline; }
        .rfx-inbox__name { font-size: 1rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .rfx-inbox__time { font-size: .72rem; color: var(--ib-muted); white-space: nowrap; }
        .rfx-inbox__time--unread { color: var(--ib-green); font-weight: 600; }
        .rfx-inbox__preview { font-size: .85rem; color: var(--ib-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .rfx-inbox__tags { display: flex; gap: .3rem; align-items: center; flex: none; }
        .rfx-inbox__tag { font-size: .66rem; padding: .05rem .4rem; border-radius: .3rem; white-space: nowrap; }
        .rfx-inbox__tag--waiting { background: #fde8ec; color: #ea0038; font-weight: 600; }
        .rfx-inbox__tag--human { background: var(--ib-chip); color: var(--ib-chip-text); }
        .rfx-inbox__dot { width: 1.25rem; height: 1.25rem; border-radius: 50%; background: var(--ib-green); color: #fff; font-size: .7rem; display: flex; align-items: center; justify-content: center; font-weight: 700; }
        .rfx-inbox__none { padding: 2rem 1rem; text-align: center; color: var(--ib-muted); font-size: .875rem; }
        .rfx-inbox__pane { display: flex; flex-direction: column; min-width: 0; min-height: 0; }
        .rfx-inbox__head { display: flex; align-items: center; gap: .75rem; padding: .55rem 1rem; background: var(--ib-bar); border-bottom: 1px solid var(--ib-border); }
        .rfx-inbox__head .rfx-inbox__avatar { width: 2.5rem; height: 2.5rem; font-size: .9rem; }
        .rfx-inbox__who { flex: 1; min-width: 0; }
        .rfx-inbox__who strong { display: block; font-weight: 500; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .rfx-inbox__who span { font-size: .78rem; color: var(--ib-muted); }
        .rfx-inbox__actions { display: flex; gap: .4rem; flex-wrap: wrap; justify-content: flex-end; }
        .rfx-inbox__btn { border: 1px solid var(--ib-border); background: var(--ib-bg); color: var(--ib-text); border-radius: .5rem; padding: .35rem .75rem; font-size: .8rem; cursor: pointer; text-decoration: none; white-space: nowrap; }
        .rfx-inbox__btn--primary { background: #008069; border-color: #008069; color: #fff; }
        .rfx-inbox__back { display: none; border: 0; background: none; font-size: 1.3rem; color: var(--ib-muted); cursor: pointer; }
        .rfx-inbox__chat { flex: 1; min-height: 0; display: flex; }
        .rfx-inbox__chat > div { flex: 1; }
        .rfx-inbox .rfx-chat { height: 100%; border: 0; border-radius: 0; }
        .rfx-inbox .rfx-chat__log { height: auto; max-height: none; flex: 1; }
        .rfx-inbox__welcome { margin: auto; text-align: center; color: var(--ib-muted); padding: 2rem; }
        .rfx-inbox__welcome h3 { font-size: 1.6rem; font-weight: 300; color: var(--ib-text); margin-bottom: .5rem; }
        .rfx-inbox__welcome-wrap { flex: 1; display: flex; background: var(--ib-bar); border-bottom: 6px solid #25d366; }
        /* En pantallas pequeñas se ve la lista o el chat, como en el celular. */
        @media (max-width: 900px) {
            .rfx-inbox { grid-template-columns: 1fr; height: calc(100vh - 9rem); }
            .rfx-inbox--open .rfx-inbox__list { display: none; }
            .rfx-inbox:not(.rfx-inbox--open) .rfx-inbox__pane { display: none; }
            .rfx-inbox__back { display: block; }
            .rfx-inbox__head { flex-wrap: wrap; padding: .5rem .6rem; }
            .rfx-inbox__who { flex-basis: calc(100% - 6rem); }
            .rfx-inbox__actions { width: 100%; justify-content: flex-start; }
            .rfx-inbox__actions .rfx-inbox__btn { padding: .3rem .55rem; font-size: .75rem; }
        }
    </style>

    @php
        $avatarColors = ['#00a884', '#027eb5', '#7f66ff', '#e26b4f', '#d4a017', '#06cf9c', '#a5517f', '#53627c'];
        $initials = fn (?string $name): string => collect(preg_split('/\s+/', trim((string) $name)) ?: [])
            ->filter()->take(2)->map(fn (string $part): string => mb_strtoupper(mb_substr($part, 0, 1)))->implode('') ?: '#';
        $color = fn (int $id): string => $avatarColors[$id % count($avatarColors)];
        $displayName = fn ($customer): string => $customer?->name
            ?: ($customer?->wa_username ? '@'.$customer->wa_username : null)
            ?: ($customer?->phone ?: 'Cliente sin nombre');
        $subtitle = fn ($customer): string => collect([
            $customer?->phone,
            $customer?->wa_username ? '@'.$customer->wa_username : null,
        ])->filter()->implode(' · ');
        $timeLabel = function ($at): string {
            if ($at === null) {
                return '';
            }
            $at = $at->copy()->timezone(config('app.timezone'));

            return match (true) {
                $at->isToday() => $at->format('g:i a'),
                $at->isYesterday() => 'Ayer',
                $at->gt(now()->subDays(6)) => \Illuminate\Support\Str::ucfirst($at->locale('es')->translatedFormat('l')),
                default => $at->format('d/m/Y'),
            };
        };
    @endphp

    <section class="rfx-inbox__list">
        <div class="rfx-inbox__search">
            <input type="search" wire:model.live.debounce.400ms="search" placeholder="Buscar por nombre, teléfono, @usuario o cédula">
        </div>
        <div class="rfx-inbox__chips">
            @foreach (['all' => 'Todas', 'waiting' => 'Esperan asesor', 'human' => 'Con asesor', 'mine' => 'Mías'] as $key => $label)
                <button type="button" wire:click="setFilter('{{ $key }}')" @class(['rfx-inbox__chip', 'rfx-inbox__chip--on' => $filter === $key])>
                    {{ $label }}@if ($key === 'waiting' && $waitingCount > 0)<b>{{ $waitingCount }}</b>@endif
                </button>
            @endforeach
        </div>

        <div class="rfx-inbox__items">
            @forelse ($conversations as $conversation)
                @php
                    $customer = $conversation->customer;
                    $preview = $conversation->previewMessage;
                    $unread = $conversation->hasUnreadForAgent();
                    $lastAt = collect([$conversation->last_user_message_at, $conversation->last_bot_message_at, $conversation->last_agent_message_at])->filter()->max();
                @endphp
                <button type="button" wire:key="conv-{{ $conversation->id }}" wire:click="select({{ $conversation->id }})"
                    @class(['rfx-inbox__item', 'rfx-inbox__item--active' => $selected?->id === $conversation->id])>
                    <span class="rfx-inbox__avatar" style="background: {{ $color($conversation->customer_id) }}">{{ $initials($displayName($customer)) }}</span>
                    <span class="rfx-inbox__body">
                        <span class="rfx-inbox__row">
                            <span class="rfx-inbox__name">{{ $displayName($customer) }}</span>
                            <span @class(['rfx-inbox__time', 'rfx-inbox__time--unread' => $unread])>{{ $timeLabel($lastAt) }}</span>
                        </span>
                        <span class="rfx-inbox__row">
                            <span class="rfx-inbox__preview">
                                @if ($preview?->direction === 'outbound')
                                    {{ $preview->sent_by_user_id ? 'Tú: ' : 'Bot: ' }}
                                @endif{{ \App\Livewire\ConversationInbox::previewText($preview) }}
                            </span>
                            <span class="rfx-inbox__tags">
                                @if ($conversation->handoff_status === \App\Models\ConversationState::HANDOFF_REQUESTED)
                                    <span class="rfx-inbox__tag rfx-inbox__tag--waiting">Espera asesor</span>
                                @elseif ($conversation->handoff_status === \App\Models\ConversationState::HANDOFF_ACTIVE)
                                    <span class="rfx-inbox__tag rfx-inbox__tag--human">{{ $conversation->assignedUser?->name ?? 'Asesor' }}</span>
                                @endif
                                @if ($unread)
                                    <span class="rfx-inbox__dot" title="Mensajes sin leer">•</span>
                                @endif
                            </span>
                        </span>
                    </span>
                </button>
            @empty
                <p class="rfx-inbox__none">{{ $search !== '' || $filter !== 'all' ? 'No hay chats con ese filtro.' : 'Aún no hay conversaciones.' }}</p>
            @endforelse
        </div>
    </section>

    <section class="rfx-inbox__pane">
        @if ($selected)
            <header class="rfx-inbox__head">
                <button type="button" class="rfx-inbox__back" wire:click="closeChat" aria-label="Volver a la lista">←</button>
                <span class="rfx-inbox__avatar" style="background: {{ $color($selected->customer_id) }}">{{ $initials($displayName($selected->customer)) }}</span>
                <div class="rfx-inbox__who">
                    <strong>{{ $displayName($selected->customer) }}</strong>
                    <span>
                        {{ $subtitle($selected->customer) }}
                        {{ $subtitle($selected->customer) !== '' ? '·' : '' }}
                        {{ \App\Filament\Resources\Conversations\ConversationResource::handoffLabel($selected) }}
                    </span>
                </div>
                <div class="rfx-inbox__actions">
                    @if ($canManage)
                        @if ($selected->assigned_user_id !== auth()->id())
                            <button type="button" class="rfx-inbox__btn rfx-inbox__btn--primary" wire:click="take">Tomar chat</button>
                        @endif
                        @if ($selected->isHandledByHuman())
                            <button type="button" class="rfx-inbox__btn" wire:click="release" wire:confirm="¿Devolver este chat al asistente automático? El cliente recibirá un aviso.">Devolver al bot</button>
                        @endif
                    @endif
                    <a class="rfx-inbox__btn" href="{{ $detailUrl($selected) }}">Ver ficha y compras</a>
                </div>
            </header>
            <div class="rfx-inbox__chat">
                <livewire:conversation-chat :record="$selected" :key="'chat-'.$selected->id" />
            </div>
        @else
            <div class="rfx-inbox__welcome-wrap">
                <div class="rfx-inbox__welcome">
                    <h3>Conversaciones de WhatsApp</h3>
                    <p>Selecciona un chat de la izquierda para leerlo y responder.</p>
                    @if ($waitingCount > 0)
                        <p style="margin-top: .75rem"><button type="button" class="rfx-inbox__btn rfx-inbox__btn--primary" wire:click="setFilter('waiting')">Ver {{ $waitingCount }} chat(s) que esperan asesor</button></p>
                    @endif
                </div>
            </div>
        @endif
    </section>
</div>
