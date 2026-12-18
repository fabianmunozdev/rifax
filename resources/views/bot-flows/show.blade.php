<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>Flujos del bot | Mega Elite</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:ital,wght@1,800&family=Barlow:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/bot-flows.css') }}?v={{ @filemtime(public_path('css/bot-flows.css')) }}">
</head>
<body>
<header class="top">
    <div class="top-title">
        <strong>Mega Elite</strong>
        <h1>Flujos del bot</h1>
    </div>
    @if ($payload['urls'])
        <p class="top-state" id="save-state" role="status"></p>
        <div class="top-actions">
            <button type="button" class="btn btn-dark" id="undo" disabled>Deshacer</button>
            <button type="button" class="btn btn-dark only-narrow" id="open-changes">Cambios <span data-count>0</span></button>
            <button type="button" class="btn btn-brand" id="open-submit">Enviar propuesta</button>
        </div>
    @else
        <p class="top-state">{{ $board->author_name }}, {{ $board->submitted_at?->timezone(config('app.timezone'))->format('d/m/Y g:i a') }}</p>
        <div class="top-actions">
            <button type="button" class="btn btn-dark only-narrow" id="open-changes">Cambios <span data-count>0</span></button>
            <a class="btn btn-dark" href="{{ \App\Filament\Pages\BotFlows::getUrl() }}">Volver al panel</a>
        </div>
    @endif
</header>

<div id="alert" class="alert" role="alert" hidden></div>

<main class="layout">
    <nav class="flows" aria-label="Flujos">
        <label class="flow-select only-narrow">Flujo
            <select id="flow-select"></select>
        </label>
        <div id="flow-list" class="flow-list"></div>
        <button type="button" class="btn btn-plain" id="add-flow" @if (! $payload['urls']) hidden @endif>Nuevo flujo</button>
    </nav>

    <section class="chat" aria-label="Conversación">
        <div id="chat-head" class="chat-head"></div>
        <div id="chat-body" class="chat-body"></div>
    </section>

    <aside class="changes" id="changes" aria-label="Cambios propuestos">
        <div class="changes-head">
            <h2>Cambios propuestos</h2>
            <button type="button" class="icon-btn only-narrow" id="close-changes" aria-label="Cerrar">✕</button>
        </div>
        @if (! $payload['urls'] && filled($board->note))
            <p class="changes-note">{{ $board->note }}</p>
        @endif
        <div id="changes-list"></div>
        @if ($payload['urls'])
            <button type="button" class="btn btn-plain" id="reset">Empezar de nuevo con los textos actuales</button>
        @endif
    </aside>
</main>

@if ($payload['urls'])
    <dialog id="submit-dialog">
        <form method="dialog" id="submit-form">
            <h2>Enviar propuesta</h2>
            <p id="submit-summary"></p>
            <label>Tu nombre<input type="text" id="author" maxlength="120" required autocomplete="name"></label>
            <label>Algo más que debamos saber (opcional)<textarea id="note" rows="4" maxlength="4000"></textarea></label>
            <p class="dialog-hint">Nada cambia en el bot todavía. Revisamos la propuesta y te confirmamos antes de aplicarla.</p>
            <div class="dialog-actions">
                <button type="button" class="btn btn-plain" data-close>Cancelar</button>
                <button type="submit" class="btn btn-brand">Enviar propuesta</button>
            </div>
        </form>
    </dialog>
@endif

<script type="application/json" id="payload">@json($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)</script>
<script src="{{ asset('js/sortable.min.js') }}"></script>
<script src="{{ asset('js/bot-flows.js') }}?v={{ @filemtime(public_path('js/bot-flows.js')) }}"></script>
</body>
</html>
