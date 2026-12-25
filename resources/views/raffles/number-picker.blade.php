<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $raffle->title }} | Selección de números</title>
    @php
        $brandName = $company?->trade_name ?: config('app.name', 'Rifax');
        $drawAt = $raffle->drawAt();
        $drawAtIso = $drawAt?->toIso8601String();
        $drawText = $drawAt
            ? ($drawAt->copy()->locale('es')->translatedFormat('l j \\d\\e F')) . ', ' . $drawAt->format('g:i') . ' ' . ($drawAt->format('A') === 'AM' ? 'a. m.' : 'p. m.')
            : null;
        $money = fn ($value) => '$' . number_format((float) $value, 0, ',', '.');
        $lottery = trim(($raffle->lottery_name ?: '') . ($raffle->lottery_draw_number ? ', sorteo ' . $raffle->lottery_draw_number : ''));
        $freeQuantity = $minQuantity !== $maxQuantity;
        $quantityPrompt = match (true) {
            ! $freeQuantity => 'Elige ' . $quantity . ' ' . ($quantity === 1 ? 'número' : 'números'),
            $minQuantity > 1 => "Elige {$minQuantity} números o más",
            default => 'Elige uno o varios números',
        };
        $hasConfirm = ($pickerConfirmUrl ?? '') !== '';
        $accent = preg_match('/^#[0-9a-f]{6}$/i', (string) $company?->primary_color) ? $company->primary_color : '#bfb21a';
        [$r, $g, $b] = sscanf($accent, '#%02x%02x%02x');
        $accentInk = ((0.2126 * $r + 0.7152 * $g + 0.0722 * $b) / 255) > 0.55 ? '#181715' : '#f4f4f0';
    @endphp
    <meta name="theme-color" content="#181715">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@700&family=Barlow:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/rifax.css') }}?v={{ @filemtime(public_path('css/rifax.css')) }}">
    <style>:root { --accent: {{ $accent }}; --accent-ink: {{ $accentInk }}; }</style>
</head>
<body>
<div class="main picker-page">
    <section class="picker-hero field-night">
        <div class="wrap">
            <header class="bar">
                <a class="bar-brand" href="{{ url('/') }}"><span>{{ $brandName }}</span></a>
                <a class="link" href="{{ url('/') }}#raffles">Ver todas las rifas</a>
            </header>
            <h1 class="head picker-heading">Selecciona {{ $maxQuantity === 1 ? 'tu número' : 'tus números' }}</h1>
        </div>
    </section>

    <section class="picker-body field-paper">
        <div class="wrap">
            @if (isset($pickerAuthError) && is_string($pickerAuthError) && $pickerAuthError !== '')
                <div class="notice notice-warn" role="alert">
                    <p><strong>Este enlace ya venció</strong></p>
                    <p>{{ $pickerAuthError }}</p>
                </div>
            @endif

            @if (! $botPhoneDigits)
                <div class="notice notice-warn" role="alert">
                    <p>No hay un número de WhatsApp del bot configurado en administración. Configura <strong>whatsapp_bot_phone</strong> para habilitar el flujo web hacia WhatsApp.</p>
                </div>
            @endif

            @if ($numbers === [])
                <p class="notice">Esta rifa aún no tiene números cargados.</p>
            @else
                <div class="picker-tools">
                    <div class="picker-search">
                        <label class="visually-hidden" for="number-search">Buscar número</label>
                        <input type="search" id="number-search" inputmode="numeric" placeholder="Buscar número…" autocomplete="off">
                    </div>
                    <ul class="legend" aria-label="Estados de números">
                        <li><span class="legend-swatch legend-swatch--available"></span>Disponible</li>
                        <li><span class="legend-swatch legend-swatch--selected"></span>Tu selección</li>
                        <li><span class="legend-swatch legend-swatch--reserved"></span>Reservado</li>
                        <li><span class="legend-swatch legend-swatch--paid"></span>Pagado</li>
                        <li><span class="legend-swatch legend-swatch--winner"></span>Ganador</li>
                    </ul>
                </div>

                <div class="numbers-feed">
                    <div class="numbers-grid" id="numbers-grid"
                         data-min="{{ $minQuantity }}"
                         data-max="{{ $maxQuantity }}"
                         data-price="{{ (float) $raffle->price_per_number }}"
                         data-prompt="{{ $quantityPrompt }}"
                         data-feed-url="{{ $numbersFeedUrl }}"
                         data-next-cursor="{{ $numbersNextCursor ?? '' }}">
                        @foreach ($numbers as $number)
                            <button type="button" class="number-button"
                                    data-number="{{ $number['number'] }}"
                                    data-status="{{ $number['status'] }}"
                                    aria-pressed="false"
                                    @disabled(($number['selectable'] ?? false) !== true)>
                                <span class="number-label">{{ $number['number'] }}</span>
                                <span class="number-state">{{ $number['status_label'] }}</span>
                            </button>
                        @endforeach
                    </div>
                    <div class="numbers-status" id="numbers-status" aria-live="polite"></div>
                    {{-- Con botón y no al deslizar: así se llega a la información de la rifa, que va debajo. --}}
                    <button type="button" class="btn btn-ink" id="numbers-more" @if (blank($numbersNextCursor ?? null)) hidden @endif>Ver más números</button>
                </div>
            @endif
        </div>
    </section>

    <section class="picker-info field-night">
        <div class="wrap">
            <div class="grid">
                <div class="picker-title">
                    <h2 class="head">{{ $raffle->title }}</h2>
                    <p class="lead">
                        {{ $quantityPrompt }} de {{ $raffle->number_digits }} cifras, a {{ $money($raffle->price_per_number) }} cada uno.
                        @if ($lottery !== '') Se juega con la {{ $lottery }}. @endif
                    </p>
                </div>
                <div class="picker-clock" @if($drawAtIso) data-countdown data-draw-at="{{ $drawAtIso }}" @endif>
                    @if ($drawText)
                        <p class="picker-clock-value num">Faltan <span data-countdown-text>…</span></p>
                        <p class="muted">Sorteo el {{ $drawText }}</p>
                    @else
                        <p class="muted">Fecha de sorteo pendiente de configuración.</p>
                    @endif
                </div>
            </div>
        </div>
    </section>

    @if ($raffle->earlyPrizes->isNotEmpty())
        <section class="field-surface early-prizes-fold-section">
            <div class="wrap">
                @include('partials.early-prizes', ['raffle' => $raffle, 'collapsible' => true])
            </div>
        </section>
    @endif
