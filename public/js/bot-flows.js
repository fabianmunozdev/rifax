/* Editor de flujos del bot. Todo el texto entra con textContent: nada escrito aquí se interpreta como HTML. */
(() => {
    'use strict';

    const $ = (id) => document.getElementById(id);
    const payload = JSON.parse($('payload').textContent);
    const editable = payload.urls !== null;
    const clone = (value) => JSON.parse(JSON.stringify(value));
    const uid = (prefix) => `${prefix}-${Date.now().toString(36)}${Math.random().toString(36).slice(2, 7)}`;
    const MEDIA = { image: '📷 Foto', audio: '🎤 Nota de voz', document: '📄 Archivo del boleto' };
    const WHO = { bot: 'Bot', client: 'Cliente', note: 'Nota' };

    // El servidor guarda los textos vacíos como null.
    const normalize = (flows) => flows.map((flow) => ({
        id: flow.id, title: flow.title ?? '', summary: flow.summary ?? '',
        steps: flow.steps.map((step) => ({
            id: step.id, from: step.from, text: step.text ?? '', media: step.media ?? null,
            buttons: (step.buttons ?? []).map((b) => ({ title: b.title ?? '', to: b.to ?? null })),
            paths: (step.paths ?? []).map((p) => ({ when: p.when ?? '', to: p.to ?? null })),
            comments: (step.comments ?? []).map((c) => ({ text: c.text, by: c.by ?? '', at: c.at ?? '' })),
        })),
    }));

    const base = normalize(payload.base);
    let flows = normalize(payload.flows);
    let version = payload.version;
    let current = flows.some((f) => f.id === location.hash.slice(1)) ? location.hash.slice(1) : flows[0].id;
    let editing = null;
    let adding = null;
    let editingHead = false;
    const history = [];

    const baseSteps = new Map();
    base.forEach((flow) => flow.steps.forEach((step, index) => baseSteps.set(step.id, { flow, step, index })));
    const baseFlows = new Map(base.map((flow) => [flow.id, flow]));
    const flowById = (id) => flows.find((flow) => flow.id === id);
    const active = () => flowById(current) ?? flows[0];

    function h(tag, props = {}, ...children) {
        const node = document.createElement(tag);
        for (const [key, value] of Object.entries(props)) {
            if (value === null || value === undefined || value === false) continue;
            if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
            else if (key === 'class') node.className = value;
            else if (key === 'value') node.value = value;
            else if (key === 'disabled') node.disabled = true;
            else node.setAttribute(key, value === true ? '' : value);
        }
        node.append(...children.flat(Infinity).filter((child) => child !== null && child !== undefined && child !== false));
        return node;
    }

    /** *texto* se ve en negrita, como en WhatsApp. */
    const formatted = (text) => text.split(/(\*[^*\n]+\*)/).map((part) => (/^\*[^*\n]+\*$/.test(part) ? h('strong', {}, part.slice(1, -1)) : part));

    /* ---------- Comparación con el flujo actual del bot ---------- */

    const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

    // Mensajes que cambiaron de lugar: los que quedan fuera de la secuencia más larga en orden original.
    function reordered(items, position) {
        const known = items.filter((id) => position.has(id));
        const best = [];
        known.forEach((id, i) => {
            best[i] = { length: 1, previous: -1 };
            for (let j = 0; j < i; j++) {
                if (position.get(known[j]) < position.get(id) && best[j].length + 1 > best[i].length) best[i] = { length: best[j].length + 1, previous: j };
            }
        });
        const keep = new Set();
        let at = best.reduce((top, item, i) => (top < 0 || item.length > best[top].length ? i : top), -1);
        while (at >= 0) { keep.add(known[at]); at = best[at].previous; }
        return new Set(known.filter((id) => !keep.has(id)));
    }

    function diff() {
        const steps = new Map();
        const list = [];
        const flowOrder = reordered(flows.map((f) => f.id), new Map(base.map((f, i) => [f.id, i])));
        const present = new Set();

        for (const flow of flows) {
            const original = baseFlows.get(flow.id);
            const entries = [];
            if (!original) entries.push({ label: 'Flujo nuevo', flow });
            else {
                if (original.title !== flow.title || original.summary !== flow.summary) entries.push({ label: 'Cambió el título o la descripción', flow });
                if (flowOrder.has(flow.id)) entries.push({ label: 'Cambió de lugar en la lista', flow });
            }
            const moved = reordered(
                flow.steps.map((s) => s.id).filter((id) => baseSteps.get(id)?.flow.id === flow.id),
                new Map((original?.steps ?? []).map((s, i) => [s.id, i])),
            );
            for (const step of flow.steps) {
                present.add(step.id);
                const origin = baseSteps.get(step.id);
                const tags = [];
                if (!origin) tags.push('Nuevo');
                else {
                    if (origin.step.text !== step.text || origin.step.from !== step.from || origin.step.media !== step.media) tags.push('Texto cambiado');
                    if (!same(origin.step.buttons, step.buttons)) tags.push('Botones cambiados');
                    if (!same(origin.step.paths, step.paths)) tags.push('Cambió lo que sigue');
                    if (origin.flow.id !== flow.id) tags.push(`Viene de ${origin.flow.title}`);
                    else if (moved.has(step.id)) tags.push('Cambió de lugar');
                }
                steps.set(step.id, tags);
                if (step.comments.length) entries.push({ label: step.comments.length === 1 ? 'Comentario' : `${step.comments.length} comentarios`, text: step.comments.at(-1).text, flow, step });
                if (tags.length) entries.push({ label: tags.join(', '), text: step.text || MEDIA[step.media] || '', flow, step });
            }
            for (const step of original?.steps ?? []) {
                if (!flows.some((f) => f.steps.some((s) => s.id === step.id))) entries.push({ label: 'Quitado', text: step.text, flow, removed: step });
            }
            if (entries.length) list.push({ title: flow.title || 'Flujo sin nombre', id: flow.id, entries });
        }
        for (const flow of base) {
            if (!flowById(flow.id)) list.push({ title: flow.title, id: null, entries: [{ label: 'Flujo quitado', removedFlow: flow }] });
        }
        return { steps, list, total: list.reduce((sum, group) => sum + group.entries.length, 0) };
    }

    /* ---------- Guardado ---------- */

    let saveTimer = null;
    let saving = false;
    let dirty = false;
    let blocked = false;

    function setState(text) { if (editable && $('save-state')) $('save-state').textContent = text; }

    function remember() {
        history.push(JSON.stringify(flows));
        if (history.length > 80) history.shift();
        $('undo').disabled = false;
    }

    function changed() {
        dirty = true;
        setState('Guardando…');
        clearTimeout(saveTimer);
        saveTimer = setTimeout(save, 900);
    }

    async function post(url, body) {
        return fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body) });
    }

    function fail(message, action, run) {
        const alert = $('alert');
        alert.replaceChildren(h('span', {}, message), h('button', { type: 'button', class: 'btn btn-plain', onclick: run }, action));
        alert.hidden = false;
    }

    async function save() {
        clearTimeout(saveTimer);
        if (!dirty || blocked) return !blocked;
        if (saving) { saveTimer = setTimeout(save, 400); return false; }
        saving = true;
        dirty = false;
        try {
            const response = await post(payload.urls.save, { version, flows });
            if (response.status === 409) {
                blocked = true;
                dirty = true;
                setState('Sin guardar');
                fail('Otra persona guardó cambios en esta página. Copia lo último que escribiste y carga la versión nueva.', 'Cargar versión nueva', () => { dirty = false; location.reload(); });
                return false;
            }
            if (response.status === 403) {
                blocked = true;
                dirty = true;
                setState('Sin guardar');
                fail('Este enlace venció. Pide uno nuevo para seguir editando.', 'Cerrar', () => { $('alert').hidden = true; });
                return false;
            }
            if (response.status === 422) {
                dirty = true;
                setState('Sin guardar');
                fail('Un texto es demasiado largo o hay demasiados mensajes en un flujo. Corrígelo para guardar.', 'Intentar de nuevo', save);
                return false;
            }
            if (!response.ok) throw new Error(String(response.status));
            version = (await response.json()).version;
            $('alert').hidden = true;
            setState(dirty ? 'Guardando…' : 'Guardado');
            return !dirty;
        } catch {
            dirty = true;
            setState('Sin conexión, reintentando…');
            saveTimer = setTimeout(save, 5000);
            return false;
        } finally {
            saving = false;
        }
    }

    async function saveNow() {
        for (let i = 0; i < 25 && (dirty || saving); i++) {
            if (!saving) await save();
            if (blocked) return false;
            if (dirty || saving) await new Promise((resolve) => setTimeout(resolve, 200));
        }
        return !dirty;
    }

    /** Aplica un cambio, lo guarda y vuelve a dibujar. */
    function commit(change) { keepComment(); remember(); change(); changed(); render(); }

    /* ---------- Acciones ---------- */

    const blankStep = (from) => ({ id: uid('m'), from, text: '', media: null, buttons: [], paths: [], comments: [] });

    function locate(id) {
        for (const flow of flows) {
            const index = flow.steps.findIndex((step) => step.id === id);
            if (index >= 0) return { flow, index, step: flow.steps[index] };
        }
        return null;
    }

    /** Un comentario a medio escribir se guarda solo al salir del mensaje. */
    function keepComment() {
        const text = $('edit-comment')?.value.trim();
        const step = editing && locate(editing)?.step;
        if (!text || !step) return;
        $('edit-comment').value = '';
        remember();
        step.comments.push({ text, by: localStorage.getItem('bot-flows-name') ?? '', at: new Date().toISOString() });
        changed();
    }

    function open(flowId, stepId = null, edit = false) {
        if (!flowById(flowId)) return;
        keepComment();
        current = flowId;
        editing = edit && editable ? stepId : null;
        adding = null;
        editingHead = false;
        globalThis.history.replaceState(null, '', `#${flowId}`);
        $('changes').classList.remove('open');
        render();
        if (stepId) document.querySelector(`[data-step="${stepId}"]`)?.scrollIntoView({ block: 'center' });
        else $('chat-body').scrollTop = 0;
    }

    function addStep(index, from) {
        const step = blankStep(from);
        commit(() => active().steps.splice(index, 0, step));
        edit(step.id);
    }

    function edit(id) {
        keepComment();
        editing = id;
        adding = null;
        render();
        const area = document.querySelector('.editor textarea');
        area?.focus({ preventScroll: true });
        area?.closest('.row').scrollIntoView({ block: 'nearest' });
    }

    function removeStep(id) { commit(() => { const at = locate(id); at.flow.steps.splice(at.index, 1); editing = null; }); }

    /** Lugar original de un mensaje: después del anterior más cercano que siga en el flujo. */
    function homeIndex(flow, id) {
        const original = baseSteps.get(id);
        for (let i = original.index - 1; i >= 0; i--) {
            const at = flow.steps.findIndex((step) => step.id === original.flow.steps[i].id);
            if (at >= 0) return at + 1;
        }
        return 0;
    }

    function restoreStep(flow, step) {
        commit(() => flow.steps.splice(homeIndex(flow, step.id), 0, clone(step)));
        open(flow.id, step.id);
    }

    function revertStep(id) {
        commit(() => {
            const at = locate(id);
            const original = baseSteps.get(id);
            const copy = { ...clone(original.step), comments: at.step.comments };
            at.flow.steps.splice(at.index, 1);
            const home = flowById(original.flow.id) ?? at.flow;
            home.steps.splice(home.id === original.flow.id ? homeIndex(home, id) : home.steps.length, 0, copy);
            current = home.id;
            editing = null;
        });
    }

    /* ---------- Dibujo ---------- */

    function render() {
        const changes = diff();
        renderFlows(changes);
        renderHead();
        renderChat(changes);
        renderChanges(changes);
        document.querySelectorAll('[data-count]').forEach((node) => { node.textContent = changes.total; });
        if (editable) $('undo').disabled = history.length === 0;
    }

    function refreshChanges() {
        const changes = diff();
        renderFlows(changes);
        renderChanges(changes);
        document.querySelectorAll('[data-count]').forEach((node) => { node.textContent = changes.total; });
    }

    function renderFlows(changes) {
        const counts = new Map(changes.list.map((group) => [group.id, group.entries.length]));
        $('flow-list').replaceChildren(...flows.map((flow) => h('button', {
            type: 'button', class: 'flow', 'data-flow': flow.id, 'aria-current': flow.id === active().id ? 'true' : 'false', onclick: () => open(flow.id),
        },
        h('span', { class: 'flow-text' }, h('b', {}, flow.title || 'Flujo sin nombre'), h('small', {}, flow.summary)),
        counts.has(flow.id) && h('span', { class: 'count', title: 'Cambios en este flujo' }, String(counts.get(flow.id))))));
        $('flow-select').replaceChildren(...flows.map((flow) => h('option', { value: flow.id }, `${flow.title || 'Flujo sin nombre'}${counts.has(flow.id) ? ` (${counts.get(flow.id)})` : ''}`)));
        $('flow-select').value = active().id;
    }

    function renderHead() {
        const flow = active();
        if (editingHead) {
            let touched = false;
            const field = (key, label, max) => h('input', {
                value: flow[key], maxlength: max, 'aria-label': label, placeholder: label,
                oninput: (event) => { if (!touched) { remember(); touched = true; } flow[key] = event.target.value; changed(); refreshChanges(); },
            });
            $('chat-head').replaceChildren(h('div', { class: 'head-row' },
                h('div', { class: 'head-fields' }, field('title', 'Nombre del flujo', 120), field('summary', 'Cuándo pasa esto', 300)),
                h('button', { type: 'button', class: 'btn btn-plain', onclick: () => { editingHead = false; render(); } }, 'Listo')));
            return;
        }
        $('chat-head').replaceChildren(h('div', { class: 'head-row' },
            h('div', {}, h('h2', {}, flow.title || 'Flujo sin nombre'), h('p', {}, flow.summary)),
            editable && h('div', { class: 'head-actions' },
                h('button', { type: 'button', class: 'btn btn-plain', onclick: () => { editingHead = true; render(); document.querySelector('.head-fields input').focus(); } }, 'Renombrar'),
                h('button', {
                    type: 'button', class: 'btn btn-plain', disabled: flows.length === 1,
                    onclick: () => { commit(() => { flows = flows.filter((item) => item.id !== flow.id); current = flows[0].id; }); },
                }, 'Quitar flujo'))));
    }

    function renderChat(changes) {
        const flow = active();
        const body = $('chat-body');
        const scroll = body.scrollTop;
        const list = h('div', { class: 'messages' });
        flow.steps.forEach((step, index) => list.append(renderRow(step, index, changes.steps.get(step.id) ?? [])));
        body.replaceChildren(
            ...[editable && h('p', { class: 'hint' }, 'Toca un mensaje para cambiarlo o comentarlo. Arrástralo desde los puntos para moverlo.'),
                editable && addControl(0, 'start'), list].filter(Boolean),
        );
        body.scrollTop = scroll;
        if (editable) {
            Sortable.create(list, {
                handle: '.grip', draggable: '.row', animation: 150, forceFallback: true, fallbackTolerance: 4, scroll: body, scrollSensitivity: 70, bubbleScroll: true,
                onEnd: (event) => {
                    if (event.oldDraggableIndex === event.newDraggableIndex) return;
                    commit(() => flow.steps.splice(event.newDraggableIndex, 0, flow.steps.splice(event.oldDraggableIndex, 1)[0]));
                },
            });
        }
    }

    function addControl(index, key) {
        const isOpen = adding === key;
        return h('div', { class: `add${isOpen ? ' open' : ''}` }, ...(isOpen
            ? [['bot', 'Mensaje del bot'], ['client', 'Respuesta del cliente'], ['note', 'Nota']].map(([from, label]) => h('button', { type: 'button', onclick: () => { adding = null; addStep(index, from); } }, label))
            : [h('button', { type: 'button', onclick: () => { adding = key; render(); } }, '+ Agregar mensaje')]));
    }

    function goButton(target, className, ...content) {
        const flow = target ? flowById(target) : null;
        return h('button', { type: 'button', class: className, disabled: !flow || flow.id === active().id, title: flow && flow.id !== active().id ? `Ver ${flow.title}` : null, onclick: () => open(target) }, ...content);
    }

    function renderRow(step, index, tags) {
        const row = h('div', { class: `row ${step.from}${tags.length ? ' is-changed' : ''}`, 'data-step': step.id });
        if (editing === step.id) {
            row.append(renderEditor(step));
        } else {
            const content = [step.media && h('span', { class: 'media' }, MEDIA[step.media]), step.text ? formatted(step.text) : (step.media ? '' : 'Mensaje vacío')];
            const bubble = editable
                ? h('button', { type: 'button', class: 'bubble', 'aria-label': `${WHO[step.from]}: ${step.text}. Editar`, onclick: () => edit(step.id) }, ...content)
                : h('div', { class: 'bubble' }, ...content);
            const original = baseSteps.get(step.id)?.step;
            row.append(h('div', { class: 'line' },
                editable && h('button', {
                    type: 'button', class: 'grip', 'aria-label': 'Mover mensaje. Usa las flechas arriba y abajo', title: 'Arrastra para mover',
                    onkeydown: (event) => {
                        const to = index + ({ ArrowUp: -1, ArrowDown: 1 }[event.key] ?? 0);
                        if (to === index || to < 0 || to >= active().steps.length) return;
                        event.preventDefault();
                        commit(() => active().steps.splice(to, 0, active().steps.splice(index, 1)[0]));
                        document.querySelector(`[data-step="${step.id}"] .grip`)?.focus();
                    },
                }, '⠿'),
                h('div', { class: 'stack' },
                    bubble,
                    step.buttons.length > 0 && h('div', { class: 'wa-buttons' }, step.buttons.map((button) => goButton(button.to, 'wa-button', button.title || 'Botón sin texto'))),
                    step.paths.length > 0 && h('div', { class: 'paths' }, step.paths.map((path) => goButton(path.to, 'path', h('b', {}, path.when), path.to && path.to !== active().id && flowById(path.to) ? `: ${flowById(path.to).title}` : ''))),
                    tags.length > 0 && h('div', { class: 'tags' }, tags.map((tag) => h('span', {}, tag))),
                    original && original.text !== step.text && h('details', { class: 'before' }, h('summary', {}, 'Ver texto actual del bot'), h('pre', {}, original.text)),
                    step.comments.map((comment) => h('div', { class: 'comment' }, comment.by && h('small', {}, comment.by), comment.text)))));
        }
        if (editable) row.append(addControl(index + 1, step.id));
        return row;
    }

    function targetSelect(value, onchange, label) {
        return h('select', { 'aria-label': label, onchange: (event) => onchange(event.target.value || null), value: null },
            h('option', { value: '' }, 'Sigue en este chat'),
            flows.map((flow) => { const option = h('option', { value: flow.id }, `Va a: ${flow.title || 'Flujo sin nombre'}`); option.selected = flow.id === value; return option; }));
    }

    function renderEditor(step) {
        let touched = false;
        // Escribir no redibuja (se perdería el cursor); solo guarda y actualiza la lista de cambios.
        const type = (apply) => (event) => {
            if (!touched) { remember(); touched = true; }
            apply(event.target.value);
            changed();
            refreshChanges();
        };
        const grow = (area) => { area.style.height = 'auto'; area.style.height = `${area.scrollHeight + 2}px`; };
        const area = h('textarea', { id: 'edit-text', maxlength: 4096, value: step.text, oninput: (event) => { type((value) => { step.text = value; })(event); grow(event.target); } });
        requestAnimationFrame(() => grow(area));

        const comment = h('textarea', { id: 'edit-comment', maxlength: 2000, rows: 2, placeholder: 'Explica qué quieres cambiar o pregunta algo' });
        const addComment = () => {
            if (!comment.value.trim()) { comment.focus(); return; }
            keepComment();
            render();
        };
        const close = () => { keepComment(); editing = null; render(); };
        const pairs = (items, key, label, max, hint) => items.map((item, i) => h('div', { class: 'pair' },
            h('input', { value: item[key], maxlength: max, placeholder: hint, 'aria-label': `${label} ${i + 1}`, oninput: type((value) => { item[key] = value; }) }),
            targetSelect(item.to, (to) => commit(() => { item.to = to; }), `A dónde lleva ${label.toLowerCase()} ${i + 1}`),
            h('button', { type: 'button', class: 'icon-btn', 'aria-label': `Quitar ${label.toLowerCase()} ${i + 1}`, onclick: () => commit(() => items.splice(i, 1)) }, '✕')));
        const original = baseSteps.get(step.id);

        return h('div', { class: 'editor', onkeydown: (event) => { if (event.key === 'Escape') close(); } },
            h('div', { class: 'seg', role: 'group', 'aria-label': 'Quién escribe' }, Object.entries(WHO).map(([from, label]) => h('button', {
                type: 'button', 'aria-pressed': String(step.from === from), onclick: () => { if (step.from !== from) commit(() => { step.from = from; if (from === 'client') step.buttons = []; }); },
            }, label))),
            h('label', { for: 'edit-text' }, 'Texto'), area,
            step.from === 'bot' && [
                h('span', { class: 'label' }, 'Botones'),
                pairs(step.buttons, 'title', 'Botón', 20, 'Texto del botón'),
                step.buttons.length < 3
                    ? h('button', { type: 'button', class: 'link-btn', onclick: () => commit(() => step.buttons.push({ title: '', to: null })) }, 'Agregar botón')
                    : h('p', { class: 'help' }, 'WhatsApp permite máximo 3 botones, de 20 letras cada uno.'),
            ],
            step.from !== 'client' && [
                h('span', { class: 'label' }, 'Qué pasa según la respuesta'),
                pairs(step.paths, 'when', 'Respuesta', 120, 'Si responde…'),
                step.paths.length < 12 && h('button', { type: 'button', class: 'link-btn', onclick: () => commit(() => step.paths.push({ when: '', to: null })) }, 'Agregar respuesta posible'),
            ],
            h('label', { for: 'edit-comment' }, 'Comentarios'),
            step.comments.map((item, i) => h('div', { class: 'comment' }, h('small', {}, item.by || 'Comentario', h('button', { type: 'button', onclick: () => commit(() => step.comments.splice(i, 1)) }, 'Borrar')), item.text)),
            comment,
            h('button', { type: 'button', class: 'link-btn', onclick: addComment }, 'Agregar comentario'),
            h('label', { for: 'edit-flow' }, 'Está en el flujo'),
            (() => {
                const select = h('select', { id: 'edit-flow', onchange: (event) => {
                    const target = event.target.value;
                    commit(() => { const at = locate(step.id); at.flow.steps.splice(at.index, 1); flowById(target).steps.push(step); });
                    open(target, step.id, true);
                } }, flows.map((flow) => h('option', { value: flow.id }, flow.title || 'Flujo sin nombre')));
                select.value = active().id;
                return select;
            })(),
            h('div', { class: 'editor-foot' },
                h('button', { type: 'button', class: 'link-btn', onclick: () => commit(() => { const at = locate(step.id); const copy = { ...clone(step), id: uid('m'), comments: [] }; at.flow.steps.splice(at.index + 1, 0, copy); editing = copy.id; }) }, 'Duplicar'),
                original && h('button', { type: 'button', class: 'link-btn', onclick: () => revertStep(step.id) }, 'Volver al original'),
                h('button', { type: 'button', class: 'link-btn danger', onclick: () => removeStep(step.id) }, 'Quitar'),
                h('button', { type: 'button', class: 'btn', onclick: close }, 'Listo')));
    }

    function renderChanges(changes) {
        const short = (text) => (text.length > 90 ? `${text.slice(0, 90)}…` : text);
        $('changes-list').replaceChildren(...(changes.total === 0
            ? [h('p', { class: 'empty' }, editable ? 'Aún no hay cambios. Lo que edites, muevas o comentes aparece aquí.' : 'Esta propuesta no tiene cambios en los mensajes.')]
            : changes.list.flatMap((group) => [h('h3', {}, group.title), ...group.entries.map((entry) => h('div', { class: 'change' },
                h('button', { type: 'button', disabled: !entry.flow, onclick: () => entry.flow && open(entry.flow.id, entry.step?.id) }, h('b', {}, entry.label), entry.text ? `: ${short(entry.text)}` : ''),
                editable && entry.removed && h('button', { type: 'button', class: 'link-btn', onclick: () => restoreStep(entry.flow, entry.removed) }, 'Recuperar'),
                editable && entry.removedFlow && h('button', { type: 'button', class: 'link-btn', onclick: () => {
                    const here = new Set(flows.flatMap((f) => f.steps.map((s) => s.id)));
                    const copy = clone(entry.removedFlow);
                    copy.steps = copy.steps.filter((s) => !here.has(s.id));
                    commit(() => flows.splice(Math.min(base.findIndex((f) => f.id === copy.id), flows.length), 0, copy));
                    open(copy.id);
                } }, 'Recuperar')))])));
    }

    /* ---------- Arranque ---------- */

    $('flow-select').addEventListener('change', (event) => open(event.target.value));
    $('open-changes').addEventListener('click', () => $('changes').classList.add('open'));
    $('close-changes').addEventListener('click', () => $('changes').classList.remove('open'));

    if (editable) {
        const undo = () => {
            if (!history.length) return;
            flows = JSON.parse(history.pop());
            if (!flowById(current)) current = flows[0].id;
            if (editing && !locate(editing)) editing = null;
            changed();
            render();
        };
        $('undo').addEventListener('click', undo);
        document.addEventListener('keydown', (event) => {
            if ((event.metaKey || event.ctrlKey) && !event.shiftKey && event.key.toLowerCase() === 'z' && !event.target.closest('input, textarea')) { event.preventDefault(); undo(); }
        });
        $('add-flow').addEventListener('click', () => {
            const flow = { id: uid('f'), title: 'Flujo nuevo', summary: '', steps: [] };
            commit(() => flows.push(flow));
            open(flow.id);
            editingHead = true;
            render();
            document.querySelector('.head-fields input').select();
        });
        Sortable.create($('flow-list'), {
            draggable: '.flow', animation: 150, forceFallback: true, fallbackTolerance: 6, delay: 150, delayOnTouchOnly: true,
            onEnd: (event) => {
                if (event.oldDraggableIndex === event.newDraggableIndex) return;
                commit(() => flows.splice(event.newDraggableIndex, 0, flows.splice(event.oldDraggableIndex, 1)[0]));
            },
        });
        window.addEventListener('beforeunload', (event) => { if (dirty || saving) event.preventDefault(); });

        const dialog = $('submit-dialog');
        $('open-submit').addEventListener('click', () => {
            keepComment();
            render();
            const total = diff().total;
            $('submit-summary').textContent = total === 0 ? 'Todavía no hay cambios. Puedes enviar solo un mensaje.' : total === 1 ? 'Vas a enviar 1 cambio.' : `Vas a enviar ${total} cambios.`;
            $('author').value = localStorage.getItem('bot-flows-name') ?? '';
            dialog.showModal();
        });
        dialog.querySelector('[data-close]').addEventListener('click', () => dialog.close());
        $('submit-form').addEventListener('submit', async (event) => {
            event.preventDefault();
            const button = event.submitter ?? dialog.querySelector('[type=submit]');
            const author = $('author').value.trim();
            if (!author) return;
            localStorage.setItem('bot-flows-name', author);
            button.disabled = true;
            let sent = false;
            try {
                sent = (await saveNow()) && (await post(payload.urls.submit, { version, author, note: $('note').value })).ok;
            } catch { sent = false; }
            button.disabled = false;
            dialog.close();
            if (sent) {
                $('note').value = '';
                fail('Propuesta enviada. Puedes seguir editando y enviar otra cuando quieras.', 'Entendido', () => { $('alert').hidden = true; });
            } else if (!blocked) {
                fail('No se pudo enviar la propuesta. Revisa tu conexión.', 'Intentar de nuevo', () => { $('alert').hidden = true; dialog.showModal(); });
            }
        });
        $('reset').addEventListener('click', async () => {
            if (!confirm('Se borran los cambios que no hayas enviado y vuelven los textos actuales del bot. Las propuestas enviadas se conservan.')) return;
            if (!(await saveNow())) return;
            const response = await post(payload.urls.reset, { version }).catch(() => null);
            if (response?.ok) location.reload();
            else fail('No se pudo empezar de nuevo. Vuelve a cargar la página.', 'Cargar de nuevo', () => location.reload());
        });
    }

    render();
})();
