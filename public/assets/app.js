/* Chat de atencion - interfaz de operadores (JS puro, sin dependencias ni build).
   Todo el contenido dinamico se inserta con textContent/createElement: no se usa innerHTML (anti-XSS). */
(() => {
  'use strict';

  const cfg = JSON.parse(document.querySelector('meta[name="chat-config"]').content);
  const S = {
    me: cfg.user, csrf: cfg.csrf,
    filter: 'all', q: '', operator: '', department: '', tag: '',
    convs: [], next: null, counts: {}, listLoading: false,
    operators: [], departments: [], tags: [], quick: [], integrations: [], grConf: {},
    wa: { state: 'unknown', error: null },
    cur: null, msgs: [], notes: [], hasMore: false, lastMsgId: 0, lastNoteId: 0, since: '',
    mode: 'reply', replyTo: null, file: null, sending: false, drafts: new Map(),
    infoOpen: true, loadingOlder: false,
  };
  const isSup = () => S.me.role === 'admin' || S.me.role === 'supervisor';
  const isAdmin = () => S.me.role === 'admin';
  const $ = {}; // referencias a nodos

  // ------------------------------------------------------------------ utilidades
  function h(tag, props, ...kids) {
    const el = document.createElement(tag);
    for (const [k, v] of Object.entries(props || {})) {
      if (v === undefined || v === null || v === false) continue;
      if (k === 'class') el.className = v;
      else if (k === 'text') el.textContent = v;
      else if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
      else if (k === 'dataset') Object.assign(el.dataset, v);
      else if (k === 'style') el.style.cssText = v; // CSSOM: permitido por la CSP (el atributo style en linea no)
      else if (k === 'value') el.value = v;
      else if (k === 'checked' || k === 'disabled' || k === 'selected' || k === 'hidden') el[k] = !!v;
      else el.setAttribute(k, v === true ? '' : v);
    }
    for (const kid of kids.flat()) if (kid !== null && kid !== undefined && kid !== false) el.append(kid.nodeType ? kid : document.createTextNode(String(kid)));
    return el;
  }
  const ICON = {
    send: 'M3.4 20.4 21 12 3.4 3.6 3.4 10l12 2-12 2z',
    clip: 'M21.4 11.6 12.2 20.8a6 6 0 0 1-8.5-8.5l9.2-9.2a4 4 0 0 1 5.7 5.7l-9.2 9.2a2 2 0 0 1-2.8-2.8l8.5-8.5',
    bolt: 'M13 2 3 14h9l-1 8 10-12h-9z',
    reply: 'M9 14 4 9l5-5M4 9h10a6 6 0 0 1 6 6v3',
    out: 'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9',
    gear: 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z',
    back: 'M15 18l-6-6 6-6',
    panel: 'M3 4h18v16H3zM15 4v16',
    doc: 'M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8zM14 3v5h5',
    x: 'M18 6 6 18M6 6l12 12',
    chat: 'M21 11.5a8.4 8.4 0 0 1-12.3 7.4L3 20.5l1.7-5.4A8.4 8.4 0 1 1 21 11.5z',
  };
  function icon(name) {
    const NS = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(NS, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24'); svg.setAttribute('fill', 'none'); svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '2'); svg.setAttribute('stroke-linecap', 'round'); svg.setAttribute('stroke-linejoin', 'round');
    const p = document.createElementNS(NS, 'path'); p.setAttribute('d', ICON[name]); svg.append(p);
    return svg;
  }
  const iconBtn = (name, title, onclick, cls = '') => h('button', { class: 'icon-btn ' + cls, title, 'aria-label': title, type: 'button', onclick }, icon(name));

  async function api(method, path, body) {
    const init = { method, credentials: 'same-origin', headers: { Accept: 'application/json' } };
    if (method !== 'GET') init.headers['X-CSRF-Token'] = S.csrf;
    if (body instanceof FormData) init.body = body;
    else if (body !== undefined) { init.headers['Content-Type'] = 'application/json'; init.body = JSON.stringify(body); }
    const r = await fetch('api/' + path, init);
    if (r.status === 401) { location.href = 'login.php'; throw new Error('Sesion expirada'); }
    let j = null;
    try { j = await r.json(); } catch (_) { /* respuesta vacia */ }
    if (!r.ok) { const e = new Error((j && j.error) || 'Error ' + r.status); e.status = r.status; e.data = j; throw e; }
    return j;
  }
  function toast(msg, err = false) {
    const t = h('div', { class: 'toast' + (err ? ' err' : ''), role: 'status', text: msg });
    document.body.append(t); setTimeout(() => t.remove(), err ? 5000 : 2600);
  }
  const initials = (n) => (n || '?').replace(/[^\p{L}\p{N} ]/gu, '').trim().split(/\s+/).slice(0, 2).map((w) => w[0] || '').join('').toUpperCase() || '#';
  const avClass = (id) => 'av' + (Number(id) % 8);
  const avatar = (c, cls = '') => h('div', { class: `avatar ${cls} ${avClass(c.id)}`, text: initials(c.name) });
  const sameDay = (a, b) => a.toDateString() === b.toDateString();
  function fmtTime(iso) { return new Date(iso).toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit' }); }
  function fmtList(iso) {
    if (!iso) return '';
    const d = new Date(iso), now = new Date(), y = new Date(now.getTime() - 864e5);
    if (sameDay(d, now)) return fmtTime(iso);
    if (sameDay(d, y)) return 'Ayer';
    if (now - d < 6 * 864e5) return d.toLocaleDateString('es-AR', { weekday: 'short' });
    return d.toLocaleDateString('es-AR', { day: '2-digit', month: '2-digit', year: '2-digit' });
  }
  const fmtDay = (iso) => {
    const d = new Date(iso), now = new Date();
    if (sameDay(d, now)) return 'Hoy';
    if (sameDay(d, new Date(now.getTime() - 864e5))) return 'Ayer';
    return d.toLocaleDateString('es-AR', { weekday: 'long', day: 'numeric', month: 'long', year: d.getFullYear() === now.getFullYear() ? undefined : 'numeric' });
  };
  const fmtSize = (b) => (b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB');
  function linkify(text) {
    const out = []; const re = /\bhttps?:\/\/[^\s<]+[^\s<.,;:!?)\]'"]/gi; let last = 0, m;
    while ((m = re.exec(text))) {
      if (m.index > last) out.push(text.slice(last, m.index));
      out.push(h('a', { href: m[0], target: '_blank', rel: 'noopener noreferrer nofollow', text: m[0] }));
      last = m.index + m[0].length;
    }
    if (last < text.length) out.push(text.slice(last));
    return out;
  }
  const displayName = (c) => c.name;
  const firstName = (c) => (c.contact_name || c.push_name || '').split(/\s+/)[0] || '';

  // ------------------------------------------------------------------ armado de la pantalla
  function build() {
    const app = document.getElementById('app');
    $.app = app;
    $.waDot = h('span', { class: 'dot' });
    $.waText = h('span', { text: '...' });
    $.waBox = h('button', { class: 'wa-dot', type: 'button', title: 'Estado de WhatsApp', 'aria-label': 'Estado de WhatsApp y conexion', onclick: openWaConnect }, $.waDot, $.waText);
    $.chips = h('div', { class: 'chips', role: 'tablist' });
    $.search = h('input', { type: 'search', placeholder: 'Buscar nombre, telefono o cliente', 'aria-label': 'Buscar', oninput: debounce(() => { S.q = $.search.value.trim(); reloadList(); }, 300) });
    $.fOp = h('select', { 'aria-label': 'Filtrar por operador', onchange: () => { S.operator = $.fOp.value; reloadList(); } });
    $.fDep = h('select', { 'aria-label': 'Filtrar por departamento', onchange: () => { S.department = $.fDep.value; reloadList(); } });
    $.fTag = h('select', { 'aria-label': 'Filtrar por etiqueta', onchange: () => { S.tag = $.fTag.value; reloadList(); } });
    $.list = h('div', { class: 'conv-list', onscroll: onListScroll });

    const left = h('section', { class: 'col col-list' },
      h('div', { class: 'list-head' },
        h('div', { class: 'me-row' },
          h('div', { class: 'avatar sm ' + avClass(S.me.id), text: initials(S.me.name) }),
          h('div', { class: 'who' }, h('b', { text: S.me.name }), h('small', { text: { admin: 'Administrador', supervisor: 'Supervisor', operator: 'Operador' }[S.me.role] })),
          $.waBox,
          isSup() ? iconBtn('gear', 'Administracion', openAdmin) : null,
          iconBtn('out', 'Cerrar sesion', logout)),
        $.search, $.chips,
        h('div', { class: 'filters' }, $.fOp, $.fDep, $.fTag)),
      $.list);

    $.chatHead = h('div', { class: 'chat-head', hidden: true });
    $.banner = h('div', { class: 'banner', hidden: true });
    $.msgs = h('div', { class: 'messages', onscroll: onMsgScroll });
    $.empty = h('div', { class: 'chat-empty' }, h('div', null, icon('chat'), h('p', { text: 'Elegi una conversacion para empezar' })));
    $.composer = buildComposer();
    $.composer.hidden = true;
    $.drop = h('div', { class: 'drop', text: 'Suelta el archivo para adjuntarlo', hidden: true });
    $.chat = h('section', { class: 'col col-chat' }, $.chatHead, $.banner, $.msgs, $.empty, $.composer, $.drop);
    $.msgs.hidden = true;

    $.info = h('aside', { class: 'col col-info' });
    app.append(left, $.chat, $.info);
    app.dataset.view = 'list';
    setupDrop();
    renderChips();
    renderInfo();
  }

  function renderChips() {
    const defs = [['all', 'Todas'], ['new', 'Nuevas'], ['open', 'Abiertas'], ['pending', 'Pendientes'], ['resolved', 'Resueltas'], ['mine', 'Mias'], ['unassigned', 'Sin asignar']];
    $.chips.replaceChildren(...defs.map(([k, label]) => h('button', {
      class: 'chip' + (S.filter === k ? ' active' : ''), type: 'button', role: 'tab', 'aria-selected': S.filter === k,
      onclick: () => { S.filter = k; renderChips(); reloadList(); },
    }, label, h('span', { class: 'n', text: S.counts[k] ?? 0 }))));
  }
  function fillFilters() {
    const opt = (v, t) => h('option', { value: v, text: t });
    $.fOp.replaceChildren(opt('', 'Operador'), ...S.operators.filter((o) => o.is_active || String(o.id) === S.operator).map((o) => opt(o.id, o.name)));
    $.fDep.replaceChildren(opt('', 'Depto.'), ...S.departments.map((d) => opt(d.id, d.name)));
    $.fTag.replaceChildren(opt('', 'Etiqueta'), ...S.tags.map((t) => opt(t.id, t.name)));
    $.fOp.value = S.operator; $.fDep.value = S.department; $.fTag.value = S.tag;
  }

  // ------------------------------------------------------------------ lista de conversaciones
  const debounce = (fn, ms) => { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; };
  function listQuery(extra = {}) {
    const p = new URLSearchParams({ filter: S.filter, ...extra });
    if (S.q) p.set('q', S.q);
    if (S.operator) p.set('operator', S.operator);
    if (S.department) p.set('department', S.department);
    if (S.tag) p.set('tag', S.tag);
    return p.toString();
  }
  async function reloadList() { S.convs = []; S.next = null; $.list.scrollTop = 0; await refreshList(true); }
  async function refreshList(force = false) {
    if (S.listLoading && !force) return;
    S.listLoading = true;
    try {
      const d = await api('GET', 'conversations?' + listQuery());
      const firstIds = new Set(d.items.map((c) => c.id));
      const cut = d.items.length ? d.items[d.items.length - 1] : null;
      // lo que esta cargado por debajo de la primera pagina se conserva; lo que deberia estar en ella y no vino, se quita
      const keep = S.convs.filter((c) => !firstIds.has(c.id) && cut && d.next && (c.last_message_at_raw < cut.last_message_at_raw || (c.last_message_at_raw === cut.last_message_at_raw && c.id < cut.id)));
      S.convs = [...d.items, ...keep];
      if (!S.next || S.convs.length <= d.items.length) S.next = d.next;
      S.counts = d.counts;
      renderChips(); renderList(); updateTitle();
    } catch (e) { if (e.status !== 401) console.warn(e); } finally { S.listLoading = false; }
  }
  async function loadMoreList() {
    if (!S.next || S.listLoading) return;
    S.listLoading = true;
    try {
      const d = await api('GET', 'conversations?' + listQuery({ before_at: S.next.before_at, before_id: S.next.before_id }));
      const have = new Set(S.convs.map((c) => c.id));
      S.convs.push(...d.items.filter((c) => !have.has(c.id)));
      S.next = d.next; renderList();
    } finally { S.listLoading = false; }
  }
  function onListScroll() { if ($.list.scrollTop + $.list.clientHeight > $.list.scrollHeight - 160) loadMoreList(); }
  function renderList() {
    if (!S.convs.length) { $.list.replaceChildren(h('div', { class: 'empty', text: S.q || S.operator || S.department || S.tag ? 'Sin resultados' : 'No hay conversaciones en esta vista' })); return; }
    const nodes = S.convs.map((c) => {
      const unread = c.unread > 0 && !(S.cur && S.cur.id === c.id);
      const meta = [];
      if (c.ai_active) meta.push(h('span', { class: 'pill ai', title: 'La esta atendiendo la IA', text: '🤖 IA' }));
      if (c.is_new) meta.push(h('span', { class: 'pill new', text: 'Nueva' }));
      if (c.status === 'pending') meta.push(h('span', { class: 'pill pending', text: 'Pendiente' }));
      if (c.status === 'resolved') meta.push(h('span', { class: 'pill resolved', text: 'Resuelta' }));
      if (c.assignee_name) meta.push(h('span', { class: 'pill', title: 'Asignada a', text: c.assignee_name.split(' ')[0] }));
      if (c.department_name) meta.push(h('span', { class: 'pill', text: c.department_name }));
      c.tags.forEach((t) => { const el = h('span', { class: 'tag', text: t.name }); el.style.background = t.color; meta.push(el); });
      return h('div', { class: 'conv' + (S.cur && S.cur.id === c.id ? ' active' : '') + (unread ? ' unread' : ''), dataset: { id: c.id }, role: 'button', tabindex: 0, onclick: () => openConversation(c.id), onkeydown: (e) => { if (e.key === 'Enter') openConversation(c.id); } },
        avatar(c),
        h('div', { style: 'min-width:0' },
          h('div', { class: 'top' }, h('span', { class: 'name', text: displayName(c) })),
          h('div', { class: 'prev', text: (c.last_direction === 'out' ? '✓ ' : '') + (c.preview || '') }),
          meta.length ? h('div', { class: 'meta' }, meta) : null),
        h('div', { class: 'side' }, h('span', { class: 'time', text: fmtList(c.last_message_at) }), unread ? h('span', { class: 'badge', text: c.unread > 99 ? '99+' : c.unread }) : null));
    });
    const sc = $.list.scrollTop;
    if (S.next) nodes.push(h('div', { class: 'list-more', text: 'Cargando mas...' }));
    $.list.replaceChildren(...nodes);
    $.list.scrollTop = sc;
  }
  function updateTitle() {
    const n = S.counts.unread_total || 0;
    document.title = (n > 0 ? `(${n}) ` : '') + 'Chat de atencion';
  }

  // ------------------------------------------------------------------ conversacion abierta
  async function openConversation(id) {
    if (S.cur && S.cur.id === id) { $.app.dataset.view = 'chat'; return; }
    saveDraft();
    if (S.cur) api('POST', `conversations/${S.cur.id}/viewing`, { on: false }).catch(() => {});
    try {
      const d = await api('GET', `conversations/${id}`);
      S.cur = d.conversation; S.msgs = d.messages.items; S.hasMore = d.messages.has_more; S.notes = d.notes;
      S.lastMsgId = S.msgs.reduce((m, x) => Math.max(m, x.id), 0);
      S.lastNoteId = S.notes.reduce((m, x) => Math.max(m, x.id), 0);
      S.since = d.now; S.replyTo = null; S.file = null; S.mode = 'reply';
      $.empty.hidden = true; $.msgs.hidden = false; $.chatHead.hidden = false; $.composer.hidden = false;
      $.app.dataset.view = 'chat';
      renderHead(); renderBanner(); renderTimeline(true); renderComposerState(); renderInfo(); renderList();
      loadDraft(); loadCustomer();
      api('POST', `conversations/${id}/viewing`, { on: true }).catch(() => {});
      if (S.cur.unread > 0) { api('POST', `conversations/${id}/read`).catch(() => {}); S.cur.unread = 0; refreshList(true); }
      $.input.focus({ preventScroll: true });
    } catch (e) { toast(e.message, true); }
  }
  function closeConversation() { $.app.dataset.view = 'list'; }

  function renderHead() {
    const c = S.cur; if (!c) return;
    const statusBtns = [];
    if (c.status !== 'resolved') statusBtns.push(h('button', { class: 'btn small primary', type: 'button', onclick: () => setStatus('resolved'), text: 'Resolver' }));
    if (c.status === 'open') statusBtns.push(h('button', { class: 'btn small', type: 'button', onclick: () => setStatus('pending'), text: 'Pendiente' }));
    if (c.status !== 'open') statusBtns.push(h('button', { class: 'btn small', type: 'button', onclick: () => setStatus('open'), text: 'Reabrir' }));
    const sel = h('select', { 'aria-label': 'Asignar a', title: 'Asignar / transferir', onchange: () => assign(sel.value ? Number(sel.value) : null) },
      h('option', { value: '', text: 'Sin asignar' }),
      ...S.operators.filter((o) => o.is_active || o.id === c.assigned_to).map((o) => h('option', { value: o.id, text: o.name + (o.id === S.me.id ? ' (yo)' : '') })));
    sel.value = c.assigned_to ?? '';
    const canAssign = isSup() || c.assigned_to === null || c.assigned_to === S.me.id;
    sel.disabled = !canAssign;
    let aiBtn = null;
    if (S.ai && S.ai.active && c.status !== 'resolved') {
      aiBtn = c.ai_active
        ? h('button', { class: 'btn small ai-on', type: 'button', title: 'La IA esta respondiendo esta conversacion', onclick: () => setAi(false), text: '🤖 Pausar IA' })
        : h('button', { class: 'btn small', type: 'button', title: 'La conversacion queda sin asignar y la responde la IA', onclick: () => setAi(true), text: '🤖 Devolver a la IA' });
    }
    $.chatHead.replaceChildren(
      iconBtn('back', 'Volver', closeConversation, 'only-mobile'),
      avatar(c, 'sm'),
      h('div', { class: 'title' }, h('b', { text: displayName(c) }), h('small', { text: '+' + c.phone + (c.customer_ref ? ' · Cliente ' + c.customer_ref : '') })),
      h('div', { class: 'head-actions' },
        c.assigned_to !== S.me.id ? h('button', { class: 'btn small', type: 'button', onclick: () => assign(S.me.id), text: 'Tomar' }) : null,
        aiBtn, sel, ...statusBtns,
        iconBtn('panel', 'Ficha del cliente', toggleInfo)));
  }
  function renderBanner() {
    const c = S.cur; if (!c) return;
    let msg = null, cls = '';
    if (c.viewing_other) msg = `⚠ ${c.viewing_other} esta viendo esta conversacion ahora.`;
    else if (c.ai_active) { msg = '🤖 La esta atendiendo la IA. Si respondes o la tomas, la IA se pausa en esta conversacion.'; cls = ' info'; }
    else if (c.assigned_to && c.assigned_to !== S.me.id) { msg = `Atendida por ${c.assignee_name}. Si respondes, se te va a pedir confirmacion para tomarla.`; cls = ' info'; }
    $.banner.hidden = !msg; $.banner.className = 'banner' + cls; $.banner.textContent = msg || '';
  }

  // ---- linea de tiempo (mensajes + notas)
  function timelineItems() {
    const oldest = S.msgs.length && S.hasMore ? S.msgs[0].sent_at : null;
    const items = S.msgs.map((m) => ({ k: 'm', t: m.sent_at, id: m.id, v: m }));
    S.notes.forEach((n) => { if (!oldest || n.created_at >= oldest) items.push({ k: 'n', t: n.created_at, id: n.id, v: n }); });
    items.sort((a, b) => (a.t < b.t ? -1 : a.t > b.t ? 1 : a.k === b.k ? a.id - b.id : a.k === 'm' ? -1 : 1));
    return items;
  }
  function renderTimeline(scrollBottom) {
    const prevH = $.msgs.scrollHeight, prevTop = $.msgs.scrollTop;
    const nodes = [];
    if (S.hasMore) nodes.push(h('button', { class: 'btn small load-older', type: 'button', onclick: loadOlder, text: 'Cargar mensajes anteriores' }));
    let lastDay = null;
    $.els = new Map();
    for (const it of timelineItems()) {
      const d = new Date(it.t);
      if (!lastDay || !sameDay(lastDay, d)) { nodes.push(h('div', { class: 'day', text: fmtDay(it.t) })); lastDay = d; }
      const el = it.k === 'm' ? msgEl(it.v) : noteEl(it.v);
      $.els.set(it.k + it.id, el); nodes.push(el);
    }
    S.lastDay = lastDay;
    $.msgs.replaceChildren(...nodes);
    if (scrollBottom) $.msgs.scrollTop = $.msgs.scrollHeight; else $.msgs.scrollTop = prevTop + ($.msgs.scrollHeight - prevH);
  }
  function appendItem(kind, v) {
    const t = kind === 'm' ? v.sent_at : v.created_at, d = new Date(t);
    if (!S.lastDay || !sameDay(S.lastDay, d)) { $.msgs.append(h('div', { class: 'day', text: fmtDay(t) })); S.lastDay = d; }
    const el = kind === 'm' ? msgEl(v) : noteEl(v);
    $.els.set(kind + v.id, el); $.msgs.append(el);
  }
  const nearBottom = () => $.msgs.scrollHeight - $.msgs.scrollTop - $.msgs.clientHeight < 140;
  function onMsgScroll() { if ($.msgs.scrollTop < 60 && S.hasMore && !S.loadingOlder) loadOlder(); }
  async function loadOlder() {
    if (!S.hasMore || S.loadingOlder || !S.cur) return;
    S.loadingOlder = true;
    try {
      const d = await api('GET', `conversations/${S.cur.id}/messages?before=${S.msgs[0].id}`);
      S.msgs = [...d.items, ...S.msgs]; S.hasMore = d.has_more; renderTimeline(false);
    } catch (e) { toast(e.message, true); } finally { S.loadingOlder = false; }
  }

  function tickEl(m) {
    if (m.direction !== 'out') return null;
    if (m.status === 'pending') return h('span', { class: 'tick', title: 'Enviando', text: '⏳' });
    if (m.status === 'sent') return h('span', { class: 'tick', title: 'Enviado', text: '✓' });
    if (m.status === 'delivered') return h('span', { class: 'tick', title: 'Entregado', text: '✓✓' });
    if (m.status === 'read') return h('span', { class: 'tick read', title: 'Leido', text: '✓✓' });
    return null;
  }
  function msgEl(m) {
    const out = m.direction === 'out';
    const b = h('div', { class: 'bubble' });
    if (m.quoted_preview) b.append(h('div', { class: 'quote', text: m.quoted_preview }));
    if (out && m.operator_name) b.append(h('div', { class: 'sender', text: m.operator_name }));
    if (m.media_url) {
      if (m.type === 'image' || m.type === 'sticker') b.append(h('img', { class: 'media' + (m.type === 'sticker' ? ' sticker' : ''), src: m.media_url, alt: m.media_name || 'Imagen', loading: 'lazy', onclick: () => lightbox(m.media_url) }));
      else if (m.type === 'video') b.append(h('video', { src: m.media_url, controls: true, preload: 'metadata' }));
      else if (m.type === 'audio') b.append(h('audio', { src: m.media_url, controls: true, preload: 'none' }));
      else b.append(h('a', { class: 'doc', href: m.media_url, target: '_blank', rel: 'noopener', download: m.media_name || '' }, icon('doc'), h('div', null, h('b', { text: m.media_name || 'Archivo' }), h('small', { text: m.media_size ? fmtSize(m.media_size) : 'Descargar' }))));
    } else if (m.media_pending) b.append(h('div', { class: 'pending-media', text: 'Descargando archivo...' }));
    if (m.body) b.append(h('div', { class: 'text' }, linkify(m.body)));
    const foot = h('div', { class: 'foot' });
    if (m.status === 'failed') {
      foot.append(h('span', { class: 'failed', title: m.error || '' }, 'No enviado', h('button', { class: 'btn small', type: 'button', onclick: () => retry(m.id), text: 'Reintentar' })));
    }
    foot.append(h('span', { text: fmtTime(m.sent_at) }));
    const tk = tickEl(m); if (tk) foot.append(tk);
    b.append(foot);
    if (m.status === 'failed' && m.error) b.append(h('div', { class: 'muted', style: 'font-size:11.5px', text: m.error }));
    b.append(h('div', { class: 'row-actions' }, h('button', { type: 'button', title: 'Responder a este mensaje', 'aria-label': 'Responder', onclick: () => setReply(m) }, icon('reply'))));
    return h('div', { class: 'msg-row ' + (out ? 'out' : 'in') + (m.is_ai ? ' ai' : ''), dataset: { id: m.id } }, b);
  }
  function noteEl(n) {
    if (n.kind === 'system') return h('div', { class: 'sys', text: `${n.body} · ${fmtTime(n.created_at)}` });
    return h('div', { class: 'note-row' }, h('div', { class: 'note' },
      h('div', { class: 'nh' }, '🔒 Nota interna · ' + (n.operator_name || ''), h('span', { class: 'muted', text: fmtTime(n.created_at) })),
      h('div', { class: 'nb', text: n.body })));
  }
  function lightbox(src) {
    const lb = h('div', { class: 'lightbox', onclick: () => lb.remove() }, h('img', { src, alt: '' }));
    document.body.append(lb);
  }

  // ------------------------------------------------------------------ compositor
  function buildComposer() {
    $.input = h('textarea', { rows: 1, placeholder: 'Escribe un mensaje... ("/" para respuestas rapidas)', 'aria-label': 'Mensaje', oninput: onInput, onkeydown: onKey, onpaste: onPaste });
    $.fileIn = h('input', { type: 'file', hidden: true, onchange: () => { if ($.fileIn.files[0]) setFile($.fileIn.files[0]); $.fileIn.value = ''; } });
    $.attach = iconBtn('clip', 'Adjuntar archivo', () => $.fileIn.click());
    $.sendBtn = h('button', { class: 'send-btn', type: 'button', title: 'Enviar (Enter)', 'aria-label': 'Enviar', onclick: send }, icon('send'));
    $.modes = h('div', { class: 'modes' });
    $.replyBar = h('div', { class: 'reply-bar', hidden: true });
    $.fileBar = h('div', { class: 'file-bar', hidden: true });
    $.slash = h('div', { class: 'slash', hidden: true });
    return h('div', { class: 'composer' }, $.slash, $.modes, $.replyBar, $.fileBar,
      h('div', { class: 'input-row' }, $.attach, iconBtn('bolt', 'Respuestas rapidas', () => { $.input.value = '/'; onInput(); $.input.focus(); }), $.input, $.sendBtn, $.fileIn));
  }
  function renderComposerState() {
    const note = S.mode === 'note';
    $.composer.classList.toggle('note-mode', note);
    $.modes.replaceChildren(
      h('button', { class: 'mode' + (!note ? ' active' : ''), type: 'button', onclick: () => setMode('reply'), text: 'Responder' }),
      h('button', { class: 'mode' + (note ? ' active' : ''), type: 'button', onclick: () => setMode('note'), text: '🔒 Nota interna (no se envia)' }));
    $.input.placeholder = note ? 'Escribe una nota interna. Solo la ven los operadores.' : 'Escribe un mensaje... ("/" para respuestas rapidas)';
    $.attach.hidden = note;
    if (note) { S.file = null; S.replyTo = null; }
    $.replyBar.hidden = !S.replyTo;
    if (S.replyTo) $.replyBar.replaceChildren(h('span', { text: 'Respondiendo a: ' + (S.replyTo.body || '[' + S.replyTo.type + ']') }), iconBtn('x', 'Cancelar respuesta', () => { S.replyTo = null; renderComposerState(); }));
    $.fileBar.hidden = !S.file;
    if (S.file) {
      const isImg = S.file.type.startsWith('image/');
      $.fileBar.replaceChildren(isImg ? h('img', { src: URL.createObjectURL(S.file), alt: '' }) : icon('doc'), h('span', { text: S.file.name + ' (' + fmtSize(S.file.size) + ')' }), iconBtn('x', 'Quitar archivo', () => { S.file = null; renderComposerState(); }));
    }
  }
  function setMode(m) { S.mode = m; renderComposerState(); $.input.focus(); }
  function setReply(m) { S.mode = 'reply'; S.replyTo = m; renderComposerState(); $.input.focus(); }
  function setFile(f) {
    if (S.mode === 'note') S.mode = 'reply';
    if (f.size > 16 * 1048576) { toast('El archivo supera 16 MB', true); return; }
    S.file = f; renderComposerState(); $.input.focus();
  }
  function onPaste(e) {
    const f = [...(e.clipboardData?.files || [])][0];
    if (f) { e.preventDefault(); setFile(f); }
  }
  function setupDrop() {
    let depth = 0;
    $.chat.addEventListener('dragenter', (e) => { if (S.cur && e.dataTransfer?.types?.includes('Files')) { depth++; $.drop.hidden = false; } });
    $.chat.addEventListener('dragleave', () => { depth = Math.max(0, depth - 1); if (!depth) $.drop.hidden = true; });
    $.chat.addEventListener('dragover', (e) => e.preventDefault());
    $.chat.addEventListener('drop', (e) => { e.preventDefault(); depth = 0; $.drop.hidden = true; const f = e.dataTransfer?.files?.[0]; if (f && S.cur) setFile(f); });
  }
  function autosize() { $.input.style.height = 'auto'; $.input.style.height = Math.min($.input.scrollHeight, 160) + 'px'; }
  let slashSel = 0, slashList = [];
  function onInput() {
    autosize();
    const v = $.input.value;
    if (S.mode === 'reply' && /^\/[a-z0-9_-]*$/i.test(v)) {
      const q = v.slice(1).toLowerCase();
      slashList = S.quick.filter((r) => r.shortcut.includes(q) || r.title.toLowerCase().includes(q)).slice(0, 8);
      slashSel = 0; renderSlash();
    } else { slashList = []; $.slash.hidden = true; }
  }
  function renderSlash() {
    $.slash.hidden = !slashList.length;
    $.slash.replaceChildren(...slashList.map((r, i) => h('button', { type: 'button', class: i === slashSel ? 'sel' : '', onmousedown: (e) => { e.preventDefault(); useQuick(r); } }, h('b', { text: '/' + r.shortcut }), ' ' + r.title, h('small', { text: r.body }))));
  }
  function useQuick(r) {
    const text = r.body.replaceAll('{nombre}', firstName(S.cur) || 'cliente').replaceAll('{operador}', S.me.name.split(' ')[0]);
    $.input.value = text; slashList = []; $.slash.hidden = true; autosize(); $.input.focus();
  }
  function onKey(e) {
    if (!$.slash.hidden && slashList.length) {
      if (e.key === 'ArrowDown') { e.preventDefault(); slashSel = (slashSel + 1) % slashList.length; renderSlash(); return; }
      if (e.key === 'ArrowUp') { e.preventDefault(); slashSel = (slashSel - 1 + slashList.length) % slashList.length; renderSlash(); return; }
      if (e.key === 'Enter' || e.key === 'Tab') { e.preventDefault(); useQuick(slashList[slashSel]); return; }
      if (e.key === 'Escape') { $.slash.hidden = true; return; }
    }
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); send(); }
  }
  function saveDraft() { if (S.cur && $.input) S.drafts.set(S.cur.id, $.input.value); }
  function loadDraft() { $.input.value = S.drafts.get(S.cur.id) || ''; autosize(); }

  async function send(force = false) {
    if (S.sending || !S.cur) return;
    const text = $.input.value.trim();
    if (S.mode === 'note') {
      if (!text) return;
      S.sending = true;
      try {
        const d = await api('POST', `conversations/${S.cur.id}/notes`, { body: text });
        $.input.value = ''; autosize(); addNotes([d.note]); $.msgs.scrollTop = $.msgs.scrollHeight;
      } catch (e) { toast(e.message, true); } finally { S.sending = false; }
      return;
    }
    if (!text && !S.file) return;
    if (!S.file) { sendTextFast(text, force); return; }
    S.sending = true; $.sendBtn.disabled = true;
    try {
      const fd = new FormData();
      fd.append('text', text);
      fd.append('file', S.file, S.file.name);
      if (S.replyTo) fd.append('reply_to', S.replyTo.id);
      if (force === true) fd.append('force', '1');
      const d = await api('POST', `conversations/${S.cur.id}/messages`, fd);
      $.input.value = ''; S.file = null; S.replyTo = null; autosize(); renderComposerState();
      addMessages([d.message], true);
      if (d.message.status === 'failed') toast('No se pudo enviar: ' + (d.message.error || 'error de WhatsApp'), true);
      afterSend(S.cur.id);
    } catch (e) {
      if (e.status === 409 && e.data?.code === 'assigned_other') {
        S.sending = false;
        if (confirm(`${e.message}\n\n¿Queres tomarla y enviar tu mensaje?`)) { await send(true); return; }
      } else toast(e.message, true);
    } finally { S.sending = false; $.sendBtn.disabled = false; }
  }

  // Texto: el mensaje aparece al instante (con ⏳) y el operador puede seguir escribiendo; el envio real a WhatsApp
  // sigue en segundo plano, en orden (uno detras de otro, para que no lleguen desordenados).
  let tmpSeq = 0;
  S.sendChain = Promise.resolve();
  S.pendingSends = [];
  function sendTextFast(text, force) {
    const convId = S.cur.id, reply = S.replyTo;
    const tmp = { id: 'tmp' + (++tmpSeq), direction: 'out', type: 'text', body: text, status: 'pending', sent_at: new Date().toISOString(),
      operator_name: S.me ? S.me.name : null, quoted_preview: reply ? (reply.body || null) : null };
    const el = msgEl(tmp); el.classList.add('sending');
    const today = new Date();
    if (!S.lastDay || !sameDay(S.lastDay, today)) { $.msgs.append(h('div', { class: 'day', text: fmtDay(tmp.sent_at) })); S.lastDay = today; }
    $.msgs.append(el); $.msgs.scrollTop = $.msgs.scrollHeight;
    const pend = { convId, text, el };
    S.pendingSends.push(pend);
    const done = () => { el.remove(); S.pendingSends = S.pendingSends.filter((x) => x !== pend); };
    $.input.value = ''; S.replyTo = null; autosize(); renderComposerState(); saveDraft();
    S.sendChain = S.sendChain.then(async () => {
      const fd = new FormData();
      fd.append('text', text);
      if (reply) fd.append('reply_to', reply.id);
      if (force === true) fd.append('force', '1');
      try {
        const d = await api('POST', `conversations/${convId}/messages`, fd);
        done();
        if (S.cur && S.cur.id === convId) addMessages([d.message], true);
        if (d.message.status === 'failed') toast('No se pudo enviar: ' + (d.message.error || 'error de WhatsApp'), true);
        afterSend(convId);
      } catch (e) {
        done();
        const sameConv = S.cur && S.cur.id === convId;
        if (sameConv && !$.input.value.trim()) { $.input.value = text; autosize(); }   // no se pierde lo escrito
        if (e.status === 409 && e.data?.code === 'assigned_other' && sameConv) {
          if (confirm(`${e.message}\n\n¿Queres tomarla y enviar tu mensaje?`)) { $.input.value = ''; S.replyTo = reply; sendTextFast(text, true); }
        } else toast('No se pudo enviar: ' + e.message, true);
      }
    });
  }
  function afterSend(convId) {
    // Refresco de cabecera y lista en segundo plano: no frena el siguiente mensaje.
    api('GET', `conversations/${convId}`).then((c) => {
      if (S.cur && S.cur.id === convId) { S.cur = c.conversation; renderHead(); renderBanner(); renderInfo(); }
    }).catch(() => {});
    refreshList(true);
  }
  async function retry(id) {
    try { const d = await api('POST', `messages/${id}/retry`); applyUpdated([d.message]); if (d.message.status === 'failed') toast(d.message.error || 'Sigue fallando', true); }
    catch (e) { toast(e.message, true); }
  }

  // ---- incorporar novedades a la linea de tiempo
  function addMessages(list, mine) {
    const stick = nearBottom() || mine;
    for (const m of list) {
      if (m.direction === 'out' && S.cur) {
        const p = S.pendingSends.find((x) => x.convId === S.cur.id && x.text === m.body && x.el.isConnected);
        if (p) p.el.remove();
      }
      if (S.msgs.some((x) => x.id === m.id)) { applyUpdated([m]); continue; }
      S.msgs.push(m); S.lastMsgId = Math.max(S.lastMsgId, m.id); appendItem('m', m);
    }
    if (stick) $.msgs.scrollTop = $.msgs.scrollHeight;
  }
  function addNotes(list) {
    const stick = nearBottom();
    for (const n of list) {
      if (S.notes.some((x) => x.id === n.id)) continue;
      S.notes.push(n); S.lastNoteId = Math.max(S.lastNoteId, n.id); appendItem('n', n);
    }
    if (stick) $.msgs.scrollTop = $.msgs.scrollHeight;
  }
  function applyUpdated(list) {
    for (const m of list) {
      const i = S.msgs.findIndex((x) => x.id === m.id); if (i < 0) continue;
      if (JSON.stringify(S.msgs[i]) === JSON.stringify(m)) continue;
      S.msgs[i] = m;
      const old = $.els.get('m' + m.id), el = msgEl(m);
      if (old) old.replaceWith(el); $.els.set('m' + m.id, el);
    }
  }
  async function pollCurrent() {
    if (!S.cur) return;
    const id = S.cur.id;
    try {
      const d = await api('GET', `conversations/${id}/poll?after=${S.lastMsgId}&since=${encodeURIComponent(S.since)}&note_after=${S.lastNoteId}`);
      if (!S.cur || S.cur.id !== id) return;
      S.since = d.now;
      applyUpdated(d.updated);
      const hadNew = d.new.some((m) => m.direction === 'in');
      if (d.new.length) addMessages(d.new, false);
      if (d.notes.length) addNotes(d.notes);
      const changed = JSON.stringify([S.cur.status, S.cur.assigned_to, S.cur.viewing_other, S.cur.tags, S.cur.contact_name, S.cur.customer_ref, S.cur.department_id, S.cur.ai_active]) !== JSON.stringify([d.conversation.status, d.conversation.assigned_to, d.conversation.viewing_other, d.conversation.tags, d.conversation.contact_name, d.conversation.customer_ref, d.conversation.department_id, d.conversation.ai_active]) || S.cur.customer_doc !== d.conversation.customer_doc;
      const relink = S.cur.customer_doc !== d.conversation.customer_doc; // asociado/desasociado por otro operador o automaticamente
      S.cur = d.conversation;
      if (relink) loadCustomer();
      if (changed) { renderHead(); renderBanner(); renderInfo(); }
      if (hadNew || S.cur.unread > 0) { api('POST', `conversations/${id}/read`).catch(() => {}); }
    } catch (e) { if (e.status === 404) { S.cur = null; } }
  }

  // ---- acciones
  async function setStatus(status) {
    try {
      const d = await api('POST', `conversations/${S.cur.id}/status`, { status, note_after: S.lastNoteId });
      S.cur = d.conversation; addNotes(d.notes); renderHead(); renderBanner(); renderInfo(); refreshList(true);
    } catch (e) { toast(e.message, true); renderHead(); }
  }
  async function setAi(active) {
    if (active && !confirm('La conversacion queda sin asignar y la va a responder la IA. ¿Continuar?')) return;
    try {
      const d = await api('POST', `conversations/${S.cur.id}/ai`, { active: active ? 1 : 0, note_after: S.lastNoteId });
      S.cur = d.conversation; addNotes(d.notes); renderHead(); renderBanner(); renderInfo(); refreshList(true);
    } catch (e) { toast(e.message, true); }
  }
  async function assign(opId) {
    try {
      const d = await api('POST', `conversations/${S.cur.id}/assign`, { operator_id: opId, department_id: S.cur.department_id });
      S.cur = d.conversation; renderHead(); renderBanner(); renderInfo(); pollCurrent(); refreshList(true);
    } catch (e) { toast(e.message, true); renderHead(); }
  }
  async function logout() { try { await api('POST', 'logout'); } catch (_) { /* ya cerrada */ } location.href = 'login.php'; }
  function toggleInfo() {
    if (matchMedia('(max-width: 1180px)').matches) $.app.classList.toggle('info-open');
    else $.app.classList.toggle('info-closed');
  }

  // ------------------------------------------------------------------ panel derecho
  const INTEG_INFO = {
    gestion_real: 'Configura GR_CUIT y GR_SECRET en .env para ver estado de cuenta, facturas, contratos y conexiones.',
    olt_cloud: 'Configura OLT_USERNAME y OLT_PASSWORD en .env para ver el estado de la ONU, potencia RX/TX, temperatura y OLT (solo lectura).',
  };
  const grOn = () => S.integrations.some((i) => i.key === 'gestion_real' && i.available);
  const money = (n) => Number(n || 0).toLocaleString('es-AR', { style: 'currency', currency: 'ARS', minimumFractionDigits: 2 });
  const fmtD = (s) => { const m = /^(\d{4})-(\d\d)-(\d\d)/.exec(s || ''); return m ? `${m[3]}/${m[2]}/${m[1]}` : (s || '-'); };
  const dot = (lvl, title) => h('span', { class: 'dot ' + (lvl === 'ok' ? 'ok' : lvl === 'warn' ? 'warn' : lvl === 'bad' ? 'bad' : ''), title });
  const pill = (txt, lvl) => h('span', { class: 'pill lvl-' + (lvl || 'unknown'), text: txt });
  const extLink = (href, text) => h('a', { class: 'btn small', href, target: '_blank', rel: 'noopener noreferrer', text });
  function copy(t, what) { navigator.clipboard?.writeText(t).then(() => toast((what || 'Texto') + ' copiado')).catch(() => toast('No se pudo copiar', true)); }
  /** Pega un texto en el cuadro de mensaje (modo respuesta) para que el operador lo revise y envie. */
  function toComposer(t) {
    if (S.mode !== 'reply') setMode('reply');
    const v = $.input.value;
    $.input.value = v + (v && !/\s$/.test(v) ? '\n' : '') + t;
    autosize(); $.input.focus(); saveDraft();
  }

  // Estado de Gestion Real para la conversacion abierta
  const G = { convId: null, data: null, loading: false, error: null, preview: null, searching: false, doc: '', tab: null, items: null, itemsLoading: false, itemsError: null, osOpen: false, viewAs: null };
  const VIEWS = { full: 'Completa', billing: 'Administracion', support: 'Soporte' };
  const viewQ = () => (G.viewAs ? 'view=' + G.viewAs : '');
  // Fichas ya vistas en esta sesion del navegador: volver a un chat las muestra al instante.
  const grMemo = new Map();
  const oltOn = () => S.integrations.some((i) => i.key === 'olt_cloud' && i.available);
  // Estado de las ONU (OLT Cloud): se pide aparte para no demorar la ficha de Gestion Real
  async function loadOnu(refresh = false) {
    const id = S.cur && S.cur.id, d = G.data;
    if (!id || !oltOn() || !d || !d.profile || d.view === 'billing') return;
    G.onu = { convId: id, loading: true, items: (G.onu && G.onu.convId === id) ? G.onu.items : null };
    renderInfo();
    try {
      const r = await api('GET', `conversations/${id}/customer/onu?` + [refresh ? 'refresh=1' : '', viewQ()].filter(Boolean).join('&'));
      if (S.cur && S.cur.id === id) G.onu = { convId: id, loading: false, items: r.items || {} };
    } catch (e) { if (S.cur && S.cur.id === id) G.onu = { convId: id, loading: false, items: (G.onu && G.onu.items) || {}, error: e.message }; }
    if (S.cur && S.cur.id === id) renderInfo();
  }
  const memoKey = (id) => id + '|' + (G.viewAs || '');
  async function loadCustomer(refresh = false) {
    if (!S.cur || !grOn()) return;
    const id = S.cur.id;
    if (G.convId !== id) {
      Object.assign(G, { convId: id, data: grMemo.get(memoKey(id)) || null, preview: null, doc: '', tab: null, items: null, itemsError: null, osOpen: false, error: null, onu: null });
    }
    const seq = (G.seq = (G.seq || 0) + 1);   // si el operador ya cambio de chat, se ignora la respuesta vieja
    G.loading = true; renderInfo();
    const get = (extra) => api('GET', `conversations/${id}/customer?` + [extra, viewQ()].filter(Boolean).join('&'));
    try {
      // 1) Al abrir: lo ultimo guardado en el servidor, al instante (aunque tenga mas de unos minutos)
      let d = await get(refresh ? 'refresh=1' : 'stale=1');
      if (G.convId !== id || seq !== G.seq) return;
      G.data = d; G.error = null; grMemo.set(memoKey(id), d);
      // 2) Si era un dato viejo, se pide el actualizado sin vaciar el panel
      if (!refresh && d.profile && d.profile.stale) {
        renderInfo();
        d = await get('');
        if (G.convId !== id || seq !== G.seq) return;
        G.data = d; grMemo.set(memoKey(id), d);
      }
      if (refresh) { G.items = null; if (G.tab) loadTab(G.tab, true); }
      if (!G.onu || G.onu.convId !== id || refresh || !G.onu.items) loadOnu(refresh);
      if (refresh && d.error) toast(d.error, true); else if (refresh) toast('Datos actualizados');
    } catch (e) { if (G.convId === id && !G.data) G.error = e.message; else if (G.convId === id && refresh) toast(e.message, true); }
    finally { if (G.convId === id && seq === G.seq) { G.loading = false; renderInfo(); } }
  }
  async function grSearch(doc) {
    G.doc = doc; G.searching = true; G.preview = null; renderInfo();
    try { G.preview = await api('POST', `conversations/${S.cur.id}/customer/search`, { doc }); }
    catch (e) { G.preview = { error: e.message }; }
    finally { G.searching = false; renderInfo(); }
  }
  async function grLink(doc) {
    try {
      const d = await api('POST', `conversations/${S.cur.id}/customer/link`, { doc, view: G.viewAs || undefined });
      S.cur = d.conversation; G.data = d.customer; G.preview = null; G.doc = ''; G.items = null; G.tab = null; grMemo.set(memoKey(S.cur.id), d.customer);
      renderHead(); renderInfo(); refreshList(true); pollCurrent(); toast('Cliente asociado');
    } catch (e) { toast(e.message, true); }
  }
  async function grUnlink() {
    if (!confirm('¿Quitar la asociacion de este telefono con el cliente?')) return;
    try {
      const d = await api('POST', `conversations/${S.cur.id}/customer/unlink`, { view: G.viewAs || undefined });
      S.cur = d.conversation; G.data = d.customer; G.items = null; G.tab = null; grMemo.set(memoKey(S.cur.id), d.customer);
      renderHead(); renderInfo(); refreshList(true); pollCurrent();
    } catch (e) { toast(e.message, true); }
  }
  async function loadTab(tab, refresh = false) {
    if (G.tab === tab && G.items && !refresh) { G.tab = null; renderInfo(); return; } // segundo clic: cierra
    G.tab = tab; G.items = null; G.itemsError = null; G.itemsLoading = true; renderInfo();
    const id = S.cur.id;
    try { const d = await api('GET', `conversations/${id}/customer/${tab}?${[refresh ? 'refresh=1' : '', viewQ()].filter(Boolean).join('&')}`); if (G.convId === id && G.tab === tab) G.items = d.items; }
    catch (e) { if (G.convId === id) G.itemsError = e.message; }
    finally { if (G.convId === id) { G.itemsLoading = false; renderInfo(); } }
  }

  function grIdentifyCard() {
    const d = G.data || {};
    const input = h('input', { type: 'text', inputmode: 'numeric', value: G.doc, placeholder: 'DNI o CUIT', maxlength: 14, 'aria-label': 'DNI o CUIT del cliente',
      onkeydown: (e) => { if (e.key === 'Enter') { e.preventDefault(); grSearch(input.value); } } });
    const kids = [h('h4', null, 'Identificar cliente', dot('unknown', 'Sin asociar'))];
    if (d.suggestions && d.suggestions.length) {
      kids.push(h('div', { class: 'gr-suggest' }, h('span', { class: 'muted', text: 'El cliente escribio:' }),
        ...d.suggestions.map((s) => h('button', { class: 'btn small', type: 'button', text: s, title: 'Buscar este documento', onclick: () => grSearch(s) }))));
    }
    kids.push(h('div', { class: 'gr-search' }, input, h('button', { class: 'btn primary small', type: 'button', disabled: G.searching, text: G.searching ? 'Buscando...' : 'Buscar', onclick: () => grSearch(input.value) })));
    const p = G.preview;
    if (p && p.error) kids.push(h('div', { class: 'alert', text: p.error }));
    if (p && p.customer) {
      const c = p.customer;
      kids.push(h('div', { class: 'gr-preview lvl-' + c.level },
        h('b', { text: c.name }), pill(c.status_label, c.level),
        kv(c.doc_label, c.doc),
        (c.empresas || []).length > 1 ? kv('Cliente de', c.empresas.map((e) => e.name + ' (nro. ' + (e.number || e.id) + ')').join(' · '))
          : kv('Nro. cliente', c.number || c.id), (c.empresas || []).length === 1 && (S.grConf.empresas || []).length > 1 ? kv('Empresa', c.empresa) : null,
        kv('Domicilio', c.address || '-'), kv('Localidad', c.city || '-'),
        p.other_contacts && p.other_contacts.length ? h('div', { class: 'muted small', text: 'Ya asociado tambien a: ' + p.other_contacts.map((o) => '+' + o.phone).join(', ') }) : null,
        h('div', { class: 'row-btns' },
          h('button', { class: 'btn primary small', type: 'button', text: 'Asociar a este chat', onclick: () => grLink(c.doc) }),
          h('button', { class: 'btn small', type: 'button', text: 'Cancelar', onclick: () => { G.preview = null; renderInfo(); } }))));
    }
    if (!p) kids.push(h('p', { class: 'muted small', text: 'Pedile al cliente su DNI o CUIT. ' + (S.grConf.auto_link ? 'Si lo escribe en el chat, se asocia solo.' : 'Si lo escribe en el chat, aparece arriba como sugerencia.') }));
    return h('div', { class: 'card lvl-unknown' }, ...kids);
  }

  function grCards() {
    if (!S.cur) return [];
    if (G.convId !== S.cur.id || (!G.data && G.loading)) return [h('div', { class: 'card gray' }, h('h4', { text: 'Gestion Real' }), h('p', { text: 'Consultando...' }))];
    if (G.error && !G.data) return [h('div', { class: 'card lvl-bad' }, h('h4', { text: 'Gestion Real' }), h('div', { class: 'alert', text: G.error }), h('button', { class: 'btn small', type: 'button', text: 'Reintentar', onclick: () => loadCustomer(true) }))];
    const d = G.data;
    if (!d) return [];
    if (!d.linked) return [grIdentifyCard()];

    const L = d.link;
    const view = d.view || 'full';
    const head = (title, lvl) => h('h4', null, title, dot(lvl));
    // Admin/supervisor: "ver como" cada departamento
    const switcher = d.can_switch_view ? h('div', { class: 'gr-view' }, h('span', { class: 'muted small', text: 'Ver como' }),
      ...Object.entries(VIEWS).map(([k, label]) => h('button', { type: 'button', class: 'chip' + (view === k ? ' active' : ''), text: label, 'aria-pressed': String(view === k),
        onclick: () => { G.viewAs = k === 'full' ? null : k; G.tab = null; G.items = null; loadCustomer(); } }))) : null;
    const actions = h('div', { class: 'row-btns' },
      h('button', { class: 'btn small', type: 'button', disabled: G.loading, text: G.loading ? 'Actualizando...' : 'Actualizar', onclick: () => loadCustomer(true) }),
      !L.verified ? h('button', { class: 'btn small', type: 'button', text: 'Confirmar identidad', title: 'Marcar como verificado por vos', onclick: () => grLink(L.doc) }) : null,
      h('button', { class: 'btn small danger', type: 'button', text: 'Quitar', onclick: grUnlink }));
    const linkInfo = L.verified
      ? h('div', { class: 'muted small', text: 'Asociado' + (L.linked_by ? ' por ' + L.linked_by : '') + (L.linked_at ? ' el ' + new Date(L.linked_at).toLocaleDateString('es-AR') : '') })
      : L.source === 'ai'
        ? h('div', { class: 'muted small', text: '🤖 Identificado por la IA' + (L.linked_at ? ' el ' + new Date(L.linked_at).toLocaleDateString('es-AR') : '') + ' con el documento que informo el cliente (detalle en las notas).' })
        : h('div', { class: 'warn-box', text: '⚠ Documento informado por el cliente por WhatsApp (automatico). Verifica su identidad antes de dar datos de la cuenta.' });
    const others = d.other_contacts && d.other_contacts.length ? h('div', { class: 'muted small', text: 'Otros telefonos de este cliente: ' + d.other_contacts.map((o) => '+' + o.phone).join(', ') }) : null;

    if (!d.profile) {
      return [h('div', { class: 'card lvl-bad' }, head('Cliente', 'bad'), kv('Documento', L.doc), kv('Nombre', L.name || '-'),
        h('div', { class: 'alert', text: d.error || 'No se pudo leer la ficha.' }), linkInfo, actions)];
    }
    const P = d.profile, c = P.cliente, cu = P.cuenta;
    // Varias empresas de Gestion Real: si el cliente esta en mas de una, todo se marca con su empresa
    const multiEmp = (P.empresas || []).length > 1;
    const empTxt = (P.empresas || []).map((e) => e.name + ' (nro. ' + (e.number || e.id) + (e.status_label ? ', ' + e.status_label : '') + ')').join(' · ');
    const out = [];
    if (switcher) out.push(switcher);
    // Soporte no recibe importes: solo un aviso si el cliente tiene deuda
    const debtNote = view === 'support' && cu.has_debt
      ? h('div', { class: 'warn-box', text: 'Tiene deuda' + (cu.overdue_qty ? ` (${cu.overdue_qty} factura${cu.overdue_qty > 1 ? 's' : ''} vencida${cu.overdue_qty > 1 ? 's' : ''})` : '') + '. Consultas de pago: derivar a Administracion.' }) : null;
    out.push(h('div', { class: 'card lvl-' + c.level },
      head('Cliente', c.level),
      h('div', { class: 'gr-name' }, h('b', { text: c.name }), pill(c.status_label, c.level)),
      kv(c.doc_label, c.doc),
      multiEmp ? kv('Cliente de', empTxt) : kv('Nro. cliente', c.number || c.id),
      !multiEmp && (S.grConf.empresas || []).length > 1 ? kv('Empresa', c.empresa || '-') : null,
      kv('Domicilio', c.address || '-'), kv('Localidad', c.city || '-'),
      view !== 'support' ? kv('Debito automatico', c.debito_automatico) : null,
      debtNote, linkInfo, others, actions,
      h('div', { class: 'muted small' + (G.loading ? ' gr-updating' : ''), text: G.loading ? 'Actualizando datos de Gestion Real…' : 'Datos de Gestion Real · ' + new Date(P.fetched_at).toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit' }) })));

    // Cuenta: deuda total y UN solo boton con el link que paga el saldo total (payments_url_saldos).
    // Cliente de varias empresas: una cuenta por empresa (cada una con su deuda y su link).
    const cuentaCard = (cu, title) => {
      const invs = cu.invoices || [];   // soporte no recibe facturas
      const unpaid = invs.filter((f) => f.saldo > 0);
      const pt = cu.pay_total || {};
      const payMain = pt.mercadopago || pt.siro || pt.pagofacil || pt.macro || null;
      const payName = { mercadopago: 'Mercado Pago', siro: 'Siro', pagofacil: 'Pago Facil', macro: 'Macro' };
      const sendPay = (url) => toComposer(`Te paso el link para pagar tu saldo ${cu.empresa && multiEmp ? 'de ' + cu.empresa + ' ' : 'total '}de ${money(cu.debt)}: ${url}`);
      const invRow = (f) => h('div', { class: 'gr-inv' + (f.vencida ? ' overdue' : '') },
        h('div', { class: 'gr-inv-top' }, h('b', { text: f.numero }), h('span', { text: money(f.saldo > 0 ? f.saldo : f.importe) })),
        h('div', { class: 'gr-inv-sub' }, h('span', { class: 'muted small', text: 'Vence ' + fmtD(f.fecha_vto) + (f.vencida ? ' · VENCIDA' : f.saldo > 0 ? '' : ' · Pagada') }),
          f.url_pdf ? h('a', { class: 'small', href: f.url_pdf, target: '_blank', rel: 'noopener noreferrer', text: 'PDF' }) : null));
      return h('div', { class: 'card lvl-' + cu.level },
        head(title, cu.level),
        h('div', { class: 'gr-debt' }, h('span', { class: 'muted', text: 'Deuda total' }), h('b', { class: 'lvl-text-' + cu.level, text: money(cu.debt) })),
        cu.debt > 0.009 ? kv('Facturas impagas', String(cu.invoices_qty) + (cu.overdue_qty ? ` (${cu.overdue_qty} vencida${cu.overdue_qty > 1 ? 's' : ''})` : '')) : h('div', { class: 'muted small', text: 'Sin deuda.' }),
        cu.debt > 0.009 && payMain ? h('button', { class: 'btn primary gr-pay', type: 'button', text: 'Enviar link de pago',
          title: 'Pega en el mensaje el link para pagar el saldo total (' + money(cu.debt) + ')', onclick: () => sendPay(pt.mercadopago || payMain) }) : null,
        cu.debt > 0.009 && !payMain ? h('div', { class: 'muted small', text: 'Gestion Real no devolvio link de pago del saldo total.' }) : null,
        cu.debt > 0.009 && payMain && cu.pay_total_source === 'factura' ? h('div', { class: 'muted small', text: 'Link de la unica factura impaga.' }) : null,
        Object.keys(pt).length > 1 && cu.debt > 0.009 ? h('details', { class: 'gr-more' }, h('summary', { text: 'Otros medios de pago' }),
          h('div', { class: 'row-btns' }, ...Object.keys(pt).filter((k) => pt[k] !== (pt.mercadopago || payMain)).map((k) => h('button', { class: 'btn small', type: 'button', text: payName[k] || k, onclick: () => sendPay(pt[k]) })))) : null,
        unpaid.length ? h('details', { class: 'gr-more' }, h('summary', { text: 'Ver facturas impagas (' + unpaid.length + ')' }), ...unpaid.map(invRow)) : null);
    };
    if (view !== 'support') {
      if (multiEmp) {
        out.push(h('div', { class: 'gr-total muted small', text: 'Deuda total en las ' + P.cuentas.length + ' empresas: ' + money(cu.debt) }));
        P.cuentas.forEach((x) => out.push(cuentaCard(x, 'Cuenta · ' + x.empresa)));
      } else {
        out.push(cuentaCard(cu, 'Cuenta'));
      }
    }

    // Contratos y conexiones
    const copyChips = (label, list, what) => list.length ? h('div', { class: 'gr-chips' }, h('span', { class: 'muted small gr-lbl', text: label }),
      ...list.map((v) => h('button', { class: 'chip mono', type: 'button', title: 'Copiar ' + what, text: v, onclick: () => copy(v, what) }))) : null;
    // OLT Cloud: una caja por ONU (por SN; si la conexion no tiene SN, por alias)
    const dbm = (v) => (v == null ? '—' : v + ' dBm');
    // "Sin datos" NO es "sin servicio": nunca se muestra como falla
    const NO_FAULT = ' (no indica falla de servicio)';
    const onuBoxes = (x) => {
      const hasTarget = (x.onus || []).length || (x.aliases || [])[0];
      if (!oltOn()) return hasTarget ? [h('div', { class: 'muted small', text: 'OLT Cloud no esta configurado: sin estado del equipo.' })] : [];
      const keys = (x.onus || []).length ? x.onus.map((sn) => 'sn:' + sn.toUpperCase()) : ((x.aliases || [])[0] ? ['alias:' + x.aliases[0].toLowerCase()] : []);
      if (!keys.length) return [h('div', { class: 'muted small', text: 'Sin serie ni nombre para buscar el equipo en OLT Cloud' + NO_FAULT + '.' })];
      const st = G.onu && G.onu.convId === (S.cur && S.cur.id) ? G.onu : null;
      return keys.map((k) => {
        const o = st && st.items ? st.items[k] : null;
        if (!o) return h('div', { class: 'muted small' + (st && st.loading ? ' gr-updating' : '') }, st && st.loading ? 'Consultando OLT Cloud…' : (st && st.error ? 'OLT Cloud no respondio' + NO_FAULT + '.' : ''));
        if (o.error) return h('div', { class: 'muted small', text: 'OLT Cloud no respondio' + NO_FAULT + '.', title: o.error });
        if (!o.found) {
          const names = (o.tried || []).map((n) => '«' + n + '»').join(', ');
          return h('div', { class: 'muted small' },
            o.ambiguous ? h('div', { text: 'Hay varios equipos llamados «' + o.ambiguous + '» en OLT Cloud: no se elige ninguno.' }) : null,
            h('div', { text: 'Sin datos del equipo en OLT Cloud' + NO_FAULT + '.' }),
            h('div', { text: 'Buscado ' + [o.searched_sn || o.searched === 'sn' ? 'por serie' : '', names ? 'por nombre: ' + names : ''].filter(Boolean).join(' y ') + '.' }));
        }
        return h('div', { class: 'gr-onu lvl-' + (o.fiber_fault ? 'bad' : o.level) },
          o.fiber_fault ? h('div', { class: 'gr-fault', text: 'Falla de fibra: ' + o.fiber_fault }) : null,
          h('div', { class: 'gr-chips' }, h('span', { class: 'muted small gr-lbl', text: 'Equipo' }), pill(o.status_label, o.level), o.model ? h('span', { class: 'small', text: o.model }) : null,
            st && st.loading ? h('span', { class: 'muted small gr-updating', text: '' }) : null),
          h('div', { class: 'gr-signal' },
            h('div', null, h('span', { class: 'muted small', text: 'RX ONU' }), h('b', { text: dbm(o.device_rx) })),
            h('div', null, h('span', { class: 'muted small', text: 'TX ONU' }), h('b', { text: dbm(o.device_tx) })),
            h('div', null, h('span', { class: 'muted small', text: 'RX OLT' }), h('b', { text: dbm(o.olt_rx) })),
            h('div', null, h('span', { class: 'muted small', text: 'Temp.' }), h('b', { text: o.temperature == null ? '—' : o.temperature + ' °C' }))),
          o.no_reading ? h('div', { class: 'muted small', text: 'Sin lectura de potencia en OLT Cloud' + NO_FAULT + '.' }) : null,
          o.olt ? kv('OLT', o.olt) : null,
          (o.volt || o.current || o.distance) ? h('div', { class: 'muted small', text: [o.volt && 'Tension ' + o.volt + ' V', o.current && 'Corriente ' + o.current + ' mA', o.distance && 'Distancia ~' + Math.round(Number(o.distance)) + ' m'].filter(Boolean).join(' · ') }) : null,
          o.last_alarm ? kv('Ultima alarma', o.last_alarm + (o.last_disconnection ? ' (' + o.last_disconnection + ')' : '')) : (o.last_disconnection ? kv('Ultima caida', o.last_disconnection) : null),
          o.intermittency === 'si' ? h('div', { class: 'warn-box', text: 'OLT Cloud marca intermitencia en esta ONU.' }) : null,
          o.by === 'alias' && o.serial ? h('div', { class: 'gr-chips' }, h('span', { class: 'muted small gr-lbl', text: 'Serie OLT' }),
            h('button', { class: 'chip mono', type: 'button', title: 'Copiar serie', text: o.serial, onclick: () => copy(o.serial, 'Serie') }),
            h('span', { class: 'muted small', text: 'falta cargarla en Gestion Real' })) : null,
          (o.last_signal_update || o.by === 'alias') ? h('div', { class: 'muted small', text: [o.last_signal_update && 'Ultima medicion: ' + o.last_signal_update + (o.signal_age_days >= 1 ? ' (hace ' + o.signal_age_days + ' dia' + (o.signal_age_days > 1 ? 's' : '') + ')' : ''), o.by === 'alias' && 'encontrado por nombre' + (o.alias_used ? ' «' + o.alias_used + '»' : '')].filter(Boolean).join(' · ') }) : null);
      });
    };
    // Cableado: le llega un UTP desde la ONU del edificio; no tiene ONU propia (igual criterio que el servidor).
    const isWired = (k) => /cablead|\butp\b/i.test([...(k.plan || []), k.nombre || ''].join(' '));
    const cxEl = (x, wired) => h('div', { class: 'gr-cx' },
      x.estado ? h('div', { class: 'gr-chips' }, h('span', { class: 'muted small gr-lbl', text: 'Conexion' }), pill(x.estado.label, x.estado.level)) : null,
      copyChips('IP', x.ips, 'IP'),
      wired ? h('div', { class: 'muted small', text: 'Conexion cableada: le llega un cable UTP desde el equipo del edificio (no tiene ONU propia).' })
        : (x.onus || []).length ? copyChips('ONU', x.onus, 'serie de ONU') : h('div', { class: 'gr-chips' }, h('span', { class: 'muted small gr-lbl', text: 'ONU' }), h('span', { class: 'muted', text: '—', title: 'Sin serie de ONU en Gestion Real' })),
      (x.nodos || []).length ? kv('Nodo', x.nodos.join(', ')) : null,
      ...(wired ? [] : onuBoxes(x)),
      x.usuarios.length ? kv('Usuario', x.usuarios.join(', ')) : null,
      x.macs.length ? kv('MAC', x.macs.join(', ')) : null,
      x.grupos.length ? h('details', { class: 'gr-more' }, h('summary', { text: 'Detalle tecnico (' + x.grupos.map((g) => g.tipo).join(', ') + ')' }),
        ...x.grupos.map((g) => h('div', { class: 'gr-tech' }, h('b', { class: 'small', text: g.tipo + (g.count > 1 ? ` (${g.count})` : '') }), ...g.rows.map((r) => kv(r.label, r.value))))) : null);
    const sup = view === 'support';
    P.contratos.forEach((k) => {
      out.push(h('div', { class: 'card lvl-' + k.level },
        head('Contrato ' + k.id + (multiEmp ? ' · ' + k.empresa : ''), k.level),
        h('div', { class: 'gr-name' }, h('b', { text: k.nombre || 'Contrato' }), k.estado ? pill(k.estado, k.level) : (k.baja ? pill('Baja', 'bad') : null)),
        k.plan.length ? h('div', { class: 'gr-plan' }, ...k.plan.map((p) => h('span', { class: 'pill', text: p }))) : null,
        kv('Domicilio', [k.domicilio, k.localidad].filter(Boolean).join(', ') || '-'),
        // Soporte: sin fechas ni periodicidad (no le sirven)
        sup ? null : kv('Inicio', fmtD(k.inicio)), !sup && k.baja ? kv('Baja', fmtD(k.baja)) : null,
        !sup && k.periodicidad ? kv('Periodicidad', k.periodicidad + (k.autorenovable === true ? ' · autorenovable' : '')) : null,
        ...(view === 'billing' ? [] : k.conexiones.length ? k.conexiones.map((x) => cxEl(x, isWired(k))) : [h('div', { class: 'muted small', text: 'Sin conexiones registradas.' })])));
    });
    if (P.conexiones_sin_contrato.length) out.push(h('div', { class: 'card lvl-unknown' }, head('Otras conexiones', 'unknown'), ...P.conexiones_sin_contrato.map((x) => cxEl(x, false))));
    if (P.warnings.length) out.push(h('div', { class: 'card lvl-warn' }, head('Avisos', 'warn'), ...P.warnings.map((w) => h('div', { class: 'muted small', text: w }))));

    // Pagos / comprobantes / ordenes (bajo demanda)
    const tabs = view === 'support' ? [['orders', 'Ordenes de servicio']] : [['payments', 'Pagos'], ['invoices', 'Comprobantes'], ['orders', 'Ordenes']];
    const box = h('div', { class: 'card' }, h('h4', { text: 'Historial' }),
      h('div', { class: 'gr-tabs' }, ...tabs.map(([k, label]) => h('button', { type: 'button', class: 'chip' + (G.tab === k ? ' active' : ''), text: label, onclick: () => loadTab(k) }))));
    if (G.tab) {
      if (G.itemsLoading) box.append(h('div', { class: 'muted small', text: 'Cargando...' }));
      else if (G.itemsError) box.append(h('div', { class: 'alert', text: G.itemsError }));
      else if (G.items) {
        if (!G.items.length) box.append(h('div', { class: 'muted small', text: 'Sin registros.' }));
        G.items.slice(0, 15).forEach((x) => {
          const emp = x.empresa ? x.empresa + ' · ' : '';
          if (G.tab === 'payments') box.append(h('div', { class: 'gr-row' }, h('div', null, h('b', { text: fmtD(x.fecha) }), h('div', { class: 'muted small', text: emp + ([x.recaudador, x.observaciones].filter(Boolean).join(' · ') || x.numero) })), h('span', { text: money(x.total) })));
          if (G.tab === 'invoices') box.append(h('div', { class: 'gr-row' }, h('div', null, h('b', { text: x.numero }), h('div', { class: 'muted small', text: emp + 'Emitida ' + fmtD(x.fecha_emision) + (x.periodo_desde ? ' · Periodo ' + fmtD(x.periodo_desde) + ' a ' + fmtD(x.periodo_hasta) : '') })), h('span', { text: money(x.total) })));
          if (G.tab === 'orders') box.append(h('div', { class: 'gr-row' }, h('div', null, h('b', { text: '#' + x.id + ' · ' + fmtD(x.creado) }), h('div', { class: 'muted small', text: emp + (x.contrato ? 'Contrato ' + x.contrato + ' · ' : '') + (x.observaciones || '') })), pill(x.estado_label, x.level)));
        });
      }
      if (G.tab === 'orders') box.append(grOrderForm(P));
    }
    out.push(box);
    return out;
  }

  function grOrderForm(P) {
    if (!S.grConf.service_orders) return h('div', { class: 'muted small', text: 'Para crear ordenes desde el chat, configura GR_OS_GRUPO_ID en .env.' });
    const active = P.contratos.filter((k) => k.level !== 'bad');
    const list = active.length ? active : P.contratos;
    if (!list.length) return h('div', { class: 'muted small', text: 'El cliente no tiene contratos para generar una orden.' });
    if (!G.osOpen) return h('button', { class: 'btn small primary', type: 'button', text: '+ Nueva orden de servicio', onclick: () => { G.osOpen = true; renderInfo(); } });
    const multi = (P.empresas || []).length > 1;
    const sel = h('select', { 'aria-label': 'Contrato' }, ...list.map((k) => h('option', { value: k.key || k.id, text: `${k.id}${multi ? ' · ' + k.empresa : ''} · ${k.nombre || ''} ${k.domicilio ? '(' + k.domicilio + ')' : ''}` })));
    const obs = h('textarea', { rows: 3, maxlength: 1000, placeholder: 'Motivo / observaciones para el tecnico', 'aria-label': 'Observaciones' });
    const btn = h('button', { class: 'btn small primary', type: 'button', text: 'Crear orden', onclick: async () => {
      if (!obs.value.trim()) { toast('Escribi el motivo de la orden', true); return; }
      btn.disabled = true; btn.textContent = 'Creando y verificando...';
      try {
        const d = await api('POST', `conversations/${S.cur.id}/customer/orders`, { contrato_id: sel.value, observaciones: obs.value });
        G.items = d.items; G.osOpen = false; toast('Orden #' + d.order_id + ' creada'); renderInfo(); pollCurrent();
      } catch (e) { toast(e.message, true); btn.disabled = false; btn.textContent = 'Crear orden'; }
    } });
    return h('div', { class: 'gr-os' }, field('Contrato', sel), field('Observaciones', obs),
      h('div', { class: 'row-btns' }, btn, h('button', { class: 'btn small', type: 'button', text: 'Cancelar', onclick: () => { G.osOpen = false; renderInfo(); } })));
  }

  function renderInfo() {
    const c = S.cur;
    if (!c) { $.info.replaceChildren(h('div', { class: 'info-head', text: 'Ficha del cliente' }), h('div', { class: 'empty', text: 'Elegi una conversacion para ver los datos del cliente.' })); return; }
    const gr = grOn();
    const name = h('input', { type: 'text', value: c.contact_name || '', placeholder: c.push_name || 'Nombre del cliente', maxlength: 150, 'aria-label': 'Nombre' });
    const ref = gr ? null : h('input', { type: 'text', value: c.customer_ref || '', placeholder: 'Ej: 1234', maxlength: 64, 'aria-label': 'Numero de cliente' });
    const notes = h('textarea', { rows: 3, maxlength: 5000, placeholder: 'Datos utiles del cliente', 'aria-label': 'Notas del cliente' }); notes.value = c.contact_notes || '';
    const save = h('button', { class: 'btn primary small', type: 'button', text: 'Guardar datos', onclick: async () => {
      const body = { name: name.value, notes: notes.value };
      if (ref) body.customer_ref = ref.value;
      try { const d = await api('POST', `conversations/${c.id}/contact`, body); S.cur = d.conversation; renderHead(); renderInfo(); refreshList(true); toast('Datos guardados'); }
      catch (e) { toast(e.message, true); }
    } });
    const statusTxt = { open: 'Abierta', pending: 'Pendiente', resolved: 'Resuelta' }[c.status];
    const lvl = c.status === 'resolved' ? 'ok' : c.status === 'pending' ? 'warn' : 'unknown';
    const tagPick = h('div', { class: 'tag-pick' }, ...S.tags.map((t) => {
      const on = c.tags.some((x) => x.id === t.id);
      const b = h('button', { type: 'button', class: on ? 'on' : '', text: t.name, onclick: async () => {
        const ids = on ? c.tags.filter((x) => x.id !== t.id).map((x) => x.id) : [...c.tags.map((x) => x.id), t.id];
        try { const d = await api('POST', `conversations/${c.id}/tags`, { tag_ids: ids }); S.cur = d.conversation; renderInfo(); refreshList(true); } catch (e) { toast(e.message, true); }
      } });
      if (on) b.style.background = t.color;
      return b;
    }));
    const dep = h('select', { 'aria-label': 'Departamento', disabled: !isSup() && c.assigned_to !== null && c.assigned_to !== S.me.id, onchange: async () => {
      try { const d = await api('POST', `conversations/${c.id}/assign`, { operator_id: c.assigned_to, department_id: dep.value ? Number(dep.value) : null }); S.cur = d.conversation; renderInfo(); refreshList(true); } catch (e) { toast(e.message, true); }
    } }, h('option', { value: '', text: 'Sin departamento' }), ...S.departments.map((d) => h('option', { value: d.id, text: d.name })));
    dep.value = c.department_id ?? '';
    const copyBtn = h('button', { class: 'btn small', type: 'button', text: 'Copiar', onclick: () => copy('+' + c.phone, 'Telefono') });

    const cards = [
      h('div', { class: 'card profile' },
        avatar(c, 'lg'), h('b', { text: displayName(c) }),
        h('div', { class: 'muted', text: '+' + c.phone }), copyBtn,
        h('div', { class: 'field' }, h('label', { text: 'Nombre' }), name),
        ref ? h('div', { class: 'field' }, h('label', { text: 'Nro. de cliente (asociacion manual)' }), ref) : null,
        h('div', { class: 'field' }, h('label', { text: 'Notas del cliente' }), notes), save),
      ...(gr ? grCards() : []),
      h('div', { class: 'card lvl-' + lvl },
        h('h4', null, 'Conversacion', h('span', { class: 'dot ' + (lvl === 'ok' ? 'ok' : lvl === 'warn' ? 'warn' : '') })),
        kv('Estado', statusTxt), kv('Atiende', c.assignee_name || 'Sin asignar'), kv('Primer contacto', new Date(c.created_at).toLocaleDateString('es-AR')),
        kv('Mensajes', String(c.message_count ?? '-')),
        h('div', { class: 'field' }, h('label', { text: 'Departamento' }), dep),
        S.tags.length ? h('div', { class: 'field' }, h('label', { text: 'Etiquetas' }), tagPick) : h('div', { class: 'muted', text: 'Todavia no hay etiquetas (se crean desde Administracion).' })),
      ...S.integrations.filter((i) => !i.available).map((i) => h('div', { class: 'card gray lvl-unknown' },
        h('h4', null, i.label, h('span', { class: 'dot', title: 'Sin informacion' })),
        h('p', { text: 'No conectado todavia.' }), h('p', { text: INTEG_INFO[i.key] || '' }))),
    ];
    const scroll = $.info.scrollTop;
    $.info.replaceChildren(h('div', { class: 'info-head' }, 'Ficha del cliente', h('span', { style: 'flex:1' }), iconBtn('x', 'Cerrar', toggleInfo, 'only-narrow')), h('div', { class: 'cards' }, cards));
    $.info.scrollTop = scroll;
  }
  const kv = (k, v) => h('div', { class: 'kv' }, h('span', { text: k }), h('span', { text: v }));

  // ------------------------------------------------------------------ administracion
  async function openAdmin() {
    const body = h('div', { class: 'modal-body' });
    const tabsEl = h('div', { class: 'tabs' });
    const modal = h('div', { class: 'modal', role: 'dialog', 'aria-label': 'Administracion' },
      h('div', { class: 'modal-head' }, h('h3', { text: 'Administracion' }), iconBtn('x', 'Cerrar', () => ov.remove())), tabsEl, body);
    const ov = h('div', { class: 'overlay', onmousedown: (e) => { if (e.target === ov) ov.remove(); } }, modal);
    document.body.append(ov);
    const tabs = [['reports', 'Reportes', renderReportsAdmin], ['quick', 'Respuestas rapidas', renderQuickAdmin], ['ai', 'IA', renderAiAdmin], ['outages', 'Cortes', renderOutagesAdmin]];
    if (isAdmin()) tabs.push(['ops', 'Operadores', renderOpsAdmin], ['deps', 'Departamentos', renderDepsAdmin], ['tags', 'Etiquetas', renderTagsAdmin], ['sys', 'Estado y errores', renderSysAdmin]);
    const show = async (k) => {
      tabsEl.replaceChildren(...tabs.map(([key, label]) => h('button', { class: 'tab' + (key === k ? ' active' : ''), type: 'button', onclick: () => show(key), text: label })));
      body.replaceChildren(h('div', { class: 'muted', text: 'Cargando...' }));
      try { await tabs.find((t) => t[0] === k)[2](body, () => show(k)); } catch (e) { body.replaceChildren(h('div', { class: 'alert', text: e.message })); }
    };
    show(tabs[0][0]);
  }
  async function reloadCatalogs() {
    const [ops, deps, tags, q, integ] = await Promise.all(['operators', 'departments', 'tags', 'quick-replies', 'integrations'].map((p) => api('GET', p)));
    S.operators = ops.items; S.departments = deps.items; S.tags = tags.items; S.quick = q.items; S.integrations = integ.items; S.grConf = integ.gestion_real || {}; S.ai = integ.ai || {};
    fillFilters(); if (S.cur) { renderHead(); renderInfo(); if (G.convId !== S.cur.id) loadCustomer(); }
  }
  const field = (label, input) => h('div', { class: 'field' }, h('label', { text: label }), input);
  function renderQuickAdmin(body, reload) {
    const sc = h('input', { type: 'text', placeholder: 'saludo', maxlength: 40 }), ti = h('input', { type: 'text', placeholder: 'Titulo', maxlength: 120 });
    const tx = h('textarea', { rows: 3, placeholder: 'Texto. Variables: {nombre} {operador}' });
    body.replaceChildren(
      h('p', { class: 'muted', text: 'Se usan escribiendo "/" y el atajo en el chat. Variables disponibles: {nombre} (nombre del cliente) y {operador}.' }),
      h('div', { class: 'form-grid' }, field('Atajo', sc), field('Titulo', ti)), field('Texto', tx),
      h('button', { class: 'btn primary', type: 'button', text: 'Guardar respuesta', onclick: async () => { try { await api('POST', 'admin/quick-replies', { shortcut: sc.value, title: ti.value, body: tx.value }); await reloadCatalogs(); reload(); } catch (e) { toast(e.message, true); } } }),
      ...S.quick.map((r) => h('div', { class: 'rowline' }, h('div', { class: 'grow' }, h('b', { text: '/' + r.shortcut + ' · ' + r.title }), h('div', { class: 'muted', text: r.body })),
        h('button', { class: 'btn small danger', type: 'button', text: 'Borrar', onclick: async () => { await api('DELETE', 'admin/quick-replies/' + r.id); await reloadCatalogs(); reload(); } }))));
  }
  function renderOpsAdmin(body, reload) {
    const n = h('input', { type: 'text', placeholder: 'Nombre' }), e = h('input', { type: 'email', placeholder: 'email@empresa.com' }), p = h('input', { type: 'password', placeholder: 'Min. 10 caracteres', autocomplete: 'new-password' });
    const r = h('select', null, h('option', { value: 'operator', text: 'Operador' }), h('option', { value: 'supervisor', text: 'Supervisor' }), h('option', { value: 'admin', text: 'Administrador' }));
    const d = h('select', null, h('option', { value: '', text: 'Sin departamento' }), ...S.departments.map((x) => h('option', { value: x.id, text: x.name })));
    body.replaceChildren(
      h('div', { class: 'form-grid' }, field('Nombre', n), field('Email', e), field('Contrasena', p), field('Rol', r), field('Departamento', d)),
      h('button', { class: 'btn primary', type: 'button', text: 'Crear operador', onclick: async () => { try { await api('POST', 'admin/operators', { name: n.value, email: e.value, password: p.value, role: r.value, department_id: d.value || null }); await reloadCatalogs(); reload(); } catch (x) { toast(x.message, true); } } }),
      ...S.operators.map((o) => {
        const rs = h('select', { onchange: () => upd({ role: rs.value }) }, ...['operator', 'supervisor', 'admin'].map((v) => h('option', { value: v, text: { operator: 'Operador', supervisor: 'Supervisor', admin: 'Administrador' }[v] })));
        rs.value = o.role;
        const ds = h('select', { 'aria-label': 'Departamento de ' + o.name, onchange: () => upd({ department_id: ds.value ? Number(ds.value) : null }) },
          h('option', { value: '', text: 'Sin departamento' }), ...S.departments.map((x) => h('option', { value: x.id, text: x.name })));
        ds.value = o.department_id ?? '';
        const upd = async (patch) => { try { await api('POST', 'admin/operators/' + o.id, { name: o.name, ...patch }); await reloadCatalogs(); reload(); } catch (x) { toast(x.message, true); reload(); } };
        return h('div', { class: 'rowline' }, h('div', { class: 'grow' }, h('b', { text: o.name }), h('div', { class: 'muted', text: o.email + (o.is_active ? '' : ' · desactivado') })), ds, rs,
          h('button', { class: 'btn small', type: 'button', text: 'Cambiar clave', onclick: () => { const np = prompt('Nueva contrasena para ' + o.name + ' (min. 10 caracteres)'); if (np) upd({ password: np }); } }),
          h('button', { class: 'btn small ' + (o.is_active ? 'danger' : ''), type: 'button', text: o.is_active ? 'Desactivar' : 'Activar', onclick: () => upd({ is_active: o.is_active ? 0 : 1 }) }));
      }));
  }
  function renderDepsAdmin(body, reload) {
    const viewSel = (val, onchange) => { const s = h('select', { 'aria-label': 'Vista del panel del cliente', onchange }, ...Object.entries(VIEWS).map(([k, l]) => h('option', { value: k, text: 'Panel: ' + l }))); s.value = val || 'full'; return s; };
    const n = h('input', { type: 'text', placeholder: 'Ej: Soporte tecnico, Administracion' });
    const nv = viewSel('full');
    body.replaceChildren(h('div', { class: 'form-grid' }, field('Nuevo departamento', n), field('Vista del panel del cliente', nv)),
      h('button', { class: 'btn primary', type: 'button', text: 'Agregar', onclick: async () => { try { await api('POST', 'admin/departments', { name: n.value, panel_view: nv.value }); await reloadCatalogs(); reload(); } catch (x) { toast(x.message, true); } } }),
      h('p', { class: 'muted small', text: 'Completa: todo. Administracion: saldo, facturas, links de pago y contratos (sin datos tecnicos). Soporte: contratos con domicilio, conexiones (IP, usuario, MAC) y ordenes, sin importes. Admin y supervisores ven la completa y pueden cambiar de vista.' }),
      ...S.departments.map((x) => h('div', { class: 'rowline' }, h('div', { class: 'grow', text: x.name }),
        viewSel(x.panel_view, async (ev) => { try { await api('POST', 'admin/departments/' + x.id, { panel_view: ev.target.value }); await reloadCatalogs(); toast('Vista de ' + x.name + ': ' + VIEWS[ev.target.value]); } catch (err) { toast(err.message, true); reload(); } }),
        h('button', { class: 'btn small danger', type: 'button', text: 'Borrar', onclick: async () => { if (confirm('Borrar ' + x.name + '?')) { await api('DELETE', 'admin/departments/' + x.id); await reloadCatalogs(); reload(); } } }))));
  }
  function renderTagsAdmin(body, reload) {
    const n = h('input', { type: 'text', placeholder: 'Nombre de la etiqueta' }), c = h('input', { type: 'color', value: '#2f6fed', 'aria-label': 'Color' });
    body.replaceChildren(h('div', { class: 'form-grid' }, field('Nombre', n), field('Color', c)),
      h('button', { class: 'btn primary', type: 'button', text: 'Agregar', onclick: async () => { try { await api('POST', 'admin/tags', { name: n.value, color: c.value }); await reloadCatalogs(); reload(); } catch (x) { toast(x.message, true); } } }),
      ...S.tags.map((t) => { const sw = h('span', { class: 'tag', text: t.name }); sw.style.background = t.color; return h('div', { class: 'rowline' }, h('div', { class: 'grow' }, sw), h('button', { class: 'btn small danger', type: 'button', text: 'Borrar', onclick: async () => { await api('DELETE', 'admin/tags/' + t.id); await reloadCatalogs(); reload(); } })); }));
  }
  // ---- IA: configuracion, base de conocimiento, prueba y consumo
  const AIT = { history: [], state: {}, phone: '', busy: false };
  async function renderAiAdmin(body, reload) {
    const [cfg, docs] = await Promise.all([api('GET', 'admin/ai'), api('GET', 'admin/ai/docs')]);
    const st = cfg.status, set = cfg.settings, canEdit = cfg.can_edit_settings;
    const num = (n) => Number(n || 0).toLocaleString('es-AR');
    const when = (iso) => iso ? new Date(iso).toLocaleString('es-AR', { dateStyle: 'short', timeStyle: 'short' }) : '-';

    // Estado
    const workerOk = st.worker_age !== null && st.worker_age < 150;
    const stateCard = h('div', { class: 'card' }, h('h4', { text: 'Estado' }),
      kv('IA', set.enabled ? (st.configured ? 'Encendida' : 'Encendida, pero falta la clave (AI_API_KEY en .env)') : 'Apagada'),
      kv('Modelo', st.model + (st.configured ? '' : ' (sin clave)')),
      kv('Servicio de respuestas', workerOk ? 'Activo' : (st.worker_seen ? 'Sin senal desde ' + when(st.worker_seen) : 'No instalado')),
      !workerOk && set.enabled ? h('div', { class: 'alert', text: 'El servicio bin/ai-worker.php no esta corriendo: las respuestas salen igual por el cron, pero con hasta 1 minuto de demora. Ver docs/IA.md.' }) : null,
      kv('Conversaciones atendidas por la IA ahora', num(st.handling)),
      kv('Ultimas 24 h', num(st.usage_24h.calls) + ' respuestas · ' + num(st.usage_24h.prompt_tokens + st.usage_24h.completion_tokens) + ' tokens' + (st.usage_24h.errors ? ' · ' + st.usage_24h.errors + ' con error' : '')),
      kv('Ultimos 30 dias', num(st.usage_30d.calls) + ' respuestas · ' + num(st.usage_30d.prompt_tokens + st.usage_30d.completion_tokens) + ' tokens'),
      st.last_error ? h('div', { class: 'alert', text: 'Ultimo error: ' + st.last_error }) : null);

    // Configuracion
    const en = h('input', { type: 'checkbox', checked: set.enabled, disabled: !canEdit });
    const co = h('input', { type: 'text', value: set.company, maxlength: 120, placeholder: 'Ej: Velonet', disabled: !canEdit });
    const ins = h('textarea', { rows: 6, maxlength: 8000, disabled: !canEdit, placeholder: 'Ej: Nuestro horario es de lunes a viernes de 8 a 20. Si preguntan por television, decir que no ofrecemos ese servicio. Firmar como "Vero, asistente de Velonet".' });
    ins.value = set.instructions;
    const re = h('select', { disabled: !canEdit }, ...[['low', 'Bajo (mas rapido, recomendado)'], ['medium', 'Medio'], ['high', 'Alto (mas lento)']].map(([v, t]) => h('option', { value: v, text: t })));
    re.value = set.reasoning;
    const hu = h('input', { type: 'checkbox', checked: set.human !== false, disabled: !canEdit });
    const ht = h('input', { type: 'checkbox', checked: set.human_typos !== false, disabled: !canEdit });
    const depSel = (val) => { const x = h('select', { disabled: !canEdit }, h('option', { value: '', text: 'Sin departamento' }), ...S.departments.map((d) => h('option', { value: d.id, text: d.name }))); x.value = val ?? ''; return x; };
    const ds = depSel(set.dept_support), db = depSel(set.dept_billing), dv = depSel(set.dept_sales);
    const cfgCard = h('div', { class: 'card' }, h('h4', { text: 'Configuracion' }),
      h('label', { class: 'switch' }, en, h('span', { text: 'Responder con IA las conversaciones nuevas y las que no tiene ningun operador' })),
      h('div', { class: 'form-grid' }, field('Nombre de la empresa', co), field('Razonamiento', re)),
      field('Instrucciones de la empresa (tono, horarios, reglas propias)', ins),
      h('label', { class: 'switch' }, hu, h('span', { text: 'Modo humano: marca como leido un momento despues, muestra "escribiendo..." segun el largo y parte las respuestas largas en varios mensajes' })),
      h('label', { class: 'switch' }, ht, h('span', { text: 'Pequenas imperfecciones al escribir (a veces sin punto final, alguna tilde olvidada o un error de tipeo menor; nunca en numeros, links ni nombres)' })),
      h('p', { class: 'muted small', text: 'Ayuda a que WhatsApp no tome la cuenta como un robot. Las respuestas tardan unos segundos mas.' }),
      h('p', { class: 'muted small', text: 'Cuando la IA deriva a una persona, la conversacion pasa a este departamento:' }),
      h('div', { class: 'form-grid' }, field('Soporte tecnico', ds), field('Administracion / pagos', db), field('Ventas / altas', dv)),
      canEdit ? h('button', { class: 'btn primary', type: 'button', text: 'Guardar configuracion', onclick: async () => {
        try {
          await api('POST', 'admin/ai', { enabled: en.checked, company: co.value, instructions: ins.value, reasoning: re.value, dept_support: ds.value || null, dept_billing: db.value || null, dept_sales: dv.value || null, human: hu.checked, human_typos: ht.checked });
          await reloadCatalogs(); toast('Configuracion guardada'); reload();
        } catch (e) { toast(e.message, true); }
      } }) : h('p', { class: 'muted small', text: 'Solo un administrador puede cambiar la configuracion.' }));

    // Horario de atencion
    const hrs = cfg.hours || { enabled: false, days: {}, closed: [], message: '' };
    const DAYS = [[1, 'Lunes'], [2, 'Martes'], [3, 'Miercoles'], [4, 'Jueves'], [5, 'Viernes'], [6, 'Sabado'], [0, 'Domingo']];
    const hEn = h('input', { type: 'checkbox', checked: !!hrs.enabled, disabled: !canEdit });
    const tIn = (v) => h('input', { type: 'time', value: v || '', disabled: !canEdit });
    const rows = {};
    const dayRows = DAYS.map(([d, name]) => {
      const r = (hrs.days && (hrs.days[d] || hrs.days[String(d)])) || [];
      const open = h('input', { type: 'checkbox', checked: r.length > 0, disabled: !canEdit });
      const a1 = tIn(r[0] && r[0][0]), b1 = tIn(r[0] && r[0][1]), a2 = tIn(r[1] && r[1][0]), b2 = tIn(r[1] && r[1][1]);
      const sync = () => { [a1, b1, a2, b2].forEach((x) => { x.disabled = !canEdit || !open.checked; }); };
      open.addEventListener('change', () => { if (open.checked && !a1.value) { a1.value = '08:00'; b1.value = '20:00'; } sync(); });
      sync();
      rows[d] = { open, a1, b1, a2, b2 };
      return h('div', { class: 'hours-row' }, h('label', { class: 'switch' }, open, h('span', { text: name })),
        a1, h('span', { class: 'muted small', text: 'a' }), b1, h('span', { class: 'muted small', text: 'y' }), a2, h('span', { class: 'muted small', text: 'a' }), b2);
    });
    const copyWeek = canEdit ? h('button', { class: 'btn small', type: 'button', text: 'Copiar el lunes a martes-viernes', onclick: () => {
      const L = rows[1];
      [2, 3, 4, 5].forEach((d) => { const R = rows[d]; R.open.checked = L.open.checked; R.a1.value = L.a1.value; R.b1.value = L.b1.value; R.a2.value = L.a2.value; R.b2.value = L.b2.value; R.open.dispatchEvent(new Event('change')); });
    } }) : null;
    let closed = (hrs.closed || []).slice();
    const closedList = h('div', { class: 'hours-closed' });
    const fmtD = (c) => c.slice(8, 10) + '/' + c.slice(5, 7) + '/' + c.slice(0, 4);
    const drawClosed = () => closedList.replaceChildren(...(closed.length ? closed.map((c) => h('span', { class: 'pill' }, fmtD(c), canEdit ? h('button', { class: 'pill-x', type: 'button', title: 'Quitar', text: '×', onclick: () => { closed = closed.filter((x) => x !== c); drawClosed(); } }) : null)) : [h('span', { class: 'muted small', text: 'Sin fechas cargadas.' })]));
    drawClosed();
    const cd = h('input', { type: 'date', disabled: !canEdit });
    const addClosed = canEdit ? h('button', { class: 'btn small', type: 'button', text: 'Agregar fecha', onclick: () => { if (cd.value && !closed.includes(cd.value)) { closed.push(cd.value); closed.sort(); drawClosed(); } cd.value = ''; } }) : null;
    const hMsg = h('textarea', { rows: 7, maxlength: 2000, disabled: !canEdit });
    hMsg.value = hrs.message || '';
    const hoursCard = h('div', { class: 'card' }, h('h4', { text: 'Horario de atencion' }),
      h('label', { class: 'switch' }, hEn, h('span', { text: 'Usar horario de atencion: fuera de este horario, cuando la IA pase el chat a una persona, el cliente recibe el aviso de abajo' })),
      hrs.enabled ? h('p', { class: 'muted small', text: cfg.hours_open_now ? 'Ahora: dentro del horario (hay personas atendiendo).' : 'Ahora: fuera de horario. Si la IA deriva, el cliente recibe: "' + cfg.hours_closed_preview + '"' }) : null,
      h('p', { class: 'muted small', text: 'Hora de Argentina. Hasta dos franjas por dia (por ejemplo 08:00 a 12:00 y 16:00 a 20:00). La IA sigue respondiendo las 24 horas; el horario solo define cuando hay personas.' }),
      ...dayRows, copyWeek,
      h('h5', { text: 'Dias cerrados (feriados)' }), closedList, h('div', { class: 'row-btns' }, cd, addClosed),
      field('Mensaje fuera de horario ({proximo} se reemplaza por "manana a las 08:00", "el lunes a las 08:00", etc.). Podes cargar varias versiones separadas por una linea con ---: se elige una al azar', hMsg),
      canEdit ? h('button', { class: 'btn primary', type: 'button', text: 'Guardar horario', onclick: async () => {
        const days = {};
        DAYS.forEach(([d]) => { const R = rows[d]; days[d] = R.open.checked ? [[R.a1.value, R.b1.value], [R.a2.value, R.b2.value]].filter((x) => x[0] || x[1]) : []; });
        try { await api('POST', 'admin/ai', { hours: { enabled: hEn.checked, days, closed, message: hMsg.value } }); toast('Horario guardado'); reload(); } catch (e) { toast(e.message, true); }
      } }) : null);

    // Base de conocimiento
    const editor = h('div', { class: 'kb-editor', hidden: true });
    const openEditor = async (doc) => {
      let full = null;
      if (doc) { try { full = (await api('GET', 'admin/ai/docs/' + doc.id)).document; } catch (e) { toast(e.message, true); return; } }
      const ti = h('input', { type: 'text', maxlength: 200, placeholder: 'Ej: Planes y precios', value: full ? full.title : '' });
      const tx = h('textarea', { rows: 14, placeholder: 'Pega o escribi el contenido. Separa los temas con una linea en blanco.' });
      tx.value = full ? full.content : '';
      const fi = h('input', { type: 'file', accept: '.txt,.md,.csv,.docx,.pdf' });
      const count = h('span', { class: 'muted small' });
      const upd = () => { count.textContent = num(tx.value.length) + ' caracteres'; };
      tx.addEventListener('input', upd); upd();
      const save = async () => {
        try {
          if (full) await api('POST', 'admin/ai/docs/' + full.id, { title: ti.value, content: tx.value });
          else if (fi.files[0]) { const fd = new FormData(); fd.append('title', ti.value); fd.append('file', fi.files[0]); await api('POST', 'admin/ai/docs', fd); }
          else await api('POST', 'admin/ai/docs', { title: ti.value, content: tx.value });
          toast('Documento guardado'); reload();
        } catch (e) { toast(e.message, true); }
      };
      editor.replaceChildren(h('h4', { text: full ? 'Editar documento' : 'Nuevo documento' }), field('Titulo', ti),
        full ? null : field('Subir archivo (.txt, .md, .csv, .docx, .pdf) o pegar el texto abajo', fi),
        field('Contenido', tx), count,
        full && full.source_name ? h('p', { class: 'muted small', text: 'Creado a partir del archivo ' + full.source_name }) : null,
        h('div', { class: 'row-btns' }, h('button', { class: 'btn primary', type: 'button', text: 'Guardar', onclick: save }), h('button', { class: 'btn', type: 'button', text: 'Cancelar', onclick: () => { editor.hidden = true; } })));
      editor.hidden = false; editor.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); ti.focus();
    };
    const activeChars = docs.items.filter((d) => d.is_active).reduce((a, d) => a + d.chars, 0);
    const kbCard = h('div', { class: 'card' }, h('div', { class: 'card-head' }, h('h4', { text: 'Base de conocimiento' }), h('button', { class: 'btn small primary', type: 'button', text: '+ Nuevo documento', onclick: () => openEditor(null) })),
      h('p', { class: 'muted small', text: 'La IA usa los documentos activos para responder: planes y precios, horarios, medios de pago, zonas de cobertura, pasos para problemas comunes. Escribilos claros y concretos. '
        + (activeChars <= docs.inline_limit ? 'Hoy son ' + num(activeChars) + ' caracteres activos: la IA los lee completos en cada respuesta.' : 'Hoy son ' + num(activeChars) + ' caracteres activos: la IA busca en ellos los fragmentos que necesita.') }),
      editor,
      docs.items.length ? null : h('div', { class: 'muted', text: 'Todavia no hay documentos.' }),
      ...docs.items.map((d) => h('div', { class: 'rowline' + (d.is_active ? '' : ' off') },
        h('div', { class: 'grow' }, h('b', { text: d.title }), h('div', { class: 'muted small', text: num(d.chars) + ' caracteres · ' + when(d.updated_at) + (d.updated_by ? ' · ' + d.updated_by : '') + (d.source_name ? ' · ' + d.source_name : '') })),
        h('span', { class: 'pill ' + (d.is_active ? 'lvl-ok' : ''), text: d.is_active ? 'Activo' : 'Inactivo' }),
        h('button', { class: 'btn small', type: 'button', text: 'Ver / editar', onclick: () => openEditor(d) }),
        h('button', { class: 'btn small', type: 'button', text: d.is_active ? 'Desactivar' : 'Activar', onclick: async () => { try { await api('POST', 'admin/ai/docs/' + d.id, { is_active: d.is_active ? 0 : 1 }); reload(); } catch (e) { toast(e.message, true); } } }),
        h('button', { class: 'btn small danger', type: 'button', text: 'Eliminar', onclick: async () => { if (!confirm('Eliminar "' + d.title + '"? No se puede deshacer.')) return; try { await api('DELETE', 'admin/ai/docs/' + d.id); reload(); } catch (e) { toast(e.message, true); } } }))));

    // Probar
    const log = h('div', { class: 'ai-test-log' });
    const info = h('div', { class: 'muted small' });
    const inp = h('textarea', { rows: 2, placeholder: 'Escribi como si fueras un cliente. Ej: hola, no tengo internet' });
    const ph = h('input', { type: 'text', value: AIT.phone, placeholder: 'Telefono simulado (opcional, ej: 5492302444555)', 'aria-label': 'Telefono simulado' });
    const draw = () => {
      log.replaceChildren(...(AIT.history.length ? AIT.history.map((m) => h('div', { class: 'ai-test-msg ' + m.role + (m.meta ? ' meta' : '') }, m.content)) : [h('div', { class: 'muted small', text: 'Probá la IA antes de encenderla: usa la base de conocimiento, Gestion Real y OLT Cloud de verdad, pero no envia nada por WhatsApp ni asocia telefonos.' })]));
      const c = AIT.state.customer;
      info.textContent = c ? 'Cliente identificado en la prueba: ' + c.name + ' (' + c.doc + ')' : 'Sin cliente identificado';
      log.scrollTop = log.scrollHeight;
    };
    const sendTest = async () => {
      const t = inp.value.trim(); if (!t || AIT.busy) return;
      AIT.busy = true; AIT.phone = ph.value.trim();
      AIT.history.push({ role: 'user', content: t }); inp.value = ''; draw();
      const wait = h('div', { class: 'ai-test-msg assistant meta', text: 'Pensando...' }); log.append(wait); log.scrollTop = log.scrollHeight;
      try {
        const d = await api('POST', 'admin/ai/test', { history: AIT.history.filter((m) => !m.meta), state: AIT.state, phone: AIT.phone });
        const extra = [];
        // Cierre ("gracias", "👍"): en el chat real no se envia nada, asi que tampoco queda en el historial de la prueba.
        if (d.silent) extra.push('No responde: el cliente solo agradece o se despide (en el chat real no se envia nada)');
        else AIT.history.push({ role: 'assistant', content: d.reply });
        if (d.tools.length) extra.push('Uso: ' + d.tools.join(', '));
        if (d.handoff) extra.push('Derivaria a ' + d.handoff.area + (d.handoff.summary ? ': ' + d.handoff.summary : ''));
        if (d.order) extra.push('Crearia una orden de servicio (en la prueba no se crea): ' + d.order);
        extra.push((d.ms / 1000).toFixed(1).replace('.', ',') + ' s · ' + num(d.usage.prompt_tokens + d.usage.completion_tokens) + ' tokens');
        AIT.history.push({ role: 'assistant', content: extra.join(' · '), meta: true });
        AIT.state = d.state || {};
      } catch (e) { AIT.history.push({ role: 'assistant', content: 'Error: ' + e.message, meta: true }); }
      AIT.busy = false; draw(); inp.focus();
    };
    inp.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendTest(); } });
    const testCard = h('div', { class: 'card' }, h('h4', { text: 'Probar la IA' }), log, info,
      h('div', { class: 'ai-test-input' }, inp, h('button', { class: 'btn primary', type: 'button', text: 'Enviar', onclick: sendTest })),
      h('div', { class: 'row-btns' }, ph, h('button', { class: 'btn small', type: 'button', text: 'Empezar de nuevo', onclick: () => { AIT.history = []; AIT.state = {}; draw(); } })));
    draw();

    body.replaceChildren(stateCard, cfgCard, hoursCard, kbCard, testCard);
  }
  // ---- Reportes
  const REP = { from: null, to: null };
  async function renderReportsAdmin(body, reload) {
    const iso = (d) => d.toLocaleDateString('en-CA', { timeZone: 'America/Argentina/Buenos_Aires' });
    if (!REP.to) { const t = new Date(); REP.to = iso(t); REP.from = iso(new Date(t.getTime() - 29 * 864e5)); }
    const q = 'from=' + REP.from + '&to=' + REP.to;
    const r = await api('GET', 'admin/reports?' + q);
    const num = (n) => Number(n || 0).toLocaleString('es-AR');
    const dur = (s) => s === null || s === undefined ? '-' : s < 60 ? s + ' s' : s < 3600 ? Math.round(s / 60) + ' min' : (s / 3600).toFixed(1).replace('.', ',') + ' h';
    const fi = h('input', { type: 'date', value: REP.from }), ti = h('input', { type: 'date', value: REP.to });
    const preset = (days, label) => h('button', { class: 'btn small', type: 'button', text: label, onclick: () => { const t = new Date(); REP.to = iso(t); REP.from = iso(new Date(t.getTime() - (days - 1) * 864e5)); reload(); } });
    const bar = h('div', { class: 'card' }, h('div', { class: 'row-btns' },
      field('Desde', fi), field('Hasta', ti),
      h('button', { class: 'btn primary', type: 'button', text: 'Ver', onclick: () => { REP.from = fi.value; REP.to = ti.value; reload(); } }),
      preset(1, 'Hoy'), preset(7, '7 dias'), preset(30, '30 dias'),
      h('a', { class: 'btn', href: 'api/admin/reports/csv?' + q, text: 'Descargar Excel (CSV)' })));

    const tile = (label, value, sub) => h('div', { class: 'kpi' }, h('div', { class: 'kpi-v', text: value }), h('div', { class: 'kpi-l', text: label }), sub ? h('div', { class: 'muted small', text: sub }) : null);
    const m = r.messages, e = r.episodes, f = r.first_response;
    const msgCard = h('div', { class: 'card' }, h('h4', { text: 'Mensajes' }), h('div', { class: 'kpis' },
      tile('Recibidos', num(m.received)), tile('Enviados por operadores', num(m.sent_operators)), tile('Enviados por la IA', num(m.sent_ai)),
      tile('Total enviados', num(m.sent_operators + m.sent_ai))));
    const areas = Object.entries(e.handoff_areas || {}).map(([k, v]) => k + ' ' + v).join(' · ');
    const epCard = h('div', { class: 'card' }, h('h4', { text: 'Atenciones' }),
      h('p', { class: 'muted small', text: 'Una atencion empieza cada vez que un cliente escribe (aunque sea el mismo numero) y termina cuando un operador la resuelve o despues de ' + r.idle_hours + ' h sin mensajes. Las conversaciones no se cierran: es solo para el reporte.' }),
      h('div', { class: 'kpis' },
        tile('Atenciones', num(e.total), e.open ? num(e.open) + ' en curso' : null),
        tile('Resueltas por la IA', num(e.ai_resolved), e.ai_pct !== null ? e.ai_pct.toString().replace('.', ',') + '% de las terminadas' : null),
        tile('Derivadas por la IA', num(e.handoff), areas || null),
        tile('Atendidas por operadores', num(e.operator)),
        tile('Sin respuesta', num(e.no_reply))),
      e.estimated ? h('p', { class: 'muted small', text: num(e.estimated) + ' atenciones de este rango son estimadas a partir del historial anterior al registro de atenciones.' }) : null);
    const frCard = h('div', { class: 'card' }, h('h4', { text: 'Tiempo de primera respuesta' }), h('div', { class: 'kpis' },
      tile('Promedio general', dur(f.avg_s)), tile('Cuando responde la IA', dur(f.avg_ai_s)), tile('Cuando responde un operador', dur(f.avg_operator_s)), tile('La mas lenta', dur(f.max_s))));

    const max = Math.max(1, ...r.days.map((d) => d.received + d.sent_operators + d.sent_ai));
    const dayRows = r.days.slice().reverse().map((d) => h('tr', null,
      h('td', { text: new Date(d.date + 'T12:00:00').toLocaleDateString('es-AR', { weekday: 'short', day: '2-digit', month: '2-digit' }) }),
      h('td', { class: 'n', text: num(d.received) }), h('td', { class: 'n', text: num(d.sent_operators) }), h('td', { class: 'n', text: num(d.sent_ai) }),
      h('td', { class: 'n', text: num(d.episodes) }), h('td', { class: 'n', text: num(d.ai_resolved) }), h('td', { class: 'n', text: num(d.handoff) }),
      h('td', null, h('div', { class: 'rbar' }, h('span', { class: 'in', style: 'width:' + (d.received * 100 / max) + '%' }), h('span', { class: 'op', style: 'width:' + (d.sent_operators * 100 / max) + '%' }), h('span', { class: 'ai', style: 'width:' + (d.sent_ai * 100 / max) + '%' })))));
    const dayCard = h('div', { class: 'card' }, h('h4', { text: 'Por dia' }),
      r.days.length ? h('div', { class: 'rtable-wrap' }, h('table', { class: 'rtable' },
        h('thead', null, h('tr', null, ...['Dia', 'Recibidos', 'Env. operadores', 'Env. IA', 'Atenciones', 'Resueltas IA', 'Derivadas', ''].map((t) => h('th', { text: t })))),
        h('tbody', null, ...dayRows))) : h('div', { class: 'muted', text: 'Sin datos en este rango.' }),
      h('div', { class: 'muted small rlegend' }, h('span', { class: 'dot in' }), 'Recibidos ', h('span', { class: 'dot op' }), 'Operadores ', h('span', { class: 'dot ai' }), 'IA'));
    const opCard = h('div', { class: 'card' }, h('h4', { text: 'Por operador' }),
      r.operators.length ? h('table', { class: 'rtable' },
        h('thead', null, h('tr', null, ...['Operador', 'Mensajes enviados', 'Conversaciones', 'Atenciones resueltas'].map((t) => h('th', { text: t })))),
        h('tbody', null, ...r.operators.map((o) => h('tr', null, h('td', { text: o.name }), h('td', { class: 'n', text: num(o.sent) }), h('td', { class: 'n', text: num(o.conversations) }), h('td', { class: 'n', text: num(o.resolved) })))))
        : h('div', { class: 'muted', text: 'Ningun operador respondio en este rango.' }));
    body.replaceChildren(bar, msgCard, epCard, frCard, dayCard, opCard);
  }

  // ---- Cortes masivos (grupo interno de soporte)
  async function renderOutagesAdmin(body, reload) {
    const d = await api('GET', 'admin/outages');
    const when = (iso) => iso ? new Date(iso).toLocaleString('es-AR', { dateStyle: 'short', timeStyle: 'short' }) : '-';
    const act = async (fn) => { try { await fn(); reload(); } catch (e) { toast(e.message, true); } };

    // Grupo
    const gInfo = h('div', { class: 'muted small', text: d.group ? 'Grupo elegido: ' + d.group : 'Todavia no hay grupo elegido: los cortes solo se pueden cargar a mano.' });
    const gBox = h('div', { class: 'row-btns' });
    const loadGroups = async () => {
      gBox.replaceChildren(h('span', { class: 'muted small', text: 'Buscando grupos...' }));
      try {
        const g = await api('GET', 'admin/outages/groups');
        const sel = h('select', null, h('option', { value: '', text: 'Ninguno' }), ...g.items.map((x) => h('option', { value: x.jid, text: (x.name || x.jid) + (x.last_message_at ? ' (ultimo mensaje ' + when(x.last_message_at) + ')' : '') })));
        sel.value = d.group || '';
        gBox.replaceChildren(...[sel, h('button', { class: 'btn primary small', type: 'button', text: 'Guardar grupo', onclick: () => act(() => api('POST', 'admin/outages/group', { jid: sel.value })) }),
          g.error ? h('span', { class: 'muted small', text: g.error }) : null,
          !g.items.length ? h('span', { class: 'muted small', text: 'No aparece ningun grupo: agrega el numero de la IA al grupo y escribi un mensaje ahi.' }) : null].filter(Boolean));
        const cur = g.items.find((x) => x.jid === d.group); if (cur && cur.name) gInfo.textContent = 'Grupo elegido: ' + cur.name;
      } catch (e) { gBox.replaceChildren(h('span', { class: 'alert', text: e.message })); }
    };
    gBox.append(h('button', { class: 'btn small', type: 'button', text: d.group ? 'Cambiar grupo' : 'Elegir grupo', onclick: loadGroups }));
    const groupCard = h('div', { class: 'card' }, h('h4', { text: 'Grupo de cortes' }),
      h('p', { class: 'muted small', text: 'Agrega el numero de WhatsApp del chat al grupo donde el equipo avisa los cortes y elegilo aca. La IA lee ese grupo (nunca escribe en el) y arma la lista de cortes: "vamos a trabajar en calle 5 esq 108" abre un corte, "listo" lo cierra. Para entender las direcciones usa la base de conocimiento.' }),
      gInfo, gBox);

    // Cargar a mano
    const zi = h('input', { type: 'text', maxlength: 255, placeholder: 'Zona. Ej: calle 5 esquina 108, General Pico' });
    const di = h('input', { type: 'text', maxlength: 500, placeholder: 'Detalle (opcional). Ej: se estima que vuelve 18 hs' });
    const form = h('div', { class: 'kb-editor', hidden: true }, field('Zona afectada', zi), field('Detalle', di),
      h('div', { class: 'row-btns' }, h('button', { class: 'btn primary', type: 'button', text: 'Guardar corte', onclick: () => act(() => api('POST', 'admin/outages', { zone: zi.value, detail: di.value })) }),
        h('button', { class: 'btn', type: 'button', text: 'Cancelar', onclick: () => { form.hidden = true; } })));

    const row = (o) => h('div', { class: 'rowline' },
      h('div', { class: 'grow' }, h('b', { text: o.zone }),
        h('div', { class: 'muted small', text: '#' + o.id + ' · ' + (o.status === 'active' ? 'Desde ' + when(o.started_at) : when(o.started_at) + ' a ' + when(o.resolved_at)) + (o.reported_by ? ' · ' + o.reported_by : '') + (o.source === 'manual' ? ' · cargado a mano' : '') + (o.resolved_by && o.status !== 'active' ? ' · cerro ' + o.resolved_by : '') }),
        o.detail ? h('div', { class: 'small', text: o.detail }) : null,
        o.source_text ? h('div', { class: 'muted small', text: '“' + o.source_text + '”' }) : null),
      o.status === 'active'
        ? h('button', { class: 'btn small primary', type: 'button', text: 'Resuelto', onclick: () => act(() => api('POST', 'admin/outages/' + o.id, { status: 'resolved' })) })
        : h('button', { class: 'btn small', type: 'button', text: 'Reabrir', onclick: () => act(() => api('POST', 'admin/outages/' + o.id, { status: 'active' })) }),
      h('button', { class: 'btn small', type: 'button', text: 'Editar', onclick: () => {
        const z = prompt('Zona afectada', o.zone); if (z === null) return;
        const dt = prompt('Detalle (opcional)', o.detail || ''); if (dt === null) return;
        act(() => api('POST', 'admin/outages/' + o.id, { zone: z, detail: dt }));
      } }),
      h('button', { class: 'btn small danger', type: 'button', text: 'Borrar', onclick: () => { if (confirm('Borrar este corte?')) act(() => api('DELETE', 'admin/outages/' + o.id)); } }));

    const activeCard = h('div', { class: 'card' },
      h('div', { class: 'card-head' }, h('h4', { text: 'Cortes activos (' + d.active.length + ')' }), h('button', { class: 'btn small primary', type: 'button', text: '+ Cargar corte', onclick: () => { form.hidden = false; zi.focus(); } })),
      form,
      d.active.length ? null : h('div', { class: 'muted', text: 'No hay cortes activos.' }),
      ...d.active.map(row));
    const resolvedCard = h('div', { class: 'card' }, h('h4', { text: 'Resueltos recientes' }),
      d.resolved.length ? null : h('div', { class: 'muted', text: 'Todavia no hay.' }), ...d.resolved.map(row));

    const label = { nuevo: 'Corte nuevo', resuelto: 'Cerro corte', actualizar: 'Actualizo corte', ignorar: 'Sin corte', ambiguo: 'No se entendio a que corte se refiere' };
    const msgCard = h('div', { class: 'card' }, h('h4', { text: 'Ultimos mensajes del grupo' }),
      d.messages.length ? null : h('div', { class: 'muted', text: 'Sin mensajes todavia.' }),
      ...d.messages.map((m) => h('div', { class: 'rowline' },
        h('div', { class: 'grow' }, h('div', { class: 'small', text: (m.sender || 'Alguien') + ': ' + m.body }), h('div', { class: 'muted small', text: when(m.sent_at) + (m.error ? ' · ' + m.error : '') })),
        h('span', { class: 'pill ' + (m.status === 'error' || m.action === 'ambiguo' ? 'lvl-warn' : m.action === 'nuevo' ? 'lvl-bad' : m.action === 'resuelto' ? 'lvl-ok' : ''),
          text: m.status === 'pending' || m.status === 'processing' ? 'Pendiente' : m.status === 'error' ? 'Error' : (label[m.action] || m.action) + (m.outage_id ? ' #' + m.outage_id : '') }))));

    body.replaceChildren(groupCard, activeCard, resolvedCard, msgCard);
  }
  async function renderSysAdmin(body) {
    const [st, er, au, hl] = await Promise.all([api('GET', 'whatsapp/status'), api('GET', 'admin/errors'), api('GET', 'admin/audit'), api('GET', 'admin/health').catch(() => null)]);
    const fmt = (s) => new Date(s.replace(' ', 'T') + 'Z').toLocaleString('es-AR');
    const healthCard = h('div', { class: 'card' });
    paintHealth(healthCard, hl);
    body.replaceChildren(
      healthCard,
      h('div', { class: 'card' }, h('h4', { text: 'WhatsApp (Evolution API)' }),
        kv('Estado de la conexion', st.error ? 'Sin respuesta' : st.state), st.error ? h('div', { class: 'alert', text: st.error }) : null,
        h('button', { class: 'btn primary', type: 'button', text: 'Vincular / administrar WhatsApp', onclick: openWaConnect }),
        kv('Eventos de webhook con error', String(er.webhooks_failed))),
      h('div', { class: 'card' }, h('h4', { text: 'Ultimos errores' }), ...(er.items.length ? er.items.slice(0, 25).map((x) => h('div', { class: 'rowline' }, h('span', { class: 'muted', text: fmt(x.created_at) }), h('b', { text: x.source }), h('span', { class: 'grow', text: x.message }))) : [h('div', { class: 'muted', text: 'Sin errores registrados.' })])),
      h('div', { class: 'card' }, h('h4', { text: 'Historial de acciones' }), ...au.items.slice(0, 40).map((x) => h('div', { class: 'rowline' }, h('span', { class: 'muted', text: fmt(x.created_at) }), h('b', { text: x.operator || 'sistema' }), h('span', { class: 'grow', text: x.action + (x.entity ? ` (${x.entity} ${x.entity_id ?? ''})` : '') })))));
  }

  /** Medidor de salud del numero: puntaje 0-100, semaforo y el detalle de cada senal con que conviene corregir. */
  function paintHealth(card, hl) {
    const lvlTxt = { ok: 'Bien', warn: 'Atencion', bad: 'Riesgo', na: 'Sin datos' };
    const refresh = h('button', { class: 'btn', type: 'button', text: 'Recalcular', onclick: async () => {
      refresh.disabled = true; refresh.textContent = 'Calculando...';
      try { paintHealth(card, await api('GET', 'admin/health?refresh=1')); } catch (e) { toast(e.message, true); refresh.disabled = false; refresh.textContent = 'Recalcular'; }
    } });
    if (!hl) {
      card.className = 'card lvl-unknown';
      card.replaceChildren(h('h4', { text: 'Salud de WhatsApp' }), h('div', { class: 'muted', text: 'No se pudo calcular.' }), refresh);
      return;
    }
    card.className = 'card health lvl-' + hl.level;
    const hist = (hl.history || []).map((x) => h('span', { class: 'hbar lvl-' + (x.s >= 80 ? 'ok' : x.s >= 55 ? 'warn' : 'bad'), title: x.d + ': ' + x.s, style: 'height:' + Math.max(8, x.s * 0.32) + 'px' }));
    card.replaceChildren(
      h('h4', { text: 'Salud de WhatsApp (estimada)' }),
      h('div', { class: 'health-top' },
        h('div', { class: 'health-score lvl-' + hl.level }, h('b', { text: String(hl.score) }), h('span', { text: '/100' })),
        h('div', { class: 'grow' }, h('div', { class: 'health-sum', text: hl.summary }),
          h('div', { class: 'muted small', text: 'Calculado ' + new Date(hl.at * 1000).toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit' }) + ' · se actualiza cada 10 minutos al abrir esta pantalla' })),
        hist.length > 1 ? h('div', { class: 'health-hist', title: 'Ultimos dias' }, ...hist) : null),
      ...hl.checks.map((c) => h('div', { class: 'health-row' },
        h('span', { class: 'pill lvl-' + c.level, text: lvlTxt[c.level] || c.level }),
        h('div', { class: 'grow' }, h('div', null, h('b', { text: c.label + ': ' }), c.value), c.tip ? h('div', { class: 'muted small', text: c.tip }) : null))),
      h('div', { class: 'muted small', text: 'WhatsApp no informa un puntaje real: esto resume las senales que se sabe que influyen en los bloqueos, con los datos del chat.' }),
      refresh);
  }

  // ------------------------------------------------------------------ vincular WhatsApp (QR / codigo)
  /** Asistente de conexion: elegir metodo -> escanear QR o ingresar codigo -> conectado. Solo administradores operan; el resto ve el estado. */
  function openWaConnect() {
    const can = isAdmin();
    const W = { startedAt: 0, dismissed: false, view: 'loading', method: 'qr', qr: null, qrKey: '', qrSeen: 0, qrN: 0, pairing: null, number: '', profile: null, instance: '', error: null, busy: false, confirmOut: false, wasLinking: false };
    let alive = true, timer = null;
    const body = h('div', { class: 'modal-body wc-body' });
    const steps = h('ol', { class: 'wc-steps', 'aria-label': 'Progreso' });
    const modal = h('div', { class: 'modal wc', role: 'dialog', 'aria-label': 'Conectar WhatsApp' },
      h('div', { class: 'modal-head' }, h('h3', { text: 'Conectar WhatsApp' }), iconBtn('x', 'Cerrar', close)), steps, body);
    const ov = h('div', { class: 'overlay', onmousedown: (e) => { if (e.target === ov) close(); } }, modal);
    const onEsc = (e) => { if (e.key === 'Escape' && !document.querySelector('.lightbox')) close(); };
    function close() { alive = false; clearTimeout(timer); clearInterval(W.tick); document.removeEventListener('keydown', onEsc); ov.remove(); refreshWa(); }
    document.addEventListener('keydown', onEsc);
    document.body.append(ov);

    const lastStep = () => (W.view === 'open' || W.view === 'done' ? 3 : ['qr', 'code', 'expired'].includes(W.view) ? 1 : 0);
    const nowSec = () => Math.floor((Date.now() - W.qrSeen) / 1000);
    // El primer QR de Baileys dura ~60 s y los siguientes ~20 s (es una estimacion visual; manda lo que informe Evolution).
    const qrLife = () => (W.qrN <= 1 ? 60 : 20);
    const fmtNum = (d) => (!d ? '' : /^549\d{10}$/.test(d) ? '+54 9 ' + d.slice(3, -4) + '-' + d.slice(-4) : '+' + d);
    /** Argentina: 10 digitos (area + numero) -> 549...; 54 + 10 digitos -> inserta el 9 de celular. Otros paises: tal cual. */
    function normNumber(raw) {
      let d = String(raw).replace(/\D+/g, '').replace(/^0+/, '');
      if (d.length === 10) d = '549' + d;
      else if (d.length === 12 && d.startsWith('54') && d[2] !== '9') d = '549' + d.slice(2);
      return d;
    }

    function paintSteps() {
      const cur = lastStep();
      steps.replaceChildren(...['Elegir metodo', 'Vincular telefono', 'Listo'].map((t, i) =>
        h('li', { class: 'wc-step' + (i < cur ? ' done' : i === cur ? ' cur' : '') }, h('span', { class: 'n', text: i < cur ? '✓' : String(i + 1) }), h('span', { class: 'l', text: t }))));
    }
    const phoneSteps = (code) => h('ol', { class: 'wc-how' },
      h('li', null, 'Abri ', h('b', { text: 'WhatsApp' }), ' en tu telefono.'),
      h('li', null, 'Android: menu ⋮ · iPhone: Ajustes → ', h('b', { text: 'Dispositivos vinculados' }), '.'),
      h('li', null, 'Toca ', h('b', { text: 'Vincular un dispositivo' }), '.'),
      code ? h('li', null, 'Elegi ', h('b', { text: 'Vincular con el numero de telefono' }), ' e ingresa el codigo.') : h('li', null, 'Apunta la camara a este QR.'));

    function render() {
      paintSteps();
      const v = W[W.view + 'View'] ? W[W.view + 'View']() : null;
      body.replaceChildren(v || h('div', { class: 'wc-center' }, h('div', { class: 'wc-spin' }), h('p', { class: 'muted', text: 'Consultando WhatsApp...' })));
      W.sig = sigOf();
      paintQrTimer();
    }
    const sigOf = () => JSON.stringify([W.view, W.qrKey, W.pairing, W.busy, W.confirmOut, W.profile, W.error, W.method]);
    const renderIfChanged = () => { if (alive && sigOf() !== W.sig) render(); };
    W.loadingView = () => null;
    W.errorView = () => h('div', { class: 'wc-center' },
      h('div', { class: 'alert', text: W.error }),
      h('p', { class: 'muted', text: 'Verifica que Evolution API este encendida y que EVOLUTION_URL, EVOLUTION_APIKEY y EVOLUTION_INSTANCE del .env sean correctos.' }),
      h('button', { class: 'btn primary', type: 'button', text: 'Reintentar', onclick: () => { W.view = 'loading'; render(); sync(true); } }));

    // ---- desconectado: elegir metodo
    W.idleView = () => {
      const seg = h('div', { class: 'wc-seg', role: 'tablist' },
        ...[['qr', 'Escanear QR'], ['code', 'Codigo de vinculacion']].map(([k, t]) =>
          h('button', { class: W.method === k ? 'on' : '', type: 'button', role: 'tab', 'aria-selected': String(W.method === k), text: t, onclick: () => { W.method = k; render(); } })));
      const head = h('div', { class: 'wc-hero' }, h('div', { class: 'wc-ico bad' }, icon('chat')), h('div', null, h('b', { text: 'WhatsApp desconectado' }), h('p', { class: 'muted', text: 'Los mensajes no entran ni salen hasta vincular un telefono.' })));
      if (!can) return h('div', null, head, h('div', { class: 'alert', text: 'Solo un administrador puede vincular el telefono. Avisale para que lo haga.' }));
      if (W.method === 'qr') {
        return h('div', { class: 'wc-stack' }, head, seg,
          h('div', { class: 'wc-grid' }, phoneSteps(false),
            h('div', { class: 'wc-ph' }, h('div', { class: 'wc-ph-qr' }), h('small', { class: 'muted', text: 'El QR aparece aca' }))),
          h('button', { class: 'btn primary wc-cta', type: 'button', disabled: W.busy, text: W.busy ? 'Generando...' : 'Generar codigo QR', onclick: () => startQr(false) }));
      }
      const inp = h('input', { type: 'tel', inputmode: 'numeric', autocomplete: 'off', placeholder: 'Ej: 2302 123456', value: W.number, 'aria-label': 'Numero de telefono', maxlength: '24' });
      const prev = h('div', { class: 'wc-prev muted' });
      const go = h('button', { class: 'btn primary wc-cta', type: 'button', text: 'Obtener codigo', onclick: () => startCode(normNumber(inp.value)) });
      const upd = () => {
        W.number = inp.value; const d = normNumber(inp.value); const ok = d.length >= 10 && d.length <= 15;
        go.disabled = !ok || W.busy; prev.textContent = d ? (ok ? 'Se vinculara el numero ' + fmtNum(d) : 'Faltan digitos del numero') : 'Ingresa el numero con codigo de area (sin 0 ni 15). Para otros paises, con codigo de pais.';
      };
      inp.addEventListener('input', upd);
      inp.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !go.disabled) go.click(); });
      setTimeout(() => { if (alive && inp.isConnected) inp.focus(); upd(); }, 0);
      return h('div', { class: 'wc-stack' }, head, seg,
        h('div', { class: 'field' }, h('label', { text: 'Numero del telefono que vas a vincular' }), inp, prev), phoneSteps(true), go);
    };

    // ---- QR vigente
    W.qrView = () => {
      const img = W.qr ? h('img', { class: 'wc-qr-img', src: W.qr, alt: 'Codigo QR para vincular WhatsApp', draggable: 'false' }) : h('div', { class: 'wc-spin' });
      W.qrBox = h('button', { class: 'wc-qr', type: 'button', title: 'Ampliar', 'aria-label': 'Ampliar codigo QR', onclick: () => W.qr && lightbox(W.qr) }, img);
      W.bar = h('div', { class: 'wc-bar' }, h('i', null));
      W.barTxt = h('small', { class: 'muted', 'aria-live': 'polite' });
      paintQrTimer();
      return h('div', { class: 'wc-grid wc-qrgrid' },
        h('div', { class: 'wc-qrcol' }, W.qrBox, W.bar, W.barTxt,
          h('div', { class: 'wc-actions' },
            h('button', { class: 'btn small', type: 'button', text: 'Ampliar', disabled: !W.qr, onclick: () => W.qr && lightbox(W.qr) }),
            h('button', { class: 'btn small', type: 'button', text: 'Generar nuevo', disabled: W.busy, onclick: () => startQr(true) }))),
        h('div', null, phoneSteps(false), h('p', { class: 'wc-wait' }, h('span', { class: 'wc-dots' }, h('i'), h('i'), h('i')), ' Esperando que escanees...'),
          h('button', { class: 'btn small', type: 'button', text: 'Cancelar', onclick: () => { W.view = 'idle'; W.qr = null; W.dismissed = true; render(); } })));
    };
    function paintQrTimer() {
      if (!W.bar || !W.bar.isConnected) return;
      const life = qrLife(), left = Math.max(0, life - nowSec());
      W.bar.firstChild.style.width = (W.qr ? Math.min(100, (left / life) * 100) : 0) + '%';
      W.bar.classList.toggle('low', left <= 5);
      W.qrBox.classList.toggle('stale', !!W.qr && left === 0);
      W.barTxt.textContent = !W.qr ? 'Generando el QR...' : left > 0 ? 'Se renueva solo en ' + left + ' s' : 'Renovando el QR...';
    }

    // ---- codigo de vinculacion
    W.codeView = () => {
      const chars = (W.pairing || '').replace(/[^A-Za-z0-9]/g, '').toUpperCase().split('');
      const boxes = chars.map((c, i) => { const b = h('span', { class: 'wc-ch', text: c }); b.style.animationDelay = (i * 70) + 'ms'; return [b, i === 3 ? h('span', { class: 'wc-sep', text: '–' }) : null]; });
      return h('div', { class: 'wc-stack wc-codeview' },
        h('p', { class: 'muted', text: 'Codigo para el numero ' + fmtNum(W.number) }),
        h('div', { class: 'wc-code', role: 'img', 'aria-label': 'Codigo ' + chars.join(' ') }, ...boxes.flat()),
        h('div', { class: 'wc-actions' },
          h('button', { class: 'btn primary', type: 'button', text: 'Copiar codigo', onclick: () => copyText(chars.join('')) }),
          h('button', { class: 'btn', type: 'button', text: 'Pedir otro', disabled: W.busy, onclick: () => startCode(W.number) })),
        phoneSteps(true),
        h('p', { class: 'wc-wait' }, h('span', { class: 'wc-dots' }, h('i'), h('i'), h('i')), ' Esperando que ingreses el codigo...'),
        h('button', { class: 'btn small', type: 'button', text: 'Cancelar', onclick: () => { W.view = 'idle'; W.dismissed = true; render(); } }));
    };
    async function copyText(t) {
      try { await navigator.clipboard.writeText(t); toast('Codigo copiado'); } catch (_) { toast('No se pudo copiar: seleccionalo a mano', true); }
    }

    W.expiredView = () => h('div', { class: 'wc-center' }, h('div', { class: 'wc-ico warn' }, icon('x')),
      h('b', { text: 'El codigo vencio' }), h('p', { class: 'muted', text: 'No se escaneo a tiempo. Genera uno nuevo y volve a intentar.' }),
      h('button', { class: 'btn primary', type: 'button', text: W.method === 'code' ? 'Volver' : 'Generar nuevo QR', onclick: () => (W.method === 'code' ? ((W.view = 'idle'), render()) : startQr(true)) }));

    // ---- recien conectado
    function checkSvg() {
      const NS = 'http://www.w3.org/2000/svg', svg = document.createElementNS(NS, 'svg');
      svg.setAttribute('viewBox', '0 0 52 52'); svg.setAttribute('class', 'wc-check'); svg.setAttribute('aria-hidden', 'true');
      const c = document.createElementNS(NS, 'circle'); c.setAttribute('cx', '26'); c.setAttribute('cy', '26'); c.setAttribute('r', '24'); c.setAttribute('class', 'c');
      const p = document.createElementNS(NS, 'path'); p.setAttribute('d', 'M14 27l8 8 16-17'); p.setAttribute('class', 'p');
      svg.append(c, p); return svg;
    }
    W.doneView = () => h('div', { class: 'wc-center wc-done' },
      checkSvg(), h('b', { class: 'wc-big', text: 'WhatsApp conectado' }),
      W.profile && (W.profile.number || W.profile.name) ? h('p', { class: 'muted', text: [W.profile.name, W.profile.number ? fmtNum(W.profile.number) : ''].filter(Boolean).join(' · ') }) : null,
      h('button', { class: 'btn primary', type: 'button', text: 'Listo', onclick: close }));

    // ---- conectado (estado normal)
    W.openView = () => {
      const p = W.profile || {};
      const card = h('div', { class: 'wc-profile' }, h('div', { class: 'avatar ' + avClass(1), text: initials(p.name || 'WA') }),
        h('div', { class: 'wc-pinfo' }, h('b', { text: p.name || 'Telefono vinculado' }), h('span', { class: 'muted', text: p.number ? fmtNum(p.number) : 'Numero no informado por Evolution' })),
        h('span', { class: 'wa-dot' }, h('span', { class: 'dot ok' }), h('span', { text: 'Conectado' })));
      const info = h('div', { class: 'card' }, kv('Instancia', W.instance || '-'), kv('Motor', 'Evolution API (Baileys)'));
      if (!can) return h('div', { class: 'wc-stack' }, card, info);
      const acts = W.confirmOut
        ? h('div', { class: 'wc-confirm' }, h('p', { text: 'Si desconectas, el telefono se desvincula y se dejan de recibir y enviar mensajes hasta volver a escanear un QR.' }),
          h('div', { class: 'wc-actions' }, h('button', { class: 'btn danger', type: 'button', disabled: W.busy, text: 'Si, desconectar', onclick: doLogout }), h('button', { class: 'btn', type: 'button', text: 'Cancelar', onclick: () => { W.confirmOut = false; render(); } })))
        : h('div', { class: 'wc-actions' }, h('button', { class: 'btn', type: 'button', disabled: W.busy, text: 'Reiniciar conexion', onclick: doRestart }), h('button', { class: 'btn danger', type: 'button', text: 'Desconectar telefono', onclick: () => { W.confirmOut = true; render(); } }));
      return h('div', { class: 'wc-stack' }, card, info, acts);
    };

    // ---- acciones
    async function guard(fn) {
      if (W.busy) return; W.busy = true; render();
      try { await fn(); } catch (e) { W.error = e.message; W.view = 'error'; } finally { W.busy = false; if (alive) render(); }
    }
    const applyLink = (d) => {
      if (d.state === 'open') return enterOpen();
      if (d.qr && d.qr !== W.qrKey) { W.qrKey = d.qr; W.qr = d.qr; W.qrSeen = Date.now(); W.qrN++; }
      if (d.pairing_code) W.pairing = d.pairing_code;
    };
    function startQr(fresh = false) {
      return guard(async () => {
        W.method = 'qr'; W.qr = null; W.qrKey = ''; W.qrN = 0; W.qrSeen = Date.now(); W.startedAt = Date.now(); W.dismissed = false; W.wasLinking = true; W.view = 'qr'; render();
        if (fresh) { try { await api('POST', 'whatsapp/restart'); } catch (_) { /* si no hay sesion, connect la crea */ } await sleep(1500); }
        const d = await api('POST', 'whatsapp/connect', {}); applyLink(d);
        if (W.view === 'qr' && !d.qr) W.qrSeen = Date.now();
      });
    }
    function startCode(num) {
      return guard(async () => {
        W.method = 'code'; W.number = num; W.pairing = null; W.startedAt = Date.now(); W.dismissed = false; W.wasLinking = true;
        const d = await api('POST', 'whatsapp/connect', { number: num });
        applyLink(d);
        if (W.view !== 'open' && W.view !== 'done') {
          if (!W.pairing) throw new Error('Evolution no devolvio un codigo de vinculacion. Proba con el QR o revisa la version de Evolution.');
          W.view = 'code';
        }
      });
    }
    const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
    function doLogout() { return guard(async () => { await api('POST', 'whatsapp/logout'); W.confirmOut = false; W.profile = null; W.view = 'idle'; toast('WhatsApp desconectado'); }); }
    function doRestart() { return guard(async () => { await api('POST', 'whatsapp/restart'); toast('Conexion reiniciada'); await sleep(1500); await sync(true); }); }
    async function enterOpen() {
      const fromLinking = W.wasLinking && ['qr', 'code', 'expired'].includes(W.view);
      W.view = fromLinking ? 'done' : 'open'; W.wasLinking = false; W.confirmOut = false;
      try { const s = await api('GET', 'whatsapp/status' + (can ? '?detail=1' : '')); W.profile = s.profile || null; W.instance = s.instance || W.instance; } catch (_) { /* informativo */ }
      refreshWa();
    }

    // ---- sondeo
    async function sync(force = false) {
      if (!alive || (W.busy && !force)) return;
      try {
        if (can && ['qr', 'code'].includes(W.view)) {
          const d = await api('GET', 'whatsapp/qr');
          if (!alive) return;
          if (d.state === 'open') await enterOpen();
          else if (d.state === 'close') { if (W.qrN > 0 || Date.now() - W.startedAt > 15000) W.view = 'expired'; }
          else applyLink(d);
        } else {
          const s = await api('GET', 'whatsapp/status' + (can ? '?detail=1' : ''));
          if (!alive) return;
          if (s.error) { W.error = s.error; W.view = 'error'; }
          else {
            W.instance = s.instance || W.instance;
            if (s.state === 'open') { if (W.view !== 'open' && W.view !== 'done') await enterOpen(); else W.profile = s.profile || W.profile; }
            else if (s.state === 'connecting' && can && W.view !== 'qr' && !W.dismissed) {
              W.view = 'qr'; W.method = 'qr'; W.wasLinking = true; W.qrSeen = Date.now();
              try { applyLink(await api('GET', 'whatsapp/qr')); } catch (_) { /* el proximo sondeo reintenta */ }
            }
            else if (['loading', 'open', 'done', 'error'].includes(W.view) || (s.state !== 'connecting' && W.view === 'idle')) W.view = 'idle';
          }
        }
      } catch (e) { if (['loading', 'error'].includes(W.view)) { W.error = e.message; W.view = 'error'; } }
      if (!W.busy) renderIfChanged();
    }
    function loop() {
      if (!alive) return;
      timer = setTimeout(async () => { if (!document.hidden) await sync(); loop(); }, ['qr', 'code'].includes(W.view) ? 2500 : 6000);
    }
    W.tick = setInterval(() => { if (alive && W.view === 'qr') paintQrTimer(); }, 500);
    render();
    sync(true).then(loop);
  }

  // ------------------------------------------------------------------ estado de WhatsApp
  let syncBusy = false, syncSince = null, syncConv = 0, syncFull = 0;
  async function syncTick() {
    if (syncBusy) return;
    syncBusy = true;
    try {
      const conv = S.cur ? S.cur.id : 0;
      const full = Date.now() - syncFull > 60000;
      // Si cambio la conversacion abierta, para esa no vale la marca anterior.
      const q = new URLSearchParams({ conv: String(conv) });
      if (syncSince && !full) q.set('since', syncSince);
      const d = await api('GET', 'sync?' + q.toString());
      const convChanged = conv !== syncConv;
      syncSince = d.now; syncConv = conv;
      if (full) syncFull = Date.now();
      const jobs = [];
      if (d.list || full) jobs.push(refreshList());
      if (conv && S.cur && S.cur.id === conv && (d.conv || full || convChanged)) jobs.push(pollCurrent());
      await Promise.all(jobs);
    } catch (e) { if (e.status !== 401) console.warn(e); } finally { syncBusy = false; }
  }

  async function refreshWa() {
    try {
      S.wa = await api('GET', 'whatsapp/status');
      const st = S.wa.error ? 'unknown' : S.wa.state;
      const map = { open: ['ok', 'Conectado', 'WhatsApp conectado'], connecting: ['warn', 'Conectando', 'WhatsApp conectando...'], close: ['bad', 'Desconectado', 'WhatsApp desconectado: revisa Evolution API'] };
      const [cls, txt, long] = map[st] || ['', S.wa.configured === false ? 'Sin configurar' : 'Sin respuesta', S.wa.error || 'Sin respuesta de Evolution API'];
      $.waDot.className = 'dot ' + cls; $.waText.textContent = txt; $.waBox.title = (S.wa.error || long) + (isAdmin() ? ' (clic para administrar la conexion)' : ' (clic para ver el estado)');
      $.waBox.classList.toggle('attn', st === 'close');
    } catch (_) { /* se reintenta */ }
  }

  // ------------------------------------------------------------------ arranque
  async function init() {
    build();
    try { await reloadCatalogs(); } catch (e) { toast(e.message, true); }
    await refreshList(true);
    refreshWa();
    // Novedades: cada 3 s una consulta liviana ("cambio algo?"); la lista y la conversacion abierta se recargan solo si cambiaron.
    // Cada 60 s se recargan igual, por las dudas. Con la pestaña oculta no consulta nada.
    setInterval(() => { if (!document.hidden) syncTick(); }, 3000);
    setInterval(() => { if (S.cur && !document.hidden) api('POST', `conversations/${S.cur.id}/viewing`, { on: true }).catch(() => {}); }, 25000);
    setInterval(refreshWa, 30000);
    setInterval(() => reloadCatalogs().catch(() => {}), 120000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { refreshList(true); pollCurrent(); } });
    window.addEventListener('pagehide', () => { if (S.cur) fetch('api/conversations/' + S.cur.id + '/viewing', { method: 'POST', keepalive: true, credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': S.csrf }, body: JSON.stringify({ on: false }) }).catch(() => {}); });
    if (matchMedia('(max-width: 1180px)').matches) $.app.classList.remove('info-open');
  }
  init();
})();