</div>

@if ($numbers !== [])
    <div class="picker-bar">
        <div class="wrap picker-bar-inner">
            <div class="picker-bar-text">
                <p class="picker-bar-selection num" id="selection-preview">{{ $quantityPrompt }}</p>
                <p class="picker-bar-help picker-bar-count num" id="selection-status">{{ $freeQuantity ? "Máximo {$maxQuantity} por persona" : "0 seleccionados de {$quantity}" }}</p>
                <p class="picker-bar-help" id="cta-help-text">{{ $hasConfirm
                    ? 'Al confirmar te llevamos a WhatsApp, donde ya tendrás los datos de pago.'
                    : 'Se abrirá un mensaje de WhatsApp listo para enviar. No necesitas editarlo.' }}</p>
                <p class="picker-bar-help">Al continuar aceptas los <a class="link" href="{{ route('legal.terms') }}" target="_blank">términos y condiciones</a> y la <a class="link" href="{{ route('legal.privacy') }}" target="_blank">política de datos personales</a>.</p>
                <p class="feedback" id="selection-feedback" aria-live="polite"></p>
            </div>
            <a id="send-selection-link" class="btn btn-accent cta" href="#" aria-disabled="true"
               data-phone="{{ $botPhoneDigits }}"
               data-intent-url="{{ $pickerIntentUrl }}"
               data-confirm-url="{{ $pickerConfirmUrl ?? '' }}"
               data-picker-trace='@json($pickerTrace)'>
                <span class="cta-label">{{ $hasConfirm ? 'Confirmar y volver a WhatsApp' : 'Continuar compra por WhatsApp' }}</span>
            </a>
        </div>
    </div>
