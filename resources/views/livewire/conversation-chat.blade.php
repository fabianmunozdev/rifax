<div class="rfx-chat" wire:poll.5s x-data="{ zoom: null }" x-on:rfx-lightbox.window="zoom = $event.detail">
    <template x-if="zoom">
        <div class="rfx-lightbox" x-on:click="zoom = null" x-on:keydown.escape.window="zoom = null"><img :src="zoom" alt=""></div>
    </template>
    <style>
        /* Colores y formas de WhatsApp para que el chat se sienta familiar. */
        .rfx-chat { --rfx-border: #d1d7db; --rfx-bg: #efeae2; --rfx-in: #ffffff; --rfx-out: #d9fdd3; --rfx-agent: #d9fdd3; --rfx-muted: #667781; --rfx-text: #111b21; --rfx-input: #ffffff; --rfx-bar: #f0f2f5; --rfx-tick: #53bdeb; --rfx-pill: #ffffffe6; --rfx-dot: rgb(0 0 0 / .05); }
        .dark .rfx-chat { --rfx-border: #2a3942; --rfx-bg: #0b141a; --rfx-in: #202c33; --rfx-out: #005c4b; --rfx-agent: #005c4b; --rfx-muted: #8696a0; --rfx-text: #e9edef; --rfx-input: #2a3942; --rfx-bar: #202c33; --rfx-pill: #182229; --rfx-dot: rgb(255 255 255 / .03); }
        .rfx-chat { display: flex; flex-direction: column; border: 1px solid var(--rfx-border); border-radius: .75rem; overflow: hidden; color: var(--rfx-text); font-family: "Segoe UI", Helvetica, Arial, sans-serif; }
        .rfx-chat__log { display: flex; flex-direction: column; gap: .2rem; height: 36rem; max-height: 70vh; overflow-y: auto; padding: 1rem 6%; background-color: var(--rfx-bg); background-image: radial-gradient(var(--rfx-dot) 1px, transparent 1px); background-size: 18px 18px; }
        .rfx-chat__older { align-self: center; font-size: .75rem; color: var(--rfx-muted); background: var(--rfx-pill); border: 0; border-radius: .5rem; padding: .25rem .75rem; cursor: pointer; box-shadow: 0 1px .5px rgb(11 20 26 / .13); }
        .rfx-chat__day { align-self: center; font-size: .72rem; color: var(--rfx-muted); padding: .3rem .75rem; margin: .6rem 0; border-radius: .5rem; background: var(--rfx-pill); box-shadow: 0 1px .5px rgb(11 20 26 / .13); text-transform: uppercase; }
        .rfx-msg { position: relative; max-width: min(30rem, 78%); padding: .35rem .5rem .3rem .55rem; border-radius: .5rem; font-size: .875rem; line-height: 1.35; box-shadow: 0 1px .5px rgb(11 20 26 / .13); overflow-wrap: anywhere; margin-top: .35rem; }
        .rfx-msg__text { display: block; white-space: pre-wrap; padding-right: .25rem; }
        .rfx-msg--in { align-self: flex-start; background: var(--rfx-in); border-top-left-radius: 0; }
        .rfx-msg--out { align-self: flex-end; background: var(--rfx-out); border-top-right-radius: 0; }
        .rfx-msg--in::before, .rfx-msg--out::before { content: ""; position: absolute; top: 0; width: 8px; height: 13px; }
        .rfx-msg--in::before { left: -8px; background: var(--rfx-in); clip-path: polygon(100% 0, 0 0, 100% 100%); }
        .rfx-msg--out::before { right: -8px; background: var(--rfx-out); clip-path: polygon(0 0, 100% 0, 0 100%); }
        .rfx-msg__who { display: block; font-size: .75rem; font-weight: 600; color: #06cf9c; margin-bottom: .1rem; }
        .rfx-msg--agent .rfx-msg__who { color: #027eb5; }
        .dark .rfx-msg--agent .rfx-msg__who { color: #53bdeb; }
        .rfx-msg__meta { display: flex; justify-content: flex-end; align-items: center; gap: .2rem; font-size: .68rem; color: var(--rfx-muted); margin-top: .1rem; white-space: nowrap; }
        .rfx-msg__meta--failed { color: #ea0038; font-weight: 600; }
        .rfx-tick { font-size: .8rem; letter-spacing: -.35em; padding-right: .3em; }
        .rfx-tick--read { color: var(--rfx-tick); }
        .rfx-msg__tag { display: inline-flex; align-items: center; gap: .3rem; font-size: .75rem; color: var(--rfx-muted); margin-bottom: .2rem; }
        .rfx-msg__buttons { display: flex; flex-direction: column; gap: 1px; margin: .35rem -.5rem -.3rem -.55rem; border-top: 1px solid rgb(0 0 0 / .08); }
        .rfx-msg__buttons span { text-align: center; padding: .45rem; font-size: .85rem; color: #027eb5; }
        .dark .rfx-msg__buttons span { color: #53bdeb; }
        .rfx-media { display: block; margin: -.1rem -.3rem .25rem -.3rem; border-radius: .4rem; overflow: hidden; }
        .rfx-media img, .rfx-media video { display: block; width: 100%; max-height: 22rem; object-fit: cover; background: rgb(0 0 0 / .05); cursor: zoom-in; }
        .rfx-media--sticker img { width: 9rem; height: 9rem; object-fit: contain; background: none; }
        .rfx-msg--sticker { background: none !important; box-shadow: none; }
        .rfx-msg--sticker::before { display: none; }
        .rfx-audio { display: flex; align-items: center; gap: .5rem; min-width: 16rem; padding: .2rem 0; }
        .rfx-audio audio { width: 100%; height: 2.25rem; }
        .rfx-doc { display: flex; align-items: center; gap: .6rem; padding: .55rem .6rem; margin: 0 -.25rem .25rem; border-radius: .4rem; background: rgb(0 0 0 / .05); color: inherit; text-decoration: none; min-width: 14rem; }
        .rfx-doc__icon { font-size: 1.6rem; }
        .rfx-doc__name { font-size: .85rem; font-weight: 500; }
        .rfx-doc__meta { font-size: .7rem; color: var(--rfx-muted); }
        .rfx-media-pending { font-size: .78rem; color: var(--rfx-muted); font-style: italic; padding: .3rem 0; }
        .rfx-location { display: block; color: #027eb5; text-decoration: underline; }
        .rfx-chat__empty { margin: auto; color: var(--rfx-muted); font-size: .875rem; background: var(--rfx-pill); padding: .4rem .9rem; border-radius: .5rem; }
        .rfx-chat__composer { display: flex; gap: .5rem; align-items: flex-end; padding: .6rem .75rem; background: var(--rfx-bar); }
        .rfx-chat__composer textarea { flex: 1; resize: none; min-height: 2.6rem; max-height: 10rem; padding: .6rem .9rem; border: 0; border-radius: .6rem; background: var(--rfx-input); color: var(--rfx-text); font-size: .9rem; outline: none; }
        .rfx-chat__notice { padding: .75rem; font-size: .8rem; color: var(--rfx-muted); background: var(--rfx-bar); text-align: center; }
        .rfx-lightbox { position: fixed; inset: 0; z-index: 60; display: flex; align-items: center; justify-content: center; background: rgb(11 20 26 / .92); cursor: zoom-out; }
        .rfx-lightbox img { max-width: 92vw; max-height: 88vh; border-radius: .25rem; }
    </style>

    <div
        class="rfx-chat__log"
        x-data="{ bottom() { this.$el.scrollTop = this.$el.scrollHeight } }"
        x-init="
            bottom();
            {{-- En la bandeja la altura se calcula después de montar: bajar de nuevo. --}}
            $nextTick(() => bottom());
            setTimeout(() => bottom(), 150);
            {{-- Si el agente está cerca del final, seguir los mensajes nuevos. --}}
            let near = true;
            $el.addEventListener('scroll', () => near = $el.scrollHeight - $el.scrollTop - $el.clientHeight < 120);
            new MutationObserver(() => { if (near) bottom() }).observe($el, { childList: true, subtree: true });
        "
        x-on:rfx-chat-sent.window="setTimeout(() => bottom(), 50)"
    >
        @if ($hasOlder)
            <button type="button" class="rfx-chat__older" wire:click="loadOlder">{{ __('admin.resources.conversations.chat.load_older') }}</button>
        @endif

        @php($lastDay = null)
        @forelse ($messages as $message)
            @php($day = $message->created_at?->timezone(config('app.timezone'))->translatedFormat('j M Y'))
            @if ($day !== $lastDay)
                <span class="rfx-chat__day">{{ $day }}</span>
                @php($lastDay = $day)
            @endif

            @php($isOut = $message->direction === 'outbound')
            @php($isAgent = $isOut && $message->sent_by_user_id !== null)
            @php($type = $message->message_type)
            @php($media = data_get($message->payload_json, 'media', []))
            @php($mediaUrl = filled($media['path'] ?? null) ? route('admin.whatsapp-media.show', $message) : null)
            @php($caption = data_get($message->payload_json, $type.'.caption'))
            <div wire:key="msg-{{ $message->id }}" @class(['rfx-msg', 'rfx-msg--in' => ! $isOut, 'rfx-msg--out' => $isOut, 'rfx-msg--agent' => $isAgent, 'rfx-msg--sticker' => $type === 'sticker' && $mediaUrl])>
                @if ($isOut)
                    <span class="rfx-msg__who">
                        {{ $isAgent ? ($message->sentBy?->name ?? __('admin.resources.conversations.chat.agent')) : __('admin.resources.conversations.chat.bot') }}
                    </span>
                @endif

                @if (in_array($type, ['image', 'sticker', 'video', 'audio', 'document'], true) && ! $isOut)
                    @if ($mediaUrl === null)
                        <span class="rfx-media-pending">
                            {{ __('admin.resources.conversations.chat.types.'.$type) }} ·
                            {{ filled($media['error'] ?? null) ? __('admin.resources.conversations.chat.media_failed') : __('admin.resources.conversations.chat.media_loading') }}
                        </span>
                    @elseif ($type === 'image' || $type === 'sticker')
                        <span @class(['rfx-media', 'rfx-media--sticker' => $type === 'sticker'])>
                            <img src="{{ $mediaUrl }}" alt="{{ $caption ?: __('admin.resources.conversations.chat.types.'.$type) }}" loading="lazy" x-on:click="$dispatch('rfx-lightbox', '{{ $mediaUrl }}')">
                        </span>
                    @elseif ($type === 'video')
                        <span class="rfx-media"><video src="{{ $mediaUrl }}" controls preload="metadata"></video></span>
                    @elseif ($type === 'audio')
                        <span class="rfx-audio">
                            <span aria-hidden="true">{{ data_get($message->payload_json, 'audio.voice') ? '🎤' : '🎵' }}</span>
                            <audio src="{{ $mediaUrl }}" controls preload="metadata"></audio>
                        </span>
                        <a class="rfx-doc__meta" href="{{ $mediaUrl }}?download=1">{{ __('admin.resources.conversations.chat.download') }}</a>
                    @else
                        <a class="rfx-doc" href="{{ $mediaUrl }}" target="_blank" rel="noopener">
                            <span class="rfx-doc__icon" aria-hidden="true">📄</span>
                            <span>
                                <span class="rfx-doc__name">{{ $media['filename'] ?? __('admin.resources.conversations.chat.types.document') }}</span><br>
                                <span class="rfx-doc__meta">{{ strtoupper(\Illuminate\Support\Str::afterLast((string) ($media['mime_type'] ?? ''), '/')) }}{{ ($media['file_size'] ?? null) ? ' · '.\Illuminate\Support\Number::fileSize($media['file_size']) : '' }}</span>
                            </span>
                        </a>
                    @endif
                @elseif ($type === 'location')
                    @php($lat = data_get($message->payload_json, 'location.latitude'))
                    @php($lng = data_get($message->payload_json, 'location.longitude'))
                    <span class="rfx-msg__tag">📍 {{ __('admin.resources.conversations.chat.types.location') }}</span>
                    <a class="rfx-location" href="https://www.google.com/maps?q={{ $lat }},{{ $lng }}" target="_blank" rel="noopener">
                        {{ data_get($message->payload_json, 'location.name') ?: data_get($message->payload_json, 'location.address') ?: $lat.', '.$lng }}
                    </a>
                @elseif ($type === 'contacts')
                    <span class="rfx-msg__tag">👤 {{ __('admin.resources.conversations.chat.types.contacts') }}</span>
                    @foreach ((array) data_get($message->payload_json, 'contacts', []) as $contact)
                        <span class="rfx-msg__text">{{ data_get($contact, 'name.formatted_name') }} {{ data_get($contact, 'phones.0.phone') }}</span>
                    @endforeach
                @elseif ($type === 'reaction')
                    <span class="rfx-msg__tag">{{ __('admin.resources.conversations.chat.types.reaction') }}</span>
                @elseif (in_array($type, ['document', 'template'], true))
                    <span class="rfx-msg__tag">{{ __('admin.resources.conversations.chat.types.'.$type) }}</span>
                    @if ($link = data_get($message->payload_json, 'document.link'))
                        <a class="rfx-doc" href="{{ $link }}" target="_blank" rel="noopener">
                            <span class="rfx-doc__icon" aria-hidden="true">📄</span>
                            <span class="rfx-doc__name">{{ data_get($message->payload_json, 'document.filename', $link) }}</span>
                        </a>
                    @endif
                @endif

                @if (filled($message->body_text))
                    <span class="rfx-msg__text" @if ($type === 'reaction') style="font-size: 1.6rem" @endif>{!! \App\Support\WhatsAppText::toHtml($message->body_text) !!}</span>
                @elseif (in_array($type, ['text', 'interactive', 'button', 'other', 'unsupported'], true))
                    <em>{{ __('admin.resources.conversations.chat.no_text') }}</em>
                @endif

                @php($status = $message->provider_status ?: $message->status)
                <span @class(['rfx-msg__meta', 'rfx-msg__meta--failed' => $status === 'failed'])>
                    {{ $message->created_at?->timezone(config('app.timezone'))->format('g:i a') }}
                    @if ($isOut)
                        @if ($status === 'failed')
                            · {{ __('admin.resources.conversations.chat.statuses.failed') }}
                        @elseif ($status === 'read')
                            <span class="rfx-tick rfx-tick--read" title="{{ __('admin.resources.conversations.chat.statuses.read') }}">✓✓</span>
                        @elseif ($status === 'delivered')
                            <span class="rfx-tick" title="{{ __('admin.resources.conversations.chat.statuses.delivered') }}">✓✓</span>
                        @elseif ($status === 'sent')
                            <span class="rfx-tick" title="{{ __('admin.resources.conversations.chat.statuses.sent') }}">✓</span>
                        @else
                            <span title="{{ __('admin.resources.conversations.chat.statuses.generated') }}">🕓</span>
                        @endif
                    @endif
                </span>

                @if ($buttons = data_get($message->payload_json, 'interactive_buttons'))
                    <div class="rfx-msg__buttons">
                        @foreach ($buttons as $button)
                            <span>{{ $button['title'] ?? '' }}</span>
                        @endforeach
                    </div>
                @endif
            </div>
        @empty
            <p class="rfx-chat__empty">{{ __('admin.resources.conversations.chat.empty') }}</p>
        @endforelse
    </div>

    @if (! $canReply)
        <p class="rfx-chat__notice">{{ __('admin.resources.conversations.chat.read_only') }}</p>
    @elseif (! $windowOpen)
        <p class="rfx-chat__notice">{{ __('admin.resources.conversations.chat.window_closed') }}</p>
    @else
        <form class="rfx-chat__composer" wire:submit="send">
            <textarea
                wire:model="draft"
                rows="2"
                maxlength="4000"
                placeholder="{{ __('admin.resources.conversations.chat.placeholder') }}"
                x-on:keydown.enter="if (! $event.shiftKey) { $event.preventDefault(); $el.form.requestSubmit(); }"
            ></textarea>
            <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="send" icon="heroicon-m-paper-airplane">
                {{ __('admin.resources.conversations.chat.send') }}
            </x-filament::button>
        </form>
    @endif
</div>