@endif

    <script>
        (() => {
            // Cuenta regresiva en palabras.
            const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;
            const el = document.querySelector('[data-countdown][data-draw-at]');
            if (!el) return;
            const render = () => {
                const diff = Math.max(new Date(el.dataset.drawAt).getTime() - Date.now(), 0);
                const d = Math.floor(diff / 86400000), h = Math.floor((diff % 86400000) / 3600000), m = Math.floor((diff % 3600000) / 60000);
                el.querySelector('[data-countdown-text]').textContent = diff === 0 ? 'unos instantes'
                    : d > 0 ? `${plural(d, 'día', 'días')} y ${plural(h, 'hora', 'horas')}` : `${plural(h, 'hora', 'horas')} y ${plural(m, 'minuto', 'minutos')}`;
            };
            render();
            setInterval(render, 30000);
        })();

        (() => {
            const grid = document.getElementById('numbers-grid');
            if (!grid) return;

            // Desde el bot, mínimo y máximo son la cantidad pedida en el chat; por la web se elige libremente.
            const minQuantity = Number(grid.dataset.min || '1');
            const maxQuantity = Number(grid.dataset.max || '1');
            const isFree = minQuantity !== maxQuantity;
            const price = Number(grid.dataset.price || '0');
            const money = (value) => `$${Math.round(value).toString().replace(/\B(?=(\d{3})+$)/g, '.')}`;
            const search = document.getElementById('number-search');
            const status = document.getElementById('selection-status');
            const preview = document.getElementById('selection-preview');
            const feedback = document.getElementById('selection-feedback');
            const numbersStatus = document.getElementById('numbers-status');
            const moreButton = document.getElementById('numbers-more');
            const link = document.getElementById('send-selection-link');
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const pickerTrace = JSON.parse(link?.dataset.pickerTrace || '{}');
            const defaultCtaHtml = link?.innerHTML || '';
            const feedUrl = grid.dataset.feedUrl || '';
            const renderedNumbers = new Set(Array.from(grid.querySelectorAll('.number-button')).map((button) => button.dataset.number || ''));
            const selected = new Set();
            let nextCursor = grid.dataset.nextCursor || '';
            let isSubmitting = false;
            let isLoadingNumbers = false;
            let searchTimer = null;
            let activeSearch = '';

            const setFeedback = (message = '', isError = false) => {
                feedback.textContent = message;
                feedback.classList.toggle('is-error', Boolean(message) && isError);
            };

            const setNumbersStatus = (message = '') => {
                numbersStatus.textContent = message;
            };

            const buildNumberButton = (item) => {
                const button = document.createElement('button');
                const isSelected = selected.has(item.number);

                button.type = 'button';
                button.className = `number-button${isSelected ? ' is-selected' : ''}`;
                button.dataset.number = item.number;
                button.dataset.status = item.status;
                button.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
                button.disabled = !item.selectable;
                button.innerHTML = `<span class="number-label">${item.number}</span><span class="number-state">${item.status_label}</span>`;

                return button;
            };

            const appendNumberButtons = (items, { reset = false } = {}) => {
                if (reset) {
                    grid.innerHTML = '';
                    renderedNumbers.clear();
                }

                items.forEach((item) => {
                    if (!item?.number || renderedNumbers.has(item.number)) {
                        return;
                    }

                    grid.appendChild(buildNumberButton(item));
                    renderedNumbers.add(item.number);
                });
            };

            const fetchNumbers = async ({ reset = false, searchTerm = activeSearch } = {}) => {
                if (!feedUrl || isLoadingNumbers) {
                    return;
                }

                if (!reset && nextCursor === '') {
                    return;
                }

                isLoadingNumbers = true;
                setNumbersStatus(reset ? 'Cargando números...' : 'Cargando más números...');

                try {
                    const params = new URLSearchParams({
                        per_page: '240',
                    });

                    if (!reset && nextCursor !== '') {
                        params.set('cursor', nextCursor);
                    }

                    if (searchTerm.trim() !== '') {
                        params.set('search', searchTerm.trim());
                    }

                    const response = await fetch(`${feedUrl}?${params.toString()}`, {
                        headers: {
                            'Accept': 'application/json',
                        },
                    });

                    const payload = await response.json();

                    if (!response.ok) {
                        throw new Error(payload.message || 'No pudimos cargar más números.');
                    }

                    appendNumberButtons(payload.items || [], { reset });
                    nextCursor = payload.next_cursor || '';
                    activeSearch = searchTerm;

                    if ((payload.items || []).length === 0) {
                        setNumbersStatus(searchTerm.trim() !== ''
                            ? 'No encontramos números para esa búsqueda.'
                            : 'No hay más números por cargar.');

                        return;
                    }

                    setNumbersStatus(nextCursor !== '' ? '' : 'Ya viste todos los números de esta consulta.');
                } catch (error) {
                    setNumbersStatus(error instanceof Error ? error.message : 'No pudimos cargar más números.');
                } finally {
                    isLoadingNumbers = false;
                    if (moreButton) moreButton.hidden = nextCursor === '';
                }
            };

            // La barra crece con la selección: el espacio inferior la acompaña para no tapar el final de la página.
            const bar = document.querySelector('.picker-bar');
            const pageBody = document.querySelector('.picker-page');
            if (bar && pageBody && 'ResizeObserver' in window) {
                new ResizeObserver(() => { pageBody.style.paddingBottom = `${bar.offsetHeight}px`; }).observe(bar);
            }

            const sync = () => {
                const selectedNumbers = Array.from(selected).sort();
                const count = selectedNumbers.length;
                const countText = `${count} ${count === 1 ? 'seleccionado' : 'seleccionados'}`;
                if (!isFree) {
                    status.textContent = `${countText} de ${maxQuantity}`;
                } else if (count === 0) {
                    status.textContent = `Máximo ${maxQuantity} por persona`;
                } else {
                    status.textContent = count < minQuantity
                        ? `${countText}, el mínimo es ${minQuantity}`
                        : `${countText}, total ${money(count * price)}`;
                }
                if (count > 0) {
                    preview.replaceChildren('Selección actual:', ...selectedNumbers.flatMap((number) => {
                        const item = document.createElement('strong');
                        item.textContent = number;
                        return [' ', item];
                    }));
                } else {
                    preview.textContent = grid.dataset.prompt;
                }

                const phone = link.dataset.phone || '';
                const confirmUrl = link.dataset.confirmUrl || '';
                const hasConfirm = confirmUrl !== '';
                const isReady = !isSubmitting && (hasConfirm || phone !== '') && count >= minQuantity && count <= maxQuantity;

                link.setAttribute('aria-disabled', isReady ? 'false' : 'true');
                if (isSubmitting) {
                    link.innerHTML = hasConfirm
                        ? '<svg class="cta-icon" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9" opacity=".25"/><path d="M21 12a9 9 0 0 0-9-9"/></svg><span class="cta-label">Reservando selección...</span>'
                        : '<svg class="cta-icon" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9" opacity=".25"/><path d="M21 12a9 9 0 0 0-9-9"/></svg><span class="cta-label">Preparando WhatsApp...</span>';
                } else {
                    link.innerHTML = defaultCtaHtml;
                }
                link.href = '#';
            };

            grid.addEventListener('click', (event) => {
                const button = event.target.closest('.number-button');

                if (!(button instanceof HTMLButtonElement)) {
                    return;
                }

                const number = button.dataset.number;
                const buttonStatus = button.dataset.status;

                if (!number || buttonStatus !== 'available') {
                    return;
                }

                if (selected.has(number)) {
                    selected.delete(number);
                    button.classList.remove('is-selected');
                    button.setAttribute('aria-pressed', 'false');
                    setFeedback('');
                    sync();

                    return;
                }

                if (selected.size >= maxQuantity) {
                    if (isFree) setFeedback(`El máximo por persona es ${maxQuantity}. Quita uno para cambiarlo.`, true);

                    return;
                }

                selected.add(number);
                button.classList.add('is-selected');
                button.setAttribute('aria-pressed', 'true');
                sync();
            });

            search?.addEventListener('input', (event) => {
                const term = String(event.target.value || '').trim();

                if (searchTimer) {
                    window.clearTimeout(searchTimer);
                }

                searchTimer = window.setTimeout(() => {
                    nextCursor = '';
                    activeSearch = term;
                    fetchNumbers({ reset: true, searchTerm: term });
                }, 220);
            });

            link.addEventListener('click', async (event) => {
                event.preventDefault();

                if (link.getAttribute('aria-disabled') === 'true') {
                    return;
                }

                const phone = link.dataset.phone || '';
                const intentUrl = link.dataset.intentUrl || '';
                const confirmUrl = link.dataset.confirmUrl || '';
                const hasConfirm = confirmUrl !== '';
                const selectedNumbers = Array.from(selected).sort();

                if (selectedNumbers.length < minQuantity || selectedNumbers.length > maxQuantity) {
                    return;
                }
                if (!hasConfirm && (phone === '' || intentUrl === '')) {
                    return;
                }

                isSubmitting = true;
                setFeedback('');
                sync();

                try {
                    if (hasConfirm) {
                        const response = await fetch(confirmUrl, {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': csrfToken,
                            },
                            body: JSON.stringify({
                                quantity: selectedNumbers.length,
                                selected_numbers: selectedNumbers,
                                trace: pickerTrace,
                            }),
                        });

                        const payload = await response.json();

                        if (response.ok && payload?.ok === true) {
                            const nextUrl = typeof payload?.redirect_url === 'string' && payload.redirect_url !== ''
                                ? payload.redirect_url
                                : null;
                            if (nextUrl !== null) {
                                link.innerHTML = hasConfirm
                                    ? '<svg class="cta-icon" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 6L9 17l-5-5" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="cta-label">Redirigiendo...</span>'
                                    : defaultCtaHtml;
                                link.setAttribute('aria-disabled', 'true');
                                isSubmitting = false;
                                try {
                                    window.location.assign(nextUrl);
                                } catch (_) {
                                    window.location.href = nextUrl;
                                }
                                return;
                            }
                            setFeedback(
                                payload?.message || '¡Listo! Tu reserva se creó exitosamente. Revisa tu WhatsApp para continuar con el pago.',
                                false
                            );
                            link.innerHTML = defaultCtaHtml;
                            link.setAttribute('aria-disabled', 'true');
                            isSubmitting = false;
                            return;
                        }

                        const fallbackLegacy = Boolean(payload?.fallback_legacy ?? false);
                        const fallbackMessage = payload?.message
                            || 'No pudimos confirmar tu selección. Intenta nuevamente.';

                        if (fallbackLegacy && phone !== '' && intentUrl !== '') {
                            const intentResp = await fetch(intentUrl, {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-CSRF-TOKEN': csrfToken,
                                },
                                body: JSON.stringify({
                                    quantity: selectedNumbers.length,
                                    selected_numbers: selectedNumbers,
                                    trace: pickerTrace,
                                }),
                            });
                            const intentPayload = await intentResp.json();
                            if (!intentResp.ok) {
                                throw new Error(intentPayload.message || fallbackMessage);
                            }
                            const whatsappMessage = encodeURIComponent(
                                intentPayload.whatsapp_message || `PICKER ${intentPayload.token}`
                            );
                            window.location.href = `https://wa.me/${phone}?text=${whatsappMessage}`;
                            return;
                        }

                        throw new Error(fallbackMessage);
                    }

                    const response = await fetch(intentUrl, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: JSON.stringify({
                            quantity: selectedNumbers.length,
                            selected_numbers: selectedNumbers,
                            trace: pickerTrace,
                        }),
                    });

                    const payload = await response.json();

                    if (!response.ok) {
                        throw new Error(payload.message || 'No pudimos preparar tu selección. Intenta nuevamente.');
                    }

                    const whatsappMessage = encodeURIComponent(payload.whatsapp_message || `PICKER ${payload.token}`);
                    window.location.href = `https://wa.me/${phone}?text=${whatsappMessage}`;
                } catch (error) {
                    setFeedback(error instanceof Error ? error.message : 'No pudimos procesar tu selección. Intenta nuevamente.', true);
                } finally {
                    isSubmitting = false;
                    sync();
                }
            });

            moreButton?.addEventListener('click', () => fetchNumbers({ searchTerm: activeSearch }));
            sync();

            // Número que llega desde la portada (?pick=0042): se aparta si sigue libre.
            const picks = (new URLSearchParams(window.location.search).get('pick') || '')
                .split(',').map((v) => v.replace(/\D+/g, '')).filter(Boolean).slice(0, maxQuantity);
            if (picks.length > 0 && feedUrl) {
                (async () => {
                    for (const pick of picks) {
                        try {
                            const response = await fetch(`${feedUrl}?${new URLSearchParams({ search: pick, per_page: '24' })}`, { headers: { Accept: 'application/json' } });
                            const payload = await response.json();
                            const digits = String((payload.items || [])[0]?.number || '').length || pick.length;
                            const target = (payload.items || []).find((item) => item.number === pick.padStart(digits, '0'));
                            if (!target) continue;
                            if (!renderedNumbers.has(target.number)) {
                                grid.prepend(buildNumberButton(target));
                                renderedNumbers.add(target.number);
                            }
                            if (target.selectable && selected.size < maxQuantity) {
                                selected.add(target.number);
                                const button = grid.querySelector(`[data-number="${target.number}"]`);
                                button?.classList.add('is-selected');
                                button?.setAttribute('aria-pressed', 'true');
                                setFeedback(`Apartamos el ${target.number} en tu selección.`);
                            } else if (!target.selectable) {
                                setFeedback(`El ${target.number} ya no está libre. Elige otro.`, true);
                            }
                        } catch (_) { /* sin conexión: el cliente elige a mano */ }
                    }
                    sync();
                })();
            }
        })();
    </script>
</body>
</html>
