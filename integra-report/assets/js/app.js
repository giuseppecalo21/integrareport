/* Integra Report — interfaccia guidata (JavaScript puro, nessuna dipendenza). */
(function () {
  'use strict';

  const B = window.IR_BOOT;
  const C = B.catalog;
  const root = document.getElementById('ir-app');

  const S = {
    view: 'list',
    list: [],
    rep: null,
    dataset: null,
    kpi: null,
    doc: null,
    filter: 'tutti',
    trace: [],
    busy: false,
    msg: null,
    poll: null,
    inlineTried: false,
    uploading: {},
    advising: {},
    prevStep: null,
    fx: { factory: null, pending: null },
    lookup: null, // ultima consultazione della banca dati imprese (Company)
    lookupRisk: null, // ultima consultazione dello storico e dei rischi (Risk)
  };

  // ------------------------------------------------------------------ utilità

  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const nf = (d) => new Intl.NumberFormat('it-IT', { minimumFractionDigits: d, maximumFractionDigits: d });
  const num = (v, d = 2) => (v == null || !isFinite(v) ? 'n.d.' : (v < 0 ? '−' : '') + nf(d).format(Math.abs(v)));
  const fmt = (v, unit) => {
    if (v == null) return 'n.d.';
    switch (unit) {
      case 'eur': return num(v, 2) + ' €';
      case 'pct': return num(v, 1) + '%';
      case 'x': return num(v, 2) + 'x';
      case 'gg': return num(v, 0) + ' gg';
      case 'num': return num(v, 0);
      default: return num(v, 2);
    }
  };
  const nodeVal = (n) => (n.value == null ? 'n.v.' : n.display || fmt(n.value, n.unit));
  const plabel = (p) => {
    let m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(p);
    if (m) return `${m[3]}/${m[2]}/${m[1]}`;
    m = /^(\d{4})-(\d{2})$/.exec(p);
    if (m) return `${m[2]}/${m[1]}`;
    if (p === 'prosp') return 'Prospettico';
    if (p === 'tot') return 'Complessivo';
    return p;
  };
  const dateIt = (ts) => (ts ? new Date(ts * 1000).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' }) : '');
  const LEVEL_DOC = { base: 'Base', sugg: 'Consigliato', opt: 'Opzionale' };
  const trunc = (s, n) => (s.length > n ? s.slice(0, n - 1) + '…' : s);
  const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;

  // icone (tratto, 24×24)
  const P = {
    check: '<polyline points="20 6 9 17 4 12"/>',
    lock: '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
    unlock: '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 9.9-1"/>',
    file: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/>',
    upload: '<polyline points="16 16 12 12 8 16"/><line x1="12" y1="12" x2="12" y2="21"/><path d="M20.39 18.39A5 5 0 0 0 18 9h-1.26A8 8 0 1 0 3 16.3"/>',
    company: '<rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>',
    folder: '<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>',
    layers: '<polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/>',
    chart: '<line x1="12" y1="20" x2="12" y2="10"/><line x1="18" y1="20" x2="18" y2="4"/><line x1="6" y1="20" x2="6" y2="16"/>',
    book: '<path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>',
    pen: '<path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/>',
    alert: '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
    spark: '<path d="M12 3l1.9 5.8L20 10l-6.1 1.2L12 17l-1.9-5.8L4 10l6.1-1.2z"/><path d="M19 17l.7 2.1L22 20l-2.3.9L19 23l-.7-2.1L16 20l2.3-.9z"/>',
    bulb: '<path d="M9 18h6"/><path d="M10 22h4"/><path d="M12 2a7 7 0 0 0-4 12.7V17h8v-2.3A7 7 0 0 0 12 2z"/>',
    x: '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
    left: '<line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/>',
    right: '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>',
    ext: '<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>',
    download: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
    print: '<polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/>',
    refresh: '<polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/>',
    trash: '<polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>',
    plus: '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
    law: '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>',
    search: '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>',
    chat: '<path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"/>',
    scale: '<polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/><line x1="21" y1="3" x2="14" y2="10"/><line x1="3" y1="21" x2="10" y2="14"/>',
    clock: '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
    round: '<circle cx="12" cy="12" r="10"/><line x1="8" y1="12" x2="16" y2="12"/>',
    calendar: '<rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>',
    shield: '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/>',
  };
  const I = (name, cls = '') => `<svg class="ir-i ${cls}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${P[name] || ''}</svg>`;

  /** Anello di avanzamento (SVG). */
  function ring(pct, size, stroke, label, sub, cls = '') {
    pct = Math.max(0, Math.min(100, pct));
    const r = (size - stroke) / 2;
    const c = 2 * Math.PI * r;
    const off = c * (1 - pct / 100);
    return `<div class="ir-ring ${cls}" style="width:${size}px;height:${size}px">
      <svg viewBox="0 0 ${size} ${size}"><defs><linearGradient id="irg-${size}" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#00c2ff"/><stop offset="1" stop-color="#7c5cff"/></linearGradient></defs>
      <circle class="ir-ring-bg" cx="${size / 2}" cy="${size / 2}" r="${r}" stroke-width="${stroke}"/>
      <circle class="ir-ring-fg" cx="${size / 2}" cy="${size / 2}" r="${r}" stroke-width="${stroke}" stroke="url(#irg-${size})" stroke-dasharray="${c.toFixed(2)}" stroke-dashoffset="${off.toFixed(2)}" style="--c:${c.toFixed(2)};--o:${off.toFixed(2)}" transform="rotate(-90 ${size / 2} ${size / 2})"/></svg>
      <div class="ir-ring-txt"><b>${label}</b>${sub ? `<small>${sub}</small>` : ''}</div></div>`;
  }

  /** L'omino con il caschetto: cammina, lavora col martello, festeggia. */
  const WORKER = `<svg class="ir-worker" viewBox="0 0 64 96" aria-hidden="true">
    <ellipse class="w-shadow" cx="32" cy="92" rx="16" ry="3"/>
    <g class="w-leg w-leg-b"><rect x="23" y="58" width="8" height="28" rx="4"/><rect class="w-shoe" x="21" y="83" width="13" height="6" rx="3"/></g>
    <g class="w-arm w-arm-b"><rect x="17" y="34" width="7" height="24" rx="3.5"/></g>
    <g class="w-torso"><rect class="w-body" x="18" y="30" width="28" height="32" rx="11"/><rect class="w-bib" x="24" y="38" width="16" height="14" rx="3"/><circle class="w-btn" cx="27" cy="41" r="1.4"/><circle class="w-btn" cx="37" cy="41" r="1.4"/></g>
    <g class="w-leg w-leg-f"><rect x="33" y="58" width="8" height="28" rx="4"/><rect class="w-shoe" x="31" y="83" width="13" height="6" rx="3"/></g>
    <g class="w-head-g"><circle class="w-head" cx="32" cy="19" r="11"/><circle class="w-eye" cx="36" cy="19" r="1.5"/><path class="w-smile" d="M33 24 q3 2 6 0"/><path class="w-hat" d="M20 16 a12 12 0 0 1 24 0 z"/><rect class="w-hat" x="18" y="14.5" width="30" height="4" rx="2"/><rect class="w-hat-l" x="30" y="5" width="4" height="9" rx="2"/></g>
    <g class="w-arm w-arm-f"><rect x="40" y="34" width="7" height="24" rx="3.5"/><g class="w-tool"><rect class="w-handle" x="42" y="52" width="3" height="16" rx="1.5"/><rect class="w-hammer" x="37" y="64" width="13" height="6" rx="2"/></g></g>
  </svg>`;

  async function api(path, opts = {}) {
    const headers = { 'X-WP-Nonce': B.nonce };
    let body = opts.body;
    if (opts.json !== undefined) {
      headers['Content-Type'] = 'application/json';
      body = JSON.stringify(opts.json);
    }
    const r = await fetch(B.rest + path, { method: opts.method || 'GET', headers, body, credentials: 'same-origin' });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || 'Errore ' + r.status);
    return j;
  }

  function flash(text, type = 'info') {
    S.msg = { text, type };
    render();
    if (type !== 'error') setTimeout(() => { if (S.msg && S.msg.text === text) { S.msg = null; render(); } }, 5000);
  }

  async function guard(fn) {
    if (S.busy) return;
    S.busy = true;
    render();
    try { await fn(); } catch (e) { S.msg = { text: e.message, type: 'error' }; }
    S.busy = false;
    render();
  }

  const fileUrl = (fid, page) => `${B.rest}/reports/${S.rep.id}/files/${fid}?_wpnonce=${encodeURIComponent(B.nonce)}${page ? '#page=' + page : ''}`;

  // mappa inversa documento -> sezioni
  const DOC_SECTIONS = {};
  Object.entries(C.sections).forEach(([sid, s]) => {
    s.required.flat().forEach((d) => { (DOC_SECTIONS[d] = DOC_SECTIONS[d] || []).push({ sid, n: s.n, req: true }); });
    s.optional.forEach((d) => { (DOC_SECTIONS[d] = DOC_SECTIONS[d] || []).push({ sid, n: s.n, req: false }); });
  });

  // ------------------------------------------------------------------ caricamento

  async function loadList() {
    S.list = await api('/reports');
  }
  async function openReport(id) {
    S.rep = await api('/reports/' + id);
    S.view = 'report';
    S.dataset = null; S.kpi = null; S.doc = null; S.trace = []; S.prevStep = null; S.fx.factory = null;
    if (S.rep.kpi && S.rep.kpi.nodes) S.kpi = S.rep.kpi;
    if (S.rep.step >= 4) await loadDataset();
    if (S.rep.step >= 5 && S.rep.report) await loadDoc();
    startPolling();
  }
  async function reload() {
    S.rep = await api('/reports/' + S.rep.id);
    if (S.rep.kpi && S.rep.kpi.nodes) S.kpi = S.rep.kpi; else S.kpi = null;
  }
  async function loadDataset() { S.dataset = await api(`/reports/${S.rep.id}/dataset`); }
  async function loadDoc() { S.doc = await api(`/reports/${S.rep.id}/document`); }

  async function save(patch) {
    S.rep = await api('/reports/' + S.rep.id, { method: 'POST', json: patch });
    if (S.rep.kpi && S.rep.kpi.nodes) S.kpi = S.rep.kpi; else S.kpi = null;
  }

  function jobActive() {
    const j = S.rep && S.rep.job;
    return j && (j.status === 'queued' || j.status === 'running');
  }

  const STALE = 320; // secondi senza segnale di vita: poco oltre la soglia del server

  function startPolling() {
    stopPolling();
    if (!jobActive()) return;
    S.inlineTried = false;
    S.poll = setInterval(async () => {
      try {
        const wasType = S.rep.job.type;
        await reload();
        const j = S.rep.job;
        if (j && j.status === 'queued' && !S.inlineTried && Date.now() / 1000 - j.created > 15) {
          // il loopback non è partito: esegue il lavoro direttamente dal browser
          S.inlineTried = true;
          api(`/reports/${S.rep.id}/run-inline`, { method: 'POST' }).catch((e) => flash(e.message, 'error'));
        }
        if (j && j.status === 'running' && Date.now() / 1000 - j.heartbeat > STALE && Date.now() - (S.resumeTried || 0) > 60000) {
          // il processo sul server si è interrotto (timeout dell'hosting): riprende dal punto di arresto
          S.resumeTried = Date.now();
          api(`/reports/${S.rep.id}/run-inline`, { method: 'POST' }).catch(() => {});
        }
        if (!jobActive()) {
          stopPolling();
          S.fx.factory = null;
          const nErr = j && j.errors ? Object.keys(j.errors).length : 0;
          const cancelled = j && j.status === 'cancelled';
          if (wasType === 'extract') {
            await loadDataset();
            if (nErr) flash(`Estrazione terminata con ${plural(nErr, 'documento non elaborato', 'documenti non elaborati')}: controlla l'elenco e riprova su quelli in errore.`, 'error');
            else flash(cancelled ? 'Estrazione interrotta.' : 'Estrazione completata: ora controlla i dati estratti.', cancelled ? 'info' : 'ok');
          }
          if (wasType === 'write') {
            await loadDoc();
            if (nErr) flash(`Stesura terminata con ${plural(nErr, 'capitolo non generato', 'capitoli non generati')}: il report è incompleto. Usa «Completa i capitoli mancanti».`, 'error');
            else flash(cancelled ? 'Stesura interrotta: puoi riprenderla dai capitoli mancanti.' : 'Il report è pronto.', cancelled ? 'info' : 'ok');
          }
        }
        render();
      } catch (e) { /* rete instabile: riprova al prossimo giro */ }
    }, 3000);
  }
  function stopPolling() { if (S.poll) clearInterval(S.poll); S.poll = null; }

  // ------------------------------------------------------------------ vista elenco

  function heroScene() {
    return `<div class="ir-hero-scene" aria-hidden="true">
      <div class="ir-hs-machine m1"><span class="ir-hs-light"></span>${I('file')}</div>
      <div class="ir-hs-machine m2"><span class="ir-hs-light"></span>${I('chart')}</div>
      <div class="ir-hs-machine m3"><span class="ir-hs-light"></span>${I('book')}</div>
      <div class="ir-hs-belt"></div>
      <div class="ir-hs-walker">${WORKER}</div>
      <div class="ir-hs-sheet s1"></div><div class="ir-hs-sheet s2"></div><div class="ir-hs-sheet s3"></div>
    </div>`;
  }

  function viewList() {
    const gen = S.list.filter((r) => r.generated).length;
    const cards = S.list.map((r, i) => {
      const pct = r.generated ? 100 : Math.round(((r.step - 1) / 5) * 100);
      return `<article class="ir-rcard" style="--d:${Math.min(i, 12) * 40}ms">
        <div class="ir-rcard-top">${ring(pct, 64, 6, r.generated ? I('check') : `${r.step}/5`, '', 'ir-ring-sm anim')}
          <div class="ir-rcard-t"><a href="#" data-a="open" data-id="${r.id}">${esc(r.title)}</a>
          <div class="ir-muted">${esc((C.finalita[r.finalita] || {}).label || '')}</div></div></div>
        <div class="ir-rcard-meta">${r.generated ? '<span class="ir-pill ir-pill-good">Report generato</span>' : `<span class="ir-pill">Passo ${r.step} di 5 · ${esc(STEPS[r.step - 1])}</span>`}<span class="ir-muted">${esc(r.author)} · ${dateIt(r.modified)}</span></div>
        <div class="ir-rcard-act"><button class="ir-btn ir-btn-primary ir-btn-sm" data-a="open" data-id="${r.id}">Apri ${I('right')}</button><button class="ir-btn ir-btn-ghost ir-btn-sm ir-btn-danger" data-a="del-report" data-id="${r.id}" title="Elimina">${I('trash')}</button></div>
      </article>`;
    }).join('');
    return `
      <section class="ir-hero">
        <div class="ir-hero-l">
          <img class="ir-hero-logo" src="${esc(B.logoLight)}" alt="Integra Business Training">
          <h1>Dai documenti dell'azienda al report di consulenza, <span class="ir-grad">senza fatica</span>.</h1>
          <p>Carichi bilanci, visure e Centrale Rischi: l'AI li legge e annota la fonte di ogni numero, il plugin calcola gli indicatori e scrive il report. Tu controlli e decidi.</p>
          <form data-a="create" class="ir-hero-form">
            <input type="text" name="title" placeholder="Ragione sociale dell'azienda da analizzare" required>
            <button class="ir-btn ir-btn-primary ir-btn-lg" type="submit" ${S.busy ? 'disabled' : ''}>${I('plus')} Crea il report</button>
          </form>
          ${quickForm()}
          <div class="ir-hero-steps">${STEPS.map((s, i) => `<span><b>${i + 1}</b>${s}</span>`).join('<i></i>')}</div>
        </div>
        <div class="ir-hero-r">${heroScene()}</div>
      </section>
      ${!B.hasKey ? `<div class="ir-alert ir-alert-error">${I('alert')}<div>La chiave API di Anthropic non è configurata: l'estrazione e la stesura non funzioneranno. ${B.settingsUrl ? `<a href="${B.settingsUrl}">Vai alle impostazioni</a>` : 'Contatta un amministratore.'}</div></div>` : ''}
      <div class="ir-kpis">
        <div class="ir-kpi-tile"><span>${I('folder')}</span><b>${S.list.length}</b><small>report in archivio</small></div>
        <div class="ir-kpi-tile"><span>${I('check')}</span><b>${gen}</b><small>report generati</small></div>
        <div class="ir-kpi-tile"><span>${I('clock')}</span><b>${S.list.length - gen}</b><small>in lavorazione</small></div>
        <div class="ir-kpi-tile"><span>${I('spark')}</span><b class="ir-kpi-model">${esc(B.model)}</b><small>modello AI in uso</small></div>
      </div>
      <h2 class="ir-section-t">I tuoi report</h2>
      ${S.list.length ? `<div class="ir-rgrid">${cards}</div>` : `<div class="ir-empty">${I('folder')}<p>Nessun report ancora: scrivi la ragione sociale qui sopra e inizia.</p></div>`}`;
  }

  // ------------------------------------------------------------------ check-up rapido da partita IVA

  // Strada breve per quando non ci sono ancora documenti (es. primo incontro con un'azienda): dalla
  // partita IVA il plugin prepara anagrafica, storico, finalità G e capitoli. La conferma dei dati
  // resta del consulente, in un solo passaggio.
  function quickForm() {
    const O = B.openapi || {};
    if (!O.enabled) {
      return `<p class="ir-quick-off">${I('bulb')} Senza documenti? Collega la banca dati Openapi ${B.settingsUrl ? `nelle <a href="${esc(B.settingsUrl)}">impostazioni</a>` : '(chiedi a un amministratore)'} e prepari un check-up dalla sola partita IVA.</p>`;
    }
    const price = O.price + (O.risk ? O.riskPrice : 0);
    return `<form data-a="quick" class="ir-quick">
      <label for="ir-quick-code"><b>${I('spark')} Check-up rapido</b> Non hai i documenti? Basta la partita IVA.</label>
      <div class="ir-hero-form"><input id="ir-quick-code" type="text" name="code" inputmode="numeric" autocomplete="off" placeholder="Partita IVA dell'azienda" required>
        <button class="ir-btn ir-btn-primary ir-btn-lg" type="submit" ${S.busy ? 'disabled' : ''}>${S.quick ? '<span class="ir-spin"></span>' : I('search')} Prepara il check-up</button></div>
      <small>${S.quick ? esc(S.quick) : `Consultazione Openapi: circa ${eur(price)} + IVA. ${O.risk ? 'Fino a tre esercizi di bilancio, protesti e pregiudizievoli.' : 'Solo ultimo esercizio: per gli andamenti attiva «Storico di bilancio e rischi» nelle impostazioni.'}`}</small>
    </form>`;
  }

  const wait = (ms) => new Promise((ok) => setTimeout(ok, ms));

  /** Consulta un servizio; se la risposta non è pronta ricontrolla per circa mezzo minuto (senza nuovi addebiti). */
  async function lookupService(id, code, service) {
    let r = await api(`/reports/${id}/openapi`, { method: 'POST', json: { code, service } });
    for (let i = 0; i < 8 && r.openapi.status === 'pending'; i++) {
      S.quick = 'La banca dati sta elaborando la richiesta…';
      render();
      await wait(4000);
      r = await api(`/reports/${id}/openapi`, { method: 'POST', json: { request_id: r.openapi.id, service } });
    }
    return { ...r.openapi, report: id };
  }

  async function quickCheckup(code) {
    const say = (t) => { S.quick = t; render(); };
    S.msg = null;
    try {
      say('Consulto il Registro delle Imprese…');
      const { id } = await api('/reports', { method: 'POST', json: { title: code } });
      let company;
      try {
        company = await lookupService(id, code, 'company');
      } catch (e) {
        await api('/reports/' + id, { method: 'DELETE' }).catch(() => {}); // nessun dato acquisito: non resta un report vuoto
        throw e;
      }
      let risk = null;
      if (company.status === 'done' && B.openapi.risk) {
        say('Acquisisco lo storico di bilancio…');
        try { risk = await lookupService(id, code, 'risk'); } catch (e) { risk = { status: 'error', message: e.message, report: id }; }
      }
      say('Preparo il report…');
      await openReport(id);
      S.lookup = company;
      S.lookupRisk = risk;
      const profile = { finalita: 'G' };
      (company.proposals || []).forEach((x) => { profile[x.field] = x.value; });
      await save({ profile, step: 1 });
      if (company.status !== 'done' || (risk && risk.status === 'pending')) {
        flash('La banca dati non ha ancora risposto: usa «Controlla di nuovo» tra qualche minuto, poi prosegui dai passi.', 'info');
        return;
      }
      await loadDataset();
      if (!S.dataset.entries.length) {
        await save({ step: 2 });
        flash('Anagrafica compilata, ma la banca dati non ha dati di bilancio per questa impresa: carica almeno un bilancio per proseguire.', 'error');
        return;
      }
      await save({ sections_selected: defaultSelection(), step: 4 });
      window.scrollTo(0, 0);
      if (risk && risk.status === 'error') flash(`Storico di bilancio non acquisito (${risk.message}). Puoi proseguire con il solo ultimo esercizio.`, 'error');
    } finally { S.quick = null; }
  }

  /** Il report si basa solo sulla banca dati e gli indicatori non sono ancora calcolati? */
  const isQuick = () => S.rep.profile.finalita === 'G' && S.rep.files.length > 0 && S.rep.files.every((f) => f.slot === 'A7' || f.slot === 'A8') && !S.kpi && !S.rep.kpi;

  function quickBar(ds) {
    if (!ds || !isQuick()) return '';
    const years = [...new Set(ds.entries.map((e) => String(e.period)).filter((p) => /^\d{4}$/.test(p)))].sort();
    const docs = S.rep.files.map((f) => ds.docs[f.id]).filter(Boolean);
    const failed = docs.flatMap((d) => (d.checks && d.checks.failed) || []);
    const run = docs.reduce((a, d) => a + ((d.checks && d.checks.total) || 0), 0);
    return `<div class="ir-card ir-quickbar ir-rise"><span class="ir-quickbar-i">${I('spark')}</span><div>
        <h3>Check-up rapido: i dati sono pronti</h3>
        <p>${S.rep.profile.ragione_sociale ? `<b>${esc(S.rep.profile.ragione_sociale)}</b> · ` : ''}${years.length > 1 ? 'esercizi' : 'esercizio'} ${esc(years.join(', '))} · ${run ? `quadrature superate: ${run - failed.length} su ${run}${failed.length ? ` (non superate: ${esc(failed.join('; '))})` : ''}` : 'quadrature non eseguibili'} · ${plural(S.rep.sections_selected.length, 'capitolo', 'capitoli')}.
        I valori vengono dalla banca dati e non da un bilancio caricato da te: il report lo dichiara nella premessa.</p></div>
      <button class="ir-btn ir-btn-primary ir-btn-lg" data-a="quick-run" ${S.busy || jobActive() ? 'disabled' : ''}>${I('check')} ${B.hasKey ? 'Conferma i dati e scrivi il report' : 'Conferma i dati e calcola'}</button></div>`;
  }

  async function quickRun() {
    S.msg = null;
    const todo = S.dataset.entries.some((e) => e.db_only && e.status === 'to_verify');
    if (todo) {
      const r = await api(`/reports/${S.rep.id}/openapi-confirm`, { method: 'POST' });
      delete r.confirmed;
      S.rep = r;
      await loadDataset();
    }
    const r = await api(`/reports/${S.rep.id}/compute`, { method: 'POST' });
    S.rep = r;
    S.kpi = { ...r.kpi, nodes: r.kpi_full.nodes, checks: r.kpi_full.checks, periods: r.kpi_full.periods };
    const why = S.rep.derived.reserve || [];
    if (why.length) {
      flash(`Mi fermo qui: ${why.join(' e ')}. Controlla il cruscotto, poi approva per scrivere il report.`, 'error');
      return;
    }
    if (!B.hasKey) { flash('Indicatori calcolati. Per scrivere il report serve la chiave API di Anthropic nelle impostazioni.', 'info'); return; }
    S.rep = await api(`/reports/${S.rep.id}/approve`, { method: 'POST' });
    S.kpi = S.rep.kpi;
    await loadDoc();
    const w = await api(`/reports/${S.rep.id}/write`, { method: 'POST', json: {} });
    S.rep.job = w.job;
    S.rep.report = { sections: {} };
    startPolling();
    window.scrollTo(0, 0);
  }

  // ------------------------------------------------------------------ percorso (stepper)

  const STEPS = ['Azienda', 'Documenti', 'Capitoli', 'Dati e KPI', 'Report'];
  const STEP_ICONS = ['company', 'folder', 'layers', 'chart', 'book'];
  function maxStep() {
    const r = S.rep;
    let m = 1;
    if (r.profile.ragione_sociale && r.profile.finalita) m = 2;
    if (m >= 2 && r.files.length) m = 3;
    if (m >= 3 && r.sections_selected.length) m = 4;
    if (m >= 4 && r.kpi && r.kpi.approved_at) m = 5;
    return m;
  }

  /** Avanzamento complessivo stimato sulle attività completate (non sul tempo). */
  function overallProgress() {
    const r = S.rep;
    let p = 0;
    if (r.profile.ragione_sociale && r.profile.finalita && r.step > 1) p += 10;
    if (r.files.length) p += 15;
    if (r.sections_selected.length) p += 10;
    if (r.files.length) p += 20 * (r.files.filter((f) => f.extraction.status === 'done').length / r.files.length);
    if (r.kpi) p += 10;
    if (r.kpi && r.kpi.approved_at) p += 10;
    const secs = (r.report && r.report.sections) || {};
    const sel = r.sections_selected.length + 1;
    if (r.report && r.report.generated_at) p += 25;
    else p += 25 * Math.min(1, Object.entries(secs).filter(([k, s]) => k !== 'CTX' && (s.status === 'ok' || s.status === 'skipped')).length / sel);
    return Math.round(Math.min(100, p));
  }

  function journey() {
    const mx = maxStep();
    const step = S.rep.step;
    const from = S.prevStep == null ? step : S.prevStep;
    const pos = (n) => ((n - 0.5) / 5) * 100;
    const stations = STEPS.map((t, i) => {
      const n = i + 1;
      const cls = n === step ? 'current' : n < step || n < mx ? 'done' : '';
      return `<li class="${cls} ${n > mx ? 'locked' : ''}"><button data-a="goto" data-step="${n}" ${n > mx ? 'disabled' : ''}>
        <span class="ir-js-ico">${n > mx ? I('lock') : I(STEP_ICONS[i])}</span><span class="ir-js-n">Passo ${n}</span><span class="ir-js-t">${t}</span></button></li>`;
    }).join('');
    return `<div class="ir-journey">
      <div class="ir-js-track"><div class="ir-js-line"><div class="ir-js-fill" style="width:${((step - 1) / 4) * 100}%"></div></div>
        <ol>${stations}</ol>
        <div class="ir-js-walker ${from !== step ? 'walking' : ''}" style="--from:${pos(from)}%;--to:${pos(step)}%">${WORKER}</div>
      </div>
      <div class="ir-js-ring">${ring(overallProgress(), 92, 9, overallProgress() + '%', 'completato')}</div>
    </div>`;
  }

  function viewReport() {
    const r = S.rep;
    const body = [null, step1, step2, step3, step4, step5][r.step]();
    return `
      <div class="ir-topbar">
        <button class="ir-btn ir-btn-ghost ir-btn-sm" data-a="back">${I('left')} Tutti i report</button>
        <img class="ir-topbar-logo" src="${esc(B.logo)}" alt="Integra Business Training">
        <div class="ir-topbar-t"><div class="ir-eyebrow">Report di consulenza</div><h1>${esc(r.profile.ragione_sociale || 'Nuovo report')}</h1></div>
        ${costBadge()}
        <span class="ir-pill ir-pill-ai">${I('spark')} ${esc(B.model)}</span>
      </div>
      ${journey()}
      ${factory()}
      <div class="ir-body" key="${r.step}">${body}</div>
      ${traceDrawer()}`;
  }

  const usd = (v) => '$' + Number(v).toLocaleString('it-IT', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const modelName = (id) => String(id).replace(/^claude-/, '').replace(/-(\d+)-(\d+)$/, ' $1.$2').replace(/^./, (c) => c.toUpperCase());

  // Spesa API stimata del report: token registrati × prezzi di listino (comprende le rielaborazioni).
  function costBadge() {
    const c = S.rep.derived && S.rep.derived.cost;
    if (!c || (!c.calls && !c.saved_calls && !c.db_calls)) return '';
    const tip = `Stima a prezzi di listino sui token registrati (${c.calls} chiamate, ${Number(c.tokens).toLocaleString('it-IT')} token), comprese le rielaborazioni. Estrazione ${usd(c.extract)}, stesura ${usd(c.write)}${c.advise ? `, pareri sui confronti ${usd(c.advise)}` : ''}.${c.saved_calls ? ` Riprese dalla memoria: ${c.saved_calls} (risparmio stimato ${usd(c.saved_usd)}).` : ''}${c.unknown.length ? ` Esclusi i modelli senza prezzo noto: ${c.unknown.join(', ')}.` : ''} Fa fede la console Anthropic.${c.db_calls ? ` Banca dati imprese: ${plural(c.db_calls, 'consultazione', 'consultazioni')} a pagamento, ${eur(c.db_eur)} + IVA al prezzo indicato nelle impostazioni.` : ''}`;
    return `<span class="ir-pill ir-pill-cost" title="${esc(tip)}">${I('chart')} Spesa API stimata: <b>${usd(c.usd)}</b>${c.unknown.length ? ' + n.d.' : ''}${c.saved_calls ? ` · risparmiati ${usd(c.saved_usd)}` : ''}${c.db_calls ? ` · banca dati <b>${eur(c.db_eur)}</b>` : ''}</span>`;
  }

  // ------------------------------------------------------------------ la fabbrica (lavori in corso)

  const TIPS = [
    'Ogni numero del report resta collegato al documento e alla pagina da cui proviene.',
    'L\'AI legge e cita i documenti, ma i calcoli li fa il plugin con formule fisse: nessuna stima.',
    'Se due documenti riportano valori diversi per lo stesso dato, te lo segnaliamo prima di calcolare.',
    'I controlli di quadratura verificano, ad esempio, che il totale dell\'attivo coincida con quello del passivo.',
    'Puoi chiudere la pagina: il lavoro prosegue sul server e lo ritrovi qui.',
    'Nel testo l\'AI non scrive numeri a mano: li inserisce il plugin dai valori calcolati.',
  ];

  const fileName = (fid) => { const f = S.rep.files.find((x) => x.id === fid); return f ? `${f.slot} — ${f.name}` : fid; };
  const sectionTitle = (sid) => (sid === 'S0' ? 'Sommario esecutivo' : sid === 'CTX' ? 'Inquadramento dell\'impresa (qualifica dimensionale, gruppo, settore)' : C.sections[sid] ? C.sections[sid].title : sid);
  const itemLabel = (type, it) => {
    if (type === 'extract') { const f = S.rep.files.find((x) => x.id === it); return f ? { code: f.slot, t: f.name } : { code: '?', t: it }; }
    if (it === 'S0') return { code: 'Σ', t: 'Sommario esecutivo' };
    if (it === 'CTX') return { code: 'Ctx', t: 'Scheda di inquadramento' };
    return C.sections[it] ? { code: '§' + C.sections[it].n, t: C.sections[it].title } : { code: '?', t: it };
  };

  function factory() {
    const j = S.rep.job;
    if (!jobActive()) { S.fx.pending = null; return ''; }
    const items = j.items;
    const n = items.length;
    const doneN = j.done.length;
    const errN = Object.keys(j.errors || {}).length;
    const pct = n ? Math.round((doneN / n) * 100) : 0;
    const idx = j.current ? items.indexOf(j.current) : -1;
    const at = idx >= 0 ? idx : Math.min(doneN, n - 1);
    const sig = [j.type, j.status, j.current, j.done.join(','), errN].join('|');
    const prev = S.fx.factory && S.fx.factory.type === j.type ? S.fx.factory : null;
    const fromAt = prev ? prev.at : at;
    const prevDone = prev ? prev.done : j.done;
    S.fx.pending = { sig, at, type: j.type, done: j.done.slice() };
    const pos = (i) => ((i + 0.5) / n) * 100;
    const isExtract = j.type === 'extract';
    const st = items.map((it, i) => {
      const l = itemLabel(j.type, it);
      const err = j.errors && j.errors[it];
      const done = j.done.includes(it);
      const cls = err ? 'err' : done ? 'done' : it === j.current ? 'run' : 'todo';
      const fresh = done && !prevDone.includes(it) ? 'fresh' : '';
      return `<div class="ir-st ${cls} ${fresh}" title="${esc(l.t)}${err ? ' — ' + esc(err) : ''}">
        <div class="ir-st-piece">${err ? I('x') : I('check')}</div>
        <div class="ir-st-machine"><span class="ir-st-light"></span><span class="ir-st-ico">${I(isExtract ? 'file' : 'pen')}</span><span class="ir-st-spark"></span><span class="ir-st-spark s2"></span></div>
        <div class="ir-st-code">${esc(l.code)}</div><div class="ir-st-lbl">${esc(trunc(l.t, 44))}</div>
      </div>`;
    }).join('');
    const cur = j.current ? itemLabel(j.type, j.current) : null;
    const usage = j.usage && (j.usage.input || j.usage.output) ? `<span>${I('chart')} ${num((j.usage.input + j.usage.output + j.usage.cache_read) / 1000, 0)}k token</span>` : '';
    return `<section class="ir-factory" data-sig="${esc(sig)}">
      <div class="ir-f-head">
        <div class="ir-f-title">
          <div class="ir-eyebrow">${I('spark')} ${isExtract ? 'Estrazione dei dati in corso' : 'Stesura del report in corso'}</div>
          <h2>${cur ? `${isExtract ? 'Sto leggendo' : 'Sto scrivendo'} <span class="ir-grad">${esc(trunc(cur.code + ' ' + cur.t, 60))}</span>` : 'Preparo il banco di lavoro…'}</h2>
          <div class="ir-f-meta"><span>${I('clock')} <span data-since="${j.created}">—</span></span><span>${I('check')} ${doneN} di ${n} pronti</span>${errN ? `<span class="ir-f-err">${I('alert')} ${plural(errN, 'errore', 'errori')}</span>` : ''}${usage}</div>
        </div>
        <div class="ir-f-ring">${ring(pct, 116, 10, pct + '%', doneN + '/' + n, 'anim')}</div>
      </div>
      <div class="ir-f-floor"><div class="ir-f-track" style="--n:${n}">
        <div class="ir-f-stations">${st}</div>
        <div class="ir-f-path"></div>
        <div class="ir-f-walker ${fromAt !== at ? 'walking' : ''} ${j.current ? 'working' : ''}" style="--from:${pos(fromAt)}%;--to:${pos(at)}%">${WORKER}</div>
      </div></div>
      <div class="ir-f-foot">
        <div class="ir-f-bar"><div style="width:${pct}%"></div></div>
        <div class="ir-f-tip">${I('bulb')} <span data-tip>${esc(TIPS[0])}</span></div>
        <button class="ir-btn ir-btn-ghost-d ir-btn-sm" data-a="cancel-job">${I('x')} Interrompi</button>
      </div>
    </section>`;
  }

  // ------------------------------------------------------------------ passo 1

  function stepHead(n, title, sub) {
    return `<div class="ir-stephead"><span class="ir-stephead-n">${I(STEP_ICONS[n - 1])}</span><div><div class="ir-eyebrow">Passo ${n} di 5</div><h2>${title}</h2>${sub ? `<p>${sub}</p>` : ''}</div></div>`;
  }

  // ------------------------------------------------------------------ banca dati imprese (Openapi)

  const PROFILE_KEYS = ['ragione_sociale', 'forma_giuridica', 'partita_iva', 'ateco', 'settore', 'dimensione', 'sede_legale', 'sede_operativa', 'provincia', 'esercizi', 'finalita', 'finalita_altro', 'note'];
  const PROFILE_LABELS = { ragione_sociale: 'Ragione sociale', partita_iva: 'Partita IVA', forma_giuridica: 'Forma giuridica', ateco: 'Attività / ATECO', sede_legale: 'Sede legale', sede_operativa: 'Sede operativa', provincia: 'Provincia', dimensione: 'Dimensione', settore: 'Macro-settore per i benchmark' };
  const eur = (v) => '€ ' + Number(v).toLocaleString('it-IT', { minimumFractionDigits: 2, maximumFractionDigits: 3 });
  const showProfile = (field, v) => (field === 'settore' ? C.settori[v] || v : field === 'dimensione' ? C.dimensioni[v] || v : v);

  function lookupCard() {
    const O = B.openapi || {};
    const head = (sub) => `<div class="ir-lookup-h"><span class="ir-lookup-ico">${I('search')}</span><div><strong>Compila dalla partita IVA</strong><div class="ir-muted">${sub}</div></div></div>`;
    if (!O.enabled) {
      return `<div class="ir-card ir-lookup ir-rise">${head(`Collegando la banca dati Openapi ${B.settingsUrl ? `(<a href="${esc(B.settingsUrl)}">impostazioni</a>)` : '(chiedi a un amministratore di inserire il token nelle impostazioni)'}, anagrafica, sedi, soci e cariche si compilano da soli e diventano una fonte citabile del report.`)}</div>`;
    }
    const file = S.rep.files.find((f) => f.slot === 'A7');
    const L = S.lookup && S.lookup.report === S.rep.id ? S.lookup : null;
    let body = '';
    const pendingBox = (X, svc) => `<div class="ir-alert ir-alert-warn">${I('clock')}<div>La banca dati sta ancora elaborando la richiesta${svc === 'risk' ? ' dello storico di bilancio' : ''} per ${esc(X.code)}. Riprova tra qualche secondo: il controllo non comporta un nuovo addebito.
        <div class="ir-lookup-again"><button type="button" class="ir-btn ir-btn-ghost ir-btn-sm" data-a="lookup-check" data-service="${svc}" ${S.busy ? 'disabled' : ''}>${I('refresh')} Controlla di nuovo</button></div></div></div>`;
    if (L && L.status === 'pending') {
      body = pendingBox(L, 'company');
    } else if (L && L.status === 'done') {
      const rows = L.proposals.map((x) => `<tr class="${x.same ? 'same' : ''}">
          <td><label class="ir-lookup-c"><input type="checkbox" data-prop="${esc(x.field)}" ${x.same ? '' : 'checked'}> ${esc(PROFILE_LABELS[x.field] || x.field)}</label></td>
          <td class="ir-muted">${esc(showProfile(x.field, x.current) || '—')}</td>
          <td><b>${esc(showProfile(x.field, x.value))}</b>${x.note ? `<div class="ir-muted">${esc(x.note)}</div>` : ''}</td></tr>`).join('');
      body = `<div class="ir-lookup-meta">${I('check')} Scheda acquisita${L.cached ? ' dalla memoria, senza costi' : ''}${L.updated ? ` · aggiornamento dichiarato dalla banca dati: ${esc(L.updated)}` : ''}${file ? ` · <a href="${fileUrl(file.id)}" target="_blank" rel="noopener">apri la scheda A7</a>` : ''}</div>
        ${L.warnings.length ? `<div class="ir-alert ir-alert-warn">${I('alert')}<div>${L.warnings.map(esc).join('<br>')}</div></div>` : ''}
        ${rows ? `<table class="ir-lookup-t"><thead><tr><th>Campo</th><th>Valore attuale</th><th>Dalla banca dati</th></tr></thead><tbody>${rows}</tbody></table>
        <div class="ir-actions"><span class="ir-muted">Soci, cariche, dipendenti e gruppo entrano nel report con la scheda A7, citata come fonte. I documenti ufficiali prevalgono sempre.</span><button type="button" class="ir-btn ir-btn-primary" data-a="lookup-apply" ${S.busy ? 'disabled' : ''}>${I('check')} Usa i campi selezionati</button></div>` : ''}`;
    } else if (file) {
      body = `<div class="ir-lookup-meta">${I('check')} Scheda A7 acquisita il ${esc(dateIt(file.uploaded_at))}: <a href="${fileUrl(file.id)}" target="_blank" rel="noopener">${esc(file.name)}</a></div>`;
    }
    // storico di bilancio e rischi (scheda A8)
    const fileR = S.rep.files.find((f) => f.slot === 'A8');
    const R = S.lookupRisk && S.lookupRisk.report === S.rep.id ? S.lookupRisk : null;
    if (R && R.status === 'pending') {
      body += pendingBox(R, 'risk');
    } else if (R && R.status === 'error') {
      body += `<div class="ir-alert ir-alert-warn">${I('alert')}<div>Storico di bilancio non acquisito: ${esc(R.message)}</div></div>`;
    } else if (R && R.status === 'done') {
      const yrs = R.periods.slice().sort().join(', ');
      const ok = R.checks_ok_periods.length;
      body += `<div class="ir-lookup-meta">${I('check')} Storico di bilancio acquisito${R.cached ? ' dalla memoria, senza costi' : ''}: ${yrs ? `esercizi ${esc(yrs)}` : 'nessun esercizio'} · quadrature superate per ${ok} su ${R.periods.length} · ${plural(R.values, 'voce', 'voci')}${fileR ? ` · <a href="${fileUrl(fileR.id)}" target="_blank" rel="noopener">apri la scheda A8</a>` : ''}</div>
        ${R.warnings.length ? `<div class="ir-alert ir-alert-warn">${I('alert')}<div>${R.warnings.map(esc).join('<br>')}</div></div>` : ''}`;
    } else if (fileR) {
      body += `<div class="ir-lookup-meta">${I('check')} Scheda A8 (storico e rischi) acquisita il ${esc(dateIt(fileR.uploaded_at))}: <a href="${fileUrl(fileR.id)}" target="_blank" rel="noopener">${esc(fileR.name)}</a></div>`;
    }
    const priceTxt = O.risk ? `circa ${eur(O.price + O.riskPrice)} + IVA a consultazione (${esc(O.service)} ${eur(O.price)} + storico di bilancio e rischi ${eur(O.riskPrice)})` : `servizio ${esc(O.service)}: circa ${eur(O.price)} + IVA a consultazione`;
    return `<form data-a="lookup" class="ir-card ir-lookup ir-rise">
      ${head(`Banca dati Openapi, ${priceTxt}${O.cacheDays ? `; la stessa partita IVA viene ripresa dalla memoria senza costi per ${O.cacheDays} giorni` : ''}. Non usa l'AI.`)}
      <div class="ir-lookup-f"><input name="code" value="${esc(S.rep.profile.partita_iva)}" placeholder="Partita IVA o codice fiscale" autocomplete="off" required>
        <button class="ir-btn ir-btn-primary" type="submit" ${S.busy ? 'disabled' : ''}>${I('search')} Cerca</button>
        <label class="ir-lookup-c ir-muted"><input type="checkbox" name="refresh" value="1"> ignora la memoria (nuova consultazione a pagamento)</label></div>
      ${body}
    </form>`;
  }

  // Dati di bilancio arrivati solo dalla banca dati: si confermano voce per voce o, se le quadrature
  // della banca dati sono superate, in blocco (con nome, data e nota per ciascuna voce).
  function dbBanner(ds) {
    if (!ds) return '';
    const todo = ds.entries.filter((e) => e.db_only && e.status === 'to_verify');
    if (!todo.length) return '';
    const docs = S.rep.files.filter((x) => x.slot === 'A7' || x.slot === 'A8').map((x) => ({ slot: x.slot, doc: ds.docs[x.id] })).filter((x) => x.doc);
    const years = [...new Set(todo.map((e) => e.period))].sort().join(', ');
    const okYears = new Set(docs.flatMap((x) => (x.doc.checks_ok_periods || []).map(String)));
    const ckTxt = docs.map((x) => { const ck = x.doc.checks || {}; return ck.total ? `scheda ${x.slot}: quadrature superate ${ck.passed} su ${ck.total}${ck.failed && ck.failed.length ? ` (non superate: ${esc(ck.failed.join('; '))})` : ''}` : `scheda ${x.slot}: quadrature non eseguibili`; }).join('; ');
    const confirmable = todo.filter((e) => okYears.has(String(e.period))).length;
    return `<div class="ir-alert ${confirmable ? 'ir-alert-info' : 'ir-alert-warn'} ir-dbbanner">${I('alert')}<div>
      <b>${plural(todo.length, 'dato di bilancio arriva', 'dati di bilancio arrivano')} solo dalla banca dati</b> (${years.includes(',') ? 'esercizi' : 'esercizio'} ${esc(years)}) e ${todo.length === 1 ? 'è' : 'sono'} da verificare. ${ckTxt ? ckTxt.charAt(0).toUpperCase() + ckTxt.slice(1) + '.' : ''}
      Se carichi il bilancio di un esercizio i valori si confrontano da soli e, in caso di differenza, prevale il bilancio.
      ${confirmable ? `<div class="ir-lookup-again"><button class="ir-btn ir-btn-ghost ir-btn-sm" data-a="db-confirm" ${S.busy ? 'disabled' : ''}>${I('check')} Conferma in blocco ${confirmable === todo.length ? `i ${todo.length} dati` : `${confirmable} dati su ${todo.length} (esercizi con quadrature superate)`}</button></div>` : ''}
    </div></div>`;
  }

  function step1() {
    const p = S.rep.profile;
    const opt = (arr, val) => arr.map((o) => `<option ${o === val ? 'selected' : ''}>${esc(o)}</option>`).join('');
    const optK = (obj, val) => Object.entries(obj).map(([k, l]) => `<option value="${k}" ${k === val ? 'selected' : ''}>${esc(l)}</option>`).join('');
    const fin = Object.entries(C.finalita).map(([k, f]) => `
      <label class="ir-choice ${p.finalita === k ? 'on' : ''}"><input type="radio" name="finalita" value="${k}" ${p.finalita === k ? 'checked' : ''}><span class="ir-choice-k">${k}</span><span class="ir-choice-t">${esc(f.label)}</span><span class="ir-choice-ok">${I('check')}</span></label>`).join('');
    return `${lookupCard()}
      <form data-a="save-profile" class="ir-card ir-form ir-rise">
        ${stepHead(1, 'Chi stiamo analizzando?', 'Bastano pochi dati: servono a scegliere i benchmark di settore, il modello di Z-Score e le agevolazioni. I dati ufficiali verranno comunque letti dalla visura, con la fonte.')}
        <div class="ir-fieldset"><h3>Anagrafica</h3>
        <div class="ir-grid">
          <label>Ragione sociale *<input name="ragione_sociale" value="${esc(p.ragione_sociale)}" required></label>
          <label>Forma giuridica<select name="forma_giuridica">${opt(C.forme, p.forma_giuridica)}</select></label>
          <label>Partita IVA<input name="partita_iva" value="${esc(p.partita_iva)}"></label>
          <label>Attività / codice ATECO<input name="ateco" value="${esc(p.ateco)}" placeholder="es. 10.71.10 — Produzione di prodotti di panetteria"></label>
          <label>Sede legale<input name="sede_legale" value="${esc(p.sede_legale)}"></label>
          <label>Sede operativa<input name="sede_operativa" value="${esc(p.sede_operativa)}"></label>
          <label>Provincia<select name="provincia">${opt(C.province, p.provincia)}</select></label>
          <label>Esercizi da analizzare<input name="esercizi" value="${esc(p.esercizi)}" placeholder="es. 2023, 2024, 2025"></label>
        </div></div>
        <div class="ir-fieldset"><h3>Parametri di analisi</h3>
        <div class="ir-grid">
          <label>Macro-settore per i benchmark<select name="settore">${optK(C.settori, p.settore)}</select><small>Determina i valori di confronto e la scelta tra Z' (manifattura) e Z''.</small></label>
          <label>Dimensione (Racc. UE 2003/361)<select name="dimensione">${optK(C.dimensioni, p.dimensione)}</select><small>Usata per l'aliquota ZES Unica.</small></label>
        </div></div>
        <div class="ir-fieldset"><h3>A cosa serve il report? *</h3>
        <div class="ir-choices">${fin}</div>
        <label class="ir-full">Specifica (solo per "Altro")<input name="finalita_altro" value="${esc(p.finalita_altro)}"></label>
        <label class="ir-full">Note per l'analisi (facoltative)<textarea name="note" rows="3">${esc(p.note)}</textarea></label></div>
        <div class="ir-actions"><span></span><button class="ir-btn ir-btn-primary ir-btn-lg" type="submit" ${S.busy ? 'disabled' : ''}>Salva e passa ai documenti ${I('right')}</button></div>
      </form>`;
  }

  // ------------------------------------------------------------------ passo 2

  const AREA_ICONS = { A: 'company', B: 'chart', C: 'law', D: 'shield', E: 'layers', F: 'book', G: 'spark', X: 'chat' };

  function step2() {
    const r = S.rep;
    const docs = C.documents;
    const fin = C.finalita[r.profile.finalita] || { mandatory: [], recommended: [] };
    const byArea = {};
    Object.entries(docs).forEach(([code, d]) => { (byArea[d.area] = byArea[d.area] || []).push([code, d]); });

    const nav = Object.entries(byArea).map(([a, list]) => {
      const n = list.filter(([c]) => r.derived.available.includes(c)).length;
      return `<a href="#ir-area-${a}" class="ir-areanav-i ${n ? 'has' : ''}"><span>${I(AREA_ICONS[a] || 'folder')}</span>${esc(C.areas[a])}${n ? `<b>${n}</b>` : ''}</a>`;
    }).join('');

    const areaHtml = Object.entries(byArea).map(([a, list]) => {
      const n = list.filter(([c]) => r.derived.available.includes(c)).length;
      return `<section class="ir-area" id="ir-area-${a}">
        <div class="ir-area-h"><span class="ir-area-ico">${I(AREA_ICONS[a] || 'folder')}</span><h3>${esc(C.areas[a])}</h3><span class="ir-area-n">${n} di ${list.length}</span></div>
        <div class="ir-docgrid">${list.map(([code, d]) => docRow(code, d)).join('')}</div>
      </section>`;
    }).join('');

    const enabled = r.derived.enabled;
    const secList = Object.entries(C.sections).map(([sid, s]) => {
      const e = enabled[sid];
      const mand = fin.mandatory.includes(sid);
      const miss = e.enabled ? '' : `<div class="ir-miss">Serve: ${e.missing.map((g) => g.map((c) => `<b title="${esc(C.documents[c] ? C.documents[c].name : c)}">${c}</b>`).join(' o ')).join(' + ')}</div>`;
      return `<li class="${e.enabled ? 'on' : 'off'}"><span class="ir-lk">${I(e.enabled ? 'unlock' : 'lock')}</span><div><strong>§${s.n}</strong> ${esc(s.title)} ${mand ? '<span class="ir-pill ir-pill-mand">obbligatorio</span>' : ''}${s.sicilia ? '<span class="ir-pill ir-pill-sic">Sicilia</span>' : ''}${miss}</div></li>`;
    }).join('');
    const nSec = Object.keys(C.sections).length;
    const nOn = Object.values(enabled).filter((e) => e.enabled).length;
    const mandMissing = fin.mandatory.filter((sid) => !enabled[sid].enabled);
    const baseAll = Object.entries(docs).filter(([, d]) => d.level === 'base').map(([c]) => c);
    const baseMissing = baseAll.filter((c) => !r.derived.available.includes(c));

    return `
      <div class="ir-card ir-rise ir-docs-hero">
        ${stepHead(2, 'Carica i documenti', `Trascina ogni file nella sua casella, o cliccaci sopra. Ogni documento <b>sblocca</b> uno o più capitoli del report: a destra vedi il report prendere forma in tempo reale. Formati: ${B.exts.join(', ')} — massimo ${B.maxMb} MB per file. Per i bilanci, un file per esercizio.`)}
        <div class="ir-docstats">
          ${ring(Math.round((nOn / nSec) * 100), 88, 8, `${nOn}/${nSec}`, 'capitoli', 'anim')}
          ${ring(Math.round(((baseAll.length - baseMissing.length) / baseAll.length) * 100), 88, 8, `${baseAll.length - baseMissing.length}/${baseAll.length}`, 'doc. base', 'anim')}
          <div class="ir-docstats-txt">
            <div><b>${r.files.length}</b> ${r.files.length === 1 ? 'file caricato' : 'file caricati'}</div>
            ${mandMissing.length ? `<div class="ir-warn-t">${I('alert')} Mancano ${plural(mandMissing.length, 'capitolo obbligatorio', 'capitoli obbligatori')} per «${esc(fin.label)}»: ${mandMissing.map((s) => '§' + C.sections[s].n).join(', ')}</div>` : `<div class="ir-good-t">${I('check')} Tutti i capitoli obbligatori per la finalità sono sbloccati</div>`}
            ${baseMissing.length ? `<div class="ir-muted">Documenti di base da caricare: ${baseMissing.join(', ')}</div>` : ''}
          </div>
        </div>
        <nav class="ir-areanav">${nav}</nav>
      </div>
      <div class="ir-two">
        <div>${areaHtml}
          <div class="ir-actions ir-actions-bar"><button class="ir-btn ir-btn-ghost" data-a="goto" data-step="1">${I('left')} Indietro</button><button class="ir-btn ir-btn-primary ir-btn-lg" data-a="goto" data-step="3" ${r.files.length ? '' : 'disabled'}>Scegli i capitoli ${I('right')}</button></div>
        </div>
        <aside class="ir-card ir-sticky ir-shape">
          <div class="ir-eyebrow">${I('layers')} Il tuo report prende forma</div>
          <h3>${nOn} capitoli su ${nSec} sbloccati</h3>
          <div class="ir-shape-bar"><div style="width:${(nOn / nSec) * 100}%"></div></div>
          <ul class="ir-seclist">${secList}</ul>
        </aside>
      </div>`;
  }

  function docRow(code, d) {
    const r = S.rep;
    const files = r.files.filter((f) => f.slot === code);
    const chips = (DOC_SECTIONS[code] || []).map((x) => `<span class="ir-chip ${x.req ? 'req' : ''}" title="${x.req ? 'Necessario' : 'Facoltativo'} per §${x.n} ${esc(C.sections[x.sid].title)}">§${x.n}</span>`).join('');
    const head = `<div class="ir-doc-h"><span class="ir-code">${code}</span><span class="ir-lvl ${d.level}">${LEVEL_DOC[d.level]}</span><span class="ir-doc-ok">${I('check')}</span></div>
      <strong class="ir-doc-name">${esc(d.name)}</strong><div class="ir-muted">${esc(d.hint)}</div>
      ${chips ? `<div class="ir-chips"><span class="ir-chips-l">sblocca</span>${chips}</div>` : ''}`;
    if (d.lookup) {
      const fl = files.map((f) => `<li class="ok"><span class="ir-fdot"></span><a href="${fileUrl(f.id)}" target="_blank" rel="noopener">${esc(trunc(f.name, 34))}</a><span class="ir-muted">${esc(dateIt(f.uploaded_at))}</span><button class="ir-x" data-a="del-file" data-id="${f.id}" title="Rimuovi">${I('x')}</button></li>`).join('');
      return `<div class="ir-doc ${files.length ? 'has' : ''}">
        ${head}
        ${fl ? `<ul class="ir-files">${fl}</ul>` : ''}
        ${(B.openapi || {}).enabled ? `<button class="ir-btn ir-btn-ghost ir-btn-sm" data-a="goto" data-step="1">${I('search')} ${files.length ? 'Aggiorna' : 'Compila'} dal passo 1</button>` : '<div class="ir-muted">Banca dati non collegata: si attiva nelle impostazioni.</div>'}
      </div>`;
    }
    if (d.virtual) {
      return `<div class="ir-doc ir-doc-wide ${r.interview.text ? 'has' : ''}">
        ${head}
        <div class="ir-interview">
          <label>Data dell'intervista <input type="date" data-f="int-date" value="${esc(r.interview.date)}"></label>
          <textarea data-f="int-text" rows="5" placeholder="Annota le informazioni raccolte dal management: modello di business, mercato, clienti chiave, strategie, criticità percepite. Queste note saranno citate come fonte.">${esc(r.interview.text)}</textarea>
          <button class="ir-btn ir-btn-primary ir-btn-sm" data-a="save-interview">${I('check')} Salva note</button>
        </div>
      </div>`;
    }
    const fl = files.map((f) => {
      const st = f.extraction.status;
      const cls = st === 'done' ? 'ok' : st === 'error' ? 'err' : '';
      const tip = st === 'done' ? 'Dati estratti' : st === 'error' ? (f.extraction.error || 'Errore') : 'Da elaborare';
      return `<li class="${cls}" title="${esc(tip)}"><span class="ir-fdot"></span><a href="${fileUrl(f.id)}" target="_blank" rel="noopener">${esc(trunc(f.name, 34))}</a><span class="ir-muted">${Math.round(f.size / 1024)} KB</span><button class="ir-x" data-a="del-file" data-id="${f.id}" title="Rimuovi">${I('x')}</button></li>`;
    }).join('');
    const up = S.uploading[code];
    return `<div class="ir-doc ${files.length ? 'has' : ''} ${up ? 'up' : ''}" data-drop="${code}">
      ${head}
      ${fl ? `<ul class="ir-files">${fl}</ul>` : ''}
      <label class="ir-drop">${up ? `<span class="ir-spin"></span> Caricamento…` : `${I('upload')}<span>${files.length ? 'Aggiungi un altro file' : 'Trascina qui o <u>scegli un file</u>'}</span>`}<input type="file" multiple data-upload="${code}" accept="${B.exts.map((e) => '.' + e).join(',')}" hidden></label>
    </div>`;
  }

  async function uploadFiles(slot, fileList) {
    S.uploading[slot] = true; render();
    try {
      for (const f of fileList) {
        if (f.size > B.maxMb * 1024 * 1024) { flash(`${f.name}: supera il limite di ${B.maxMb} MB.`, 'error'); continue; }
        const fd = new FormData();
        fd.append('slot', slot);
        fd.append('file', f);
        S.rep = await api(`/reports/${S.rep.id}/files`, { method: 'POST', body: fd });
      }
    } catch (e) { flash(e.message, 'error'); }
    delete S.uploading[slot];
    render();
  }

  // ------------------------------------------------------------------ passo 3

  function recommendedSet() {
    const r = S.rep;
    const fin = C.finalita[r.profile.finalita] || { mandatory: [], recommended: [] };
    const en = r.derived.enabled;
    const sel = new Set();
    [...fin.mandatory, ...fin.recommended, 'S17', 'S20'].forEach((s) => { if (en[s] && en[s].enabled) sel.add(s); });
    return sel;
  }
  function defaultSelection() {
    const sel = recommendedSet();
    return Object.keys(C.sections).filter((s) => sel.has(s));
  }

  function step3() {
    const r = S.rep;
    const fin = C.finalita[r.profile.finalita] || { mandatory: [], recommended: [] };
    const en = r.derived.enabled;
    const sel = new Set(r.sections_selected.length ? r.sections_selected : defaultSelection());
    const avail = Object.keys(C.sections).filter((s) => en[s].enabled).length;
    const cards = Object.entries(C.sections).map(([sid, s], i) => {
      const e = en[sid];
      const mand = fin.mandatory.includes(sid);
      const rec = fin.recommended.includes(sid);
      const why = e.enabled ? '' : `<div class="ir-miss">${I('lock')} Serve: ${e.missing.map((g) => g.map((c) => `<b title="${esc(C.documents[c] ? C.documents[c].name : c)}">${c}</b>`).join(' o ')).join(' + ')}</div>`;
      return `<label class="ir-sec ${e.enabled ? '' : 'disabled'} ${s.kind}" style="--d:${i * 25}ms">
        <input type="checkbox" data-sec="${sid}" ${sel.has(sid) && e.enabled ? 'checked' : ''} ${e.enabled ? '' : 'disabled'} ${mand ? 'data-mand="1"' : ''} ${rec || mand || s.sicilia ? 'data-rec="1"' : ''}>
        <span class="ir-sec-n">§${s.n}</span>
        <span class="ir-switch"><i></i></span>
        <span class="ir-sec-t">${esc(s.title)}</span>
        <span class="ir-sec-b"><span class="ir-kind ${s.kind}">${I(s.kind === 'analitica' ? 'chart' : 'pen')} ${s.kind === 'analitica' ? 'Calcoli' : 'Qualitativa'}</span>${mand ? '<span class="ir-pill ir-pill-mand">obbligatorio</span>' : ''}${rec ? '<span class="ir-pill">consigliato</span>' : ''}${s.sicilia ? '<span class="ir-pill ir-pill-sic">Sicilia</span>' : ''}${s.min_years ? `<span class="ir-pill">≥ ${s.min_years} esercizi</span>` : ''}</span>
        ${why}
      </label>`;
    }).join('');
    return `<div class="ir-card ir-rise">
      ${stepHead(3, 'Componi il report', `Abbiamo già acceso i capitoli obbligatori e consigliati per «${esc(fin.label)}», più quelli dedicati alla Sicilia. Sommario esecutivo, premessa metodologica, checklist, fonti, disclaimer e appendici di tracciabilità ci sono sempre.`)}
      <div class="ir-secbar">
        <div class="ir-secbar-c"><b class="ir-sel-count">${[...sel].filter((s) => en[s].enabled).length}</b><span>capitoli scelti su ${avail} disponibili</span></div>
        <div class="ir-secbar-time">${I('clock')} Stesura stimata: <b class="ir-sel-time">—</b></div>
        <div class="ir-seg"><button type="button" data-a="sel-preset" data-p="rec">${I('spark')} Consigliati</button><button type="button" data-a="sel-preset" data-p="all">Tutti</button><button type="button" data-a="sel-preset" data-p="none">Nessuno</button></div>
      </div>
      <div class="ir-secgrid">${cards}</div>
      <div class="ir-actions"><button class="ir-btn ir-btn-ghost" data-a="goto" data-step="2">${I('left')} Indietro</button><button class="ir-btn ir-btn-primary ir-btn-lg" data-a="save-sections">Salva e passa ai dati ${I('right')}</button></div>
    </div>`;
  }

  function updateSelCount() {
    const boxes = [...root.querySelectorAll('[data-sec]')];
    const n = boxes.filter((b) => b.checked).length;
    const c = root.querySelector('.ir-sel-count');
    const t = root.querySelector('.ir-sel-time');
    if (c) { c.textContent = n; c.classList.remove('bump'); void c.offsetWidth; c.classList.add('bump'); }
    // stima indicativa già comunicata all'utente: 1-2 minuti per capitolo, più il sommario
    if (t) t.textContent = n ? `${n + 1}-${(n + 1) * 2} minuti` : '—';
  }

  // ------------------------------------------------------------------ passo 4

  function step4() {
    const r = S.rep;
    const files = r.files;
    const pending = files.filter((f) => f.extraction.status !== 'done').length;
    const ds = S.dataset;
    const sum = r.derived.dataset;
    const fileCards = files.map((f) => {
      const st = f.extraction.status;
      const doc = ds && ds.docs[f.id];
      const info = st === 'done' ? `${plural(f.extraction.count, 'valore', 'valori')} · ${plural(f.extraction.info, 'informazione', 'informazioni')}${f.extraction.cached ? ' · <span class="ir-pill ir-pill-good" title="Stesso file già elaborato: risposta ripresa dalla memoria, nessun costo. Usa Ri-estrai per forzare una nuova lettura.">dalla memoria, 0 token</span>' : f.extraction.model ? ` · ${esc(modelName(f.extraction.model))}` : ''}` : st === 'error' ? `<span class="ir-bad-t">${esc(f.extraction.error)}</span>` : 'Da elaborare';
      const mismatch = doc && !doc.match ? `<div class="ir-alert ir-alert-warn">${I('alert')}<div>Non sembra un documento di tipo ${f.slot}: ${esc(doc.note)}</div></div>` : '';
      return `<div class="ir-xfile ${st}">
        <span class="ir-xfile-ico">${I(st === 'done' ? 'check' : st === 'error' ? 'alert' : 'file')}</span>
        <div class="ir-xfile-b"><div><span class="ir-code">${f.slot}</span> <a href="${fileUrl(f.id)}" target="_blank" rel="noopener">${esc(f.name)}</a></div>
        <div class="ir-muted">${info}${doc ? ` · riconosciuto come: ${esc(doc.tipo)} · scala: ${esc(doc.scala)}` : ''}</div>${mismatch}</div>
        ${f.slot === 'A7' || f.slot === 'A8' ? '' : `<button class="ir-btn ir-btn-ghost ir-btn-sm" data-a="reextract" data-id="${f.id}" ${jobActive() ? 'disabled' : ''}>${I('refresh')} ${st === 'done' ? 'Ri-estrai' : 'Estrai'}</button>`}
      </div>`;
    }).join('');

    return `
      <div class="ir-card ir-rise">
        ${stepHead(4, 'Dati e indicatori', 'L\'AI legge ogni documento ed estrae i singoli valori con pagina e citazione. Non fa calcoli: somme, indici e verifiche li esegue il plugin con formule fisse. Tu controlli, risolvi i dubbi e approvi.')}
        <div class="ir-substep"><span>4a</span><h3>Estrazione dai documenti</h3></div>
        <div class="ir-xfiles">${fileCards}</div>
        ${quickBar(ds) || dbBanner(ds)}
        <div class="ir-actions"><span class="ir-muted">${pending ? plural(pending, 'documento da elaborare', 'documenti da elaborare') : 'Tutti i documenti sono stati elaborati.'}</span><button class="ir-btn ir-btn-primary" data-a="extract" ${pending && !jobActive() ? '' : 'disabled'}>${I('spark')} Estrai i dati da ${plural(pending, 'documento', 'documenti')}</button></div>
      </div>
      ${ds ? compareRoom(ds, sum) : ''}
      ${ds ? datasetCard(ds, sum) : ''}
      ${ds && ds.entries.length ? paramsCard() : ''}
      ${S.kpi && S.kpi.nodes ? kpiCard() : ''}
      <div class="ir-actions"><button class="ir-btn ir-btn-ghost" data-a="goto" data-step="3">${I('left')} Indietro</button></div>`;
  }

  // ---------------------------------------------- sala confronti: consigli basati su regole

  const LETTERS = 'ABCDEFGH';
  const SLOT_WEIGHT = { B1: 3, B2: 3, B6: 2, B5: 2, B3: 1, B4: 1 };
  const slotName = (slot) => (C.documents[slot] ? C.documents[slot].name : slot);
  const docYear = (fid) => {
    const d = S.dataset && S.dataset.docs[fid];
    if (!d || !d.periodi) return null;
    const ys = d.periodi.map((p) => { const m = /(\d{4})/.exec(String(p)); return m ? +m[1] : null; }).filter(Boolean);
    return ys.length ? Math.max(...ys) : null;
  };

  /**
   * Suggerimenti immediati e deterministici sul confronto tra fonti. Sono indicazioni di metodo:
   * il valore corretto si stabilisce sempre guardando il documento.
   */
  function ruleTips(e) {
    const cands = e.candidates;
    const tips = [];
    const score = {};
    cands.forEach((c) => { score[c.id] = 0; });
    const L = (c) => LETTERS[cands.indexOf(c)];
    let blockPick = false;

    if (cands.length > 1) {
      const vals = cands.map((c) => Math.abs(c.value));
      const max = Math.max(...vals);
      const min = Math.min(...vals);
      // 1. scala
      const ratio = min > 0 ? max / min : 0;
      if ((ratio > 980 && ratio < 1020) || (ratio > 980000 && ratio < 1020000)) {
        blockPick = true;
        const scales = [...new Set(cands.map((c) => c.scale))];
        tips.push({ ico: 'scale', t: 'Sembra un problema di scala', x: `Un valore è circa ${ratio > 1e5 ? 'un milione' : 'mille'} volte l'altro: quasi certamente una delle letture ha sbagliato l'unità di misura (euro o migliaia di euro).${scales.length > 1 ? ' Infatti i documenti risultano espressi in scale diverse.' : ''} Controlla l'intestazione del prospetto («Importi in euro» / «Valori in migliaia»): è lì che si decide.` });
      }
      // 2. arrotondamento
      const spread = max - min;
      if (!blockPick && (spread <= 5 || (max > 0 && spread / max < 0.002))) {
        tips.push({ ico: 'round', t: 'Differenza minima: probabile arrotondamento', x: 'Lo scarto è di pochi euro. Il bilancio si redige in unità di euro, senza decimali (art. 2423 c.c.), mentre dichiarazioni o gestionali possono riportare i centesimi o arrotondare diversamente. Ai fini dell\'analisi l\'impatto è nullo: io userei il valore del bilancio depositato.' });
        cands.forEach((c) => { score[c.id] += (SLOT_WEIGHT[c.slot] || 1); });
      }
      // 3. voce assente vs importo rilevato
      const abs = cands.filter((c) => c.stato === 'assente');
      const ril = cands.filter((c) => c.stato !== 'assente');
      if (abs.length && ril.length) {
        tips.push({ ico: 'search', t: 'Una fonte non trova la voce, l\'altra sì', x: `La fonte ${abs.map(L).join(', ')} legge la voce come assente (zero), la fonte ${ril.map(L).join(', ')} riporta un importo. Capita spesso con i bilanci in forma abbreviata (art. 2435-bis c.c.), dove alcune voci sono accorpate: di solito è più affidabile l'importo rilevato, purché si riferisca proprio a questa voce e non a un aggregato.` });
        ril.forEach((c) => { score[c.id] += 2; });
      }
      // 4. bilancio dell'anno vs dato comparativo dell'anno dopo (stessa regola del motore di calcolo)
      if (/^\d{4}$/.test(e.period)) {
        const y = +e.period;
        const prim = cands.filter((c) => docYear(c.file_id) === y);
        const comp = cands.filter((c) => { const dy = docYear(c.file_id); return dy && dy > y; });
        if (prim.length && comp.length) {
          tips.push({ ico: 'calendar', t: 'Bilancio dell\'anno o colonna comparativa?', x: `La fonte ${prim.map(L).join(', ')} è il bilancio dell'esercizio ${y}; la fonte ${comp.map(L).join(', ')} è la colonna «esercizio precedente» di un bilancio successivo. Quando una voce viene adattata per renderla confrontabile, la legge chiede di segnalarlo e commentarlo in Nota integrativa (art. 2423-ter, comma 5, c.c.). Per questo il plugin, tra due bilanci, fa prevalere il saldo riesposto nel più recente: io partirei da lì, verificando in Nota integrativa il motivo dell'adattamento. Se la Nota integrativa non ne parla, la differenza potrebbe essere un errore di lettura.` });
          comp.forEach((c) => { score[c.id] += 1; });
        }
      }
      // 4-bis. prospetto ufficiale vs Nota integrativa
      const prosp = cands.filter((c) => c.origine === 'prospetto');
      const ni = cands.filter((c) => c.origine && c.origine !== 'prospetto');
      if (prosp.length && ni.length) {
        tips.push({ ico: 'law', t: 'Prospetto ufficiale o Nota integrativa?', x: `La fonte ${prosp.map(L).join(', ')} è letta negli schemi di Stato patrimoniale o Conto economico, la fonte ${ni.map(L).join(', ')} altrove (Nota integrativa o altri prospetti). A parità di documento prevale lo schema ufficiale; una differenza con la Nota integrativa spesso nasce da un dettaglio parziale della voce.` });
        prosp.forEach((c) => { score[c.id] += 1; });
      }
      // 5. tipo di documento
      const w = cands.map((c) => SLOT_WEIGHT[c.slot] || 1);
      if (Math.max(...w) >= 3 && Math.min(...w) <= 1) {
        const off = cands.filter((c) => (SLOT_WEIGHT[c.slot] || 1) >= 3);
        tips.push({ ico: 'law', t: 'Documento ufficiale contro dato contabile interno', x: `La fonte ${off.map(L).join(', ')} è il bilancio depositato, approvato dall'assemblea. Un bilancio di verifica o i mastrini possono non comprendere ancora le scritture di assestamento e chiusura (ammortamenti, ratei, accantonamenti): per un dato di fine esercizio di norma prevale il bilancio.` });
        cands.forEach((c) => { score[c.id] += (SLOT_WEIGHT[c.slot] || 1) - 1; });
      }
    }
    // 6. affidabilità della lettura
    const rank = { alta: 2, media: 1, bassa: 0 };
    const affs = [...new Set(cands.map((c) => c.aff))];
    if (cands.length > 1 && affs.length > 1) {
      const low = cands.filter((c) => c.aff === 'bassa');
      tips.push({ ico: 'shield', t: 'Le letture non sono tutte ugualmente sicure', x: cands.map((c) => `${L(c)}: affidabilità ${c.aff}`).join(' · ') + (low.length ? `. Per la fonte ${low.map(L).join(', ')} la citazione non conferma pienamente il numero letto: va guardata la pagina.` : '.') });
      cands.forEach((c) => { score[c.id] += rank[c.aff]; });
    }
    if (cands.length === 1) {
      const c = cands[0];
      tips.push({ ico: 'search', t: 'Lettura da confermare', x: `${c.note ? esc(c.note) + ' ' : ''}Apri il documento${c.page ? ' a pagina ' + c.page : ''} e confronta il numero con la citazione: se coincide, conferma il dato; se è diverso, correggilo indicando la pagina.` });
    }

    let pick = null;
    if (cands.length > 1 && !blockPick) {
      const best = Math.max(...Object.values(score));
      const top = cands.filter((c) => score[c.id] === best);
      if (best > 0 && top.length === 1) pick = top[0].id;
    }
    if (!tips.length && cands.length > 1) {
      tips.push({ ico: 'search', t: 'Nessun indizio automatico', x: 'Le fonti hanno caratteristiche simili e nessuna regola permette di preferirne una. Apri i documenti alle pagine indicate: spesso la differenza nasce da una riclassificazione o da una voce letta nella riga accanto.' });
    }
    return { tips, pick };
  }

  function compareBars(e) {
    const vals = e.candidates.map((c) => Math.abs(c.value));
    const max = Math.max(...vals) || 1;
    const bars = e.candidates.map((c, i) => `<div class="ir-cbar c${i}"><span class="ir-cbar-l">${LETTERS[i]}</span><div class="ir-cbar-t"><div style="--w:${Math.max(2, (Math.abs(c.value) / max) * 100)}%"></div></div><span class="ir-cbar-v">${fmt(c.value, e.unit)}</span></div>`).join('');
    let delta = '';
    if (e.candidates.length > 1) {
      const sorted = e.candidates.map((c) => c.value).sort((a, b) => a - b);
      const d = sorted[sorted.length - 1] - sorted[0];
      const rel = Math.abs(sorted[sorted.length - 1]) ? (d / Math.abs(sorted[sorted.length - 1])) * 100 : null;
      delta = `<div class="ir-cdelta">Scarto tra le fonti: <b>${fmt(d, e.unit)}</b>${rel != null && e.unit === 'eur' ? ` (${num(rel, 1)}%)` : ''}</div>`;
    }
    return `<div class="ir-cbars">${bars}${delta}</div>`;
  }

  function aiAdvice(e) {
    const a = S.dataset && S.dataset.advice && S.dataset.advice[e.key];
    if (S.advising[e.key]) {
      return `<div class="ir-ai ir-ai-loading"><div class="ir-ai-h">${I('spark')} Il parere dell'AI</div><div class="ir-ai-think"><span></span><span></span><span></span> Sto confrontando le fonti e le citazioni…</div><div class="ir-shimmer"></div><div class="ir-shimmer s2"></div></div>`;
    }
    if (!a) {
      return `<div class="ir-ai ir-ai-empty"><div class="ir-ai-h">${I('spark')} Vuoi un secondo parere?</div><p>L'AI analizza valori, documenti e citazioni e ti dice quale dato userebbe, perché, e cosa potrebbe renderlo sbagliato.</p>
        <button class="ir-btn ir-btn-ai" data-a="advise" data-key="${esc(e.key)}" ${B.hasKey ? '' : 'disabled title="Chiave API non configurata"'}>${I('spark')} Chiedi un parere all'AI</button></div>`;
    }
    const idx = e.candidates.findIndex((c) => c.id === a.fonte_consigliata);
    const fid = { alta: 3, media: 2, bassa: 1 }[a.fiducia] || 1;
    const refIco = { norma: 'law', principio_contabile: 'book', prassi: 'bulb' };
    const refLbl = { norma: 'Norma', principio_contabile: 'Principio contabile', prassi: 'Prassi' };
    return `<div class="ir-ai">
      <div class="ir-ai-h">${I('spark')} Il parere dell'AI <span class="ir-fid f${fid}" title="Fiducia del parere: ${esc(a.fiducia)}"><i></i><i></i><i></i> fiducia ${esc(a.fiducia)}</span></div>
      <div class="ir-ai-title">${idx >= 0 ? `<span class="ir-cand-l c${idx}">${LETTERS[idx]}</span>` : ''}${esc(a.titolo)}</div>
      <p class="ir-ai-p">${esc(a.parere)}</p>
      ${a.rischi ? `<div class="ir-ai-risk">${I('alert')}<div><b>Perché potrebbe non essere quello giusto.</b> ${esc(a.rischi)}</div></div>` : ''}
      ${a.da_controllare && a.da_controllare.length ? `<div class="ir-ai-check"><b>Cosa controllerei</b><ul>${a.da_controllare.map((x) => `<li>${I('check')}${esc(x)}</li>`).join('')}</ul></div>` : ''}
      ${a.riferimenti && a.riferimenti.length ? `<div class="ir-ai-refs">${a.riferimenti.map((x) => `<span class="ir-ref-chip">${I(refIco[x.tipo] || 'bulb')}<small>${refLbl[x.tipo] || ''}</small> ${esc(x.testo)}</span>`).join('')}</div>` : ''}
      <div class="ir-ai-foot"><span>Parere generato il ${dateIt(a.at)} · è un suggerimento: la scelta resta tua.</span><button class="ir-linkbtn" data-a="advise" data-key="${esc(e.key)}" data-refresh="1">${I('refresh')} Rigenera</button></div>
    </div>`;
  }

  function advisorBox(e) {
    const rt = ruleTips(e);
    const pIdx = e.candidates.findIndex((c) => c.id === rt.pick);
    return `<div class="ir-advisor">
      <div class="ir-rules">
        <div class="ir-ai-h">${I('bulb')} I consigli del metodo</div>
        ${pIdx >= 0 ? `<div class="ir-rules-pick">Io partirei dalla fonte <span class="ir-cand-l c${pIdx}">${LETTERS[pIdx]}</span>, ma dai un'occhiata al documento prima di confermare.</div>` : ''}
        ${rt.tips.map((t) => `<div class="ir-tip">${I(t.ico)}<div><b>${esc(t.t)}</b><p>${t.x}</p></div></div>`).join('')}
      </div>
      ${aiAdvice(e)}
    </div>`;
  }

  function candCard(e, c, i, opts) {
    const a = S.dataset.advice && S.dataset.advice[e.key];
    const aiPick = a && a.fonte_consigliata === c.id;
    const rulePick = opts.rulePick === c.id;
    const ext = (S.rep.files.find((f) => f.id === c.file_id) || {}).ext;
    return `<div class="ir-cand c${i} ${aiPick || rulePick ? 'pick' : ''} ${e.source && e.source.id === c.id ? 'sel' : ''}">
      ${aiPick ? `<span class="ir-ribbon">${I('spark')} Consigliato dall'AI</span>` : rulePick ? `<span class="ir-ribbon r">${I('bulb')} Consigliato dal metodo</span>` : ''}
      <div class="ir-cand-h"><span class="ir-cand-l c${i}">${LETTERS[i]}</span><div class="ir-cand-v">${fmt(c.value, e.unit)}</div><span class="ir-aff ${c.aff}">affidabilità ${c.aff}</span></div>
      <div class="ir-cand-doc">${I('file')}<div><b>${esc(fileName(c.file_id))}</b><div class="ir-muted">${esc(trunc(slotName(c.slot), 60))}${c.page ? ' · pag. ' + c.page : ''}${c.pos ? ' · ' + esc(c.pos) : ''}</div></div></div>
      <div class="ir-quote">«${esc(c.quote)}»</div>
      ${c.scale !== 1 ? `<div class="ir-muted">Stampato ${num(c.raw, 2)} × ${num(c.scale, 0)} (scala del documento)</div>` : ''}
      ${c.stato === 'assente' ? '<div class="ir-muted">Voce assente nel prospetto: letta come zero.</div>' : ''}
      ${c.note ? `<div class="ir-muted">Nota: ${esc(c.note)}</div>` : ''}
      <div class="ir-cand-act">
        <a class="ir-btn ir-btn-ghost ir-btn-sm" href="${fileUrl(c.file_id, ext === 'pdf' ? c.page : null)}" target="_blank" rel="noopener">${I('ext')} Apri${c.page && ext === 'pdf' ? ' a pag. ' + c.page : ''}</a>
        ${opts.choose ? `<button class="ir-btn ir-btn-primary ir-btn-sm" data-a="choose" data-key="${esc(e.key)}" data-c="${c.id}">${I('check')} Usa questo valore</button>` : ''}
      </div>
    </div>`;
  }

  function compareRoom(ds, sum) {
    const conflicts = ds.entries.filter((e) => e.status === 'conflict');
    const verify = ds.entries.filter((e) => e.status === 'to_verify');
    const autos = ds.entries.filter((e) => e.status === 'auto');
    const solved = ds.entries.filter((e) => e.status === 'chosen').length + autos.length;
    if (!conflicts.length && !verify.length) {
      if (!ds.entries.length) return '';
      return `<div class="ir-card ir-allgood ir-rise"><span>${I('check')}</span><div><h3>Nessun confronto da risolvere</h3><p>Le fonti sono concordi e non ci sono letture dubbie${solved ? ` (${plural(solved, 'conflitto già risolto', 'conflitti già risolti')})` : ''}. Puoi passare al calcolo degli indicatori.${autos.length ? ` ${plural(autos.length, 'conflitto è stato risolto', 'conflitti sono stati risolti')} con una regola contabile fissa: li trovi nella tabella dei dati con il simbolo ⟳.` : ''}</p></div></div>`;
    }
    const total = conflicts.length + verify.length + solved;
    const conflictCards = conflicts.map((e, i) => {
      const rt = ruleTips(e);
      return `<article class="ir-conflict" style="--d:${i * 60}ms">
        <header><span class="ir-conflict-ico">${I('alert')}</span><div><h3>${esc(e.label)}</h3><div class="ir-muted">Periodo ${plabel(e.period)} · ${plural(e.candidates.length, 'fonte', 'fonti')} con valori diversi</div></div>${compareBars(e)}</header>
        <div class="ir-cands">${e.candidates.map((c, k) => candCard(e, c, k, { choose: true, rulePick: rt.pick })).join('')}</div>
        ${advisorBox(e)}
        <footer><span class="ir-muted">Nessuna delle due ti convince?</span><button class="ir-linkbtn" data-a="edit-direct" data-key="${esc(e.key)}">${I('pen')} Inserisci il valore corretto a mano (con nota)</button></footer>
      </article>`;
    }).join('');
    const verifyCards = verify.map((e) => {
      const c = e.candidates[0] || {};
      const open = S.openVerify === e.key;
      return `<article class="ir-verify ${open ? 'open' : ''}">
        <button class="ir-verify-h" data-a="toggle-verify" data-key="${esc(e.key)}"><span class="ir-verify-ico">?</span><span><b>${esc(e.label)}</b> <span class="ir-muted">${plabel(e.period)}</span></span><span class="ir-verify-v">${fmt(e.value, e.unit)}</span><span class="ir-muted">${esc(trunc(fileName(c.file_id || ''), 40))}${c.page ? ', pag. ' + c.page : ''}</span><span class="ir-chev">${I('right')}</span></button>
        ${open ? `<div class="ir-verify-b">${e.candidates.length ? candCard(e, c, 0, { choose: false }) : ''}${advisorBox(e)}
          <div class="ir-cand-act"><button class="ir-btn ir-btn-primary ir-btn-sm" data-a="confirm" data-key="${esc(e.key)}">${I('check')} Ho verificato: è corretto</button><button class="ir-btn ir-btn-ghost ir-btn-sm" data-a="edit-direct" data-key="${esc(e.key)}">${I('pen')} Correggi</button></div></div>` : ''}
      </article>`;
    }).join('');
    const autoCards = autos.map((e) => {
      const open = S.openVerify === e.key;
      return `<article class="ir-verify ir-auto ${open ? 'open' : ''}">
        <button class="ir-verify-h" data-a="toggle-verify" data-key="${esc(e.key)}"><span class="ir-verify-ico">⟳</span><span><b>${esc(e.label)}</b> <span class="ir-muted">${plabel(e.period)}</span></span><span class="ir-verify-v">${fmt(e.value, e.unit)}</span><span class="ir-muted">${esc(trunc(e.auto ? e.auto.note : '', 60))}</span><span class="ir-chev">${I('right')}</span></button>
        ${open ? `<div class="ir-verify-b"><div class="ir-alert ir-alert-info">${I('refresh')}<div>${esc(e.auto ? e.auto.note : '')} È una regola fissa del metodo: se nel caso specifico non ti convince, scegli un'altra fonte.</div></div>${compareBars(e)}<div class="ir-cands" style="padding:12px 0 0">${e.candidates.map((c, k) => candCard(e, c, k, { choose: true })).join('')}</div></div>` : ''}
      </article>`;
    }).join('');
    return `<section class="ir-card ir-room ir-rise">
      <div class="ir-substep"><span>4b</span><h3>Sala confronti</h3></div>
      <div class="ir-room-head">
        ${ring(total ? Math.round((solved / total) * 100) : 0, 84, 8, `${solved}/${total}`, 'risolti')}
        <div><h2>${conflicts.length ? `Su ${plural(conflicts.length, 'dato', 'dati')} i documenti non sono d'accordo` : 'Alcune letture vanno confermate'}</h2>
        <p>Nessuna scelta al buio: per ogni caso trovi il confronto visivo, i consigli di metodo e, se vuoi, il parere dell'AI. ${conflicts.length ? 'Finché i conflitti non sono risolti gli indicatori non si possono calcolare.' : ''}</p>
        <div class="ir-room-stats"><span class="ir-pill ir-pill-bad">${plural(conflicts.length, 'conflitto', 'conflitti')}</span><span class="ir-pill ir-pill-warn">${verify.length} da verificare</span><span class="ir-pill ir-pill-good">${solved} risolti</span></div></div>
      </div>
      ${conflictCards}
      ${verify.length ? `<h3 class="ir-room-sub">${I('search')} Letture da confermare (${verify.length})</h3><div class="ir-verifies">${verifyCards}</div>` : ''}
      ${autos.length ? `<h3 class="ir-room-sub">${I('refresh')} Risolti in automatico con regola contabile (${autos.length})</h3><div class="ir-verifies">${autoCards}</div>` : ''}
    </section>`;
  }

  function datasetCard(ds, sum) {
    const dict = C.dictionary;
    const filt = S.filter;
    const entries = ds.entries.filter((e) => filt === 'tutti' || (filt === 'conflitti' && e.status === 'conflict') || (filt === 'verificare' && e.status === 'to_verify') || (filt === 'manuali' && (e.status === 'manual' || e.status === 'chosen' || e.status === 'excluded')) || (filt === 'automatici' && e.status === 'auto'));
    const groups = {};
    entries.forEach((e) => { const g = dict[e.code].group; (groups[g] = groups[g] || []).push(e); });
    const order = Object.keys(dict);
    const gpos = (g) => order.findIndex((k) => dict[k].group === g);
    const html = Object.entries(groups).sort((a, b) => gpos(a[0]) - gpos(b[0])).map(([g, list]) => {
      const periods = [...new Set(list.map((e) => e.period))].sort();
      const codes = [...new Set(list.map((e) => e.code))].sort((a, b) => order.indexOf(a) - order.indexOf(b));
      const rows = codes.map((code) => `<tr><td class="ir-lbl">${esc(dict[code].label)}</td>${periods.map((p) => {
        const e = list.find((x) => x.code === code && x.period === p);
        if (!e) return '<td class="ir-right ir-muted">—</td>';
        const cls = { conflict: 'c-bad', to_verify: 'c-warn', manual: 'c-man', chosen: 'c-man', excluded: 'c-ex', auto: 'c-auto' }[e.status] || '';
        const icon = { conflict: '⚠ ', to_verify: '? ', manual: '✎ ', chosen: '✓ ', excluded: '⊘ ', auto: '⟳ ' }[e.status] || (e.verified ? '✓ ' : '');
        const v = e.status === 'conflict' ? 'conflitto' : e.status === 'excluded' ? 'escluso' : fmt(e.value, e.unit);
        const abs = e.source && e.source.stato === 'assente' ? ' <span class="ir-muted" title="Voce assente nel prospetto">(ass.)</span>' : '';
        return `<td class="ir-right ir-cell ${cls}"><a href="#" data-a="entry" data-key="${esc(e.key)}">${icon}${v}</a>${abs}${e.confirmations > 1 ? `<sup title="Confermato da ${e.confirmations} fonti">×${e.confirmations}</sup>` : ''}</td>`;
      }).join('')}</tr>`).join('');
      return `<details class="ir-group" open><summary>${esc(g)} <span class="ir-muted">${plural(codes.length, 'voce', 'voci')}</span></summary><div class="ir-scroll"><table class="ir-table ir-data"><thead><tr><th>Voce</th>${periods.map((p) => `<th class="ir-right">${plabel(p)}</th>`).join('')}</tr></thead><tbody>${rows}</tbody></table></div></details>`;
    }).join('');

    const warn = ds.warnings.length ? `<details class="ir-details"><summary>Avvisi dell'estrazione (${ds.warnings.length})</summary><ul>${ds.warnings.map((w) => `<li><span class="ir-muted">${esc(fileName(w.file_id))}:</span> ${esc(w.msg)}</li>`).join('')}</ul></details>` : '';
    const info = ds.info.length ? `<details class="ir-details"><summary>Informazioni qualitative estratte (${ds.info.length})</summary><table class="ir-table"><thead><tr><th>Campo</th><th>Valore</th><th>Fonte</th></tr></thead><tbody>${ds.info.map((i) => `<tr><td>${esc(C.info_fields[i.field] || i.field)}</td><td>${esc(i.value)}</td><td><a href="${fileUrl(i.file_id, i.page)}" target="_blank" rel="noopener">${esc(fileName(i.file_id))}${i.page ? ', pag. ' + i.page : i.pos ? ', ' + esc(i.pos) : ''}</a><div class="ir-quote">«${esc(i.quote)}»</div></td></tr>`).join('')}</tbody></table></details>` : '';
    const tab = (k, l, n) => `<button class="ir-tab ${filt === k ? 'on' : ''}" data-a="filter" data-f="${k}">${l}${n != null ? ` <b>${n}</b>` : ''}</button>`;

    return `<div class="ir-card">
      <div class="ir-substep"><span>4c</span><h3>Tutti i dati estratti</h3></div>
      <p class="ir-muted">Clicca su un valore per vedere documento, pagina e citazione, aprire il PDF alla pagina giusta, confermare o correggere (con nota obbligatoria). <b>⚠</b> = fonti discordanti · <b>?</b> = lettura da verificare · <b>✎</b> = intervento manuale · <b>⟳</b> = fonti discordanti risolte con una regola contabile fissa (prevale il bilancio più recente che riespone l'esercizio; a parità di bilancio, il prospetto ufficiale sulla Nota integrativa): puoi sempre scegliere un'altra fonte.</p>
      <div class="ir-stats">
        <div class="ir-stat"><b>${sum.totale}</b><small>dati</small></div>
        <div class="ir-stat ${sum.conflitti ? 'bad' : ''}"><b>${sum.conflitti}</b><small>conflitti</small></div>
        <div class="ir-stat ${sum.da_verificare ? 'warn' : ''}"><b>${sum.da_verificare}</b><small>da verificare</small></div>
        <div class="ir-stat"><b>${sum.manuali}</b><small>manuali</small></div>
      </div>
      <div class="ir-tabs">${tab('tutti', 'Tutti')}${tab('conflitti', 'Conflitti', sum.conflitti)}${tab('verificare', 'Da verificare', sum.da_verificare)}${tab('manuali', 'Interventi manuali')}${sum.automatici ? tab('automatici', 'Risolti con regola contabile', sum.automatici) : ''}<button class="ir-btn ir-btn-ghost ir-btn-sm" data-a="add-manual">${I('plus')} Aggiungi un dato mancante</button></div>
      ${html || '<p class="ir-muted">Nessun dato in questa vista.</p>'}
      ${warn}${info}
    </div>`;
  }

  function paramsCard() {
    const p = S.rep.params;
    const settore = C.settori[S.rep.profile.settore] || '';
    return `<div class="ir-card">
      <div class="ir-substep"><span>4d</span><h3>Parametri di calcolo</h3></div>
      <div class="ir-grid ir-form">
        <label>Modello di Z-Score<select data-p="zscore_model">
          <option value="auto" ${p.zscore_model === 'auto' ? 'selected' : ''}>Automatico in base al settore (${esc(settore)})</option>
          <option value="Z1" ${p.zscore_model === 'Z1' ? 'selected' : ''}>Z' — manifatturiere non quotate</option>
          <option value="Z2" ${p.zscore_model === 'Z2' ? 'selected' : ''}>Z'' — servizi, commercio, non manifatturiere</option></select></label>
        <label class="ir-check"><input type="checkbox" data-p="soci_onerosi" ${p.soci_onerosi ? 'checked' : ''}><span class="ir-switch"><i></i></span> I finanziamenti dei soci (D.3) sono onerosi: includili nella PFN</label>
        <label class="ir-check"><input type="checkbox" data-p="infragruppo_commerciali" ${p.infragruppo_commerciali ? 'checked' : ''}><span class="ir-switch"><i></i></span> <span>I debiti verso imprese del gruppo (D.9, D.10, D.11, D.11-bis) hanno natura commerciale: includili nel capitale circolante commerciale e nel ciclo di cassa<small style="display:block">Il DPO viene comunque esposto in due versioni: verso fornitori terzi e complessivo.</small></span></label>
        <label>Coefficiente di riparto ZES stimato (%)<input type="number" step="0.01" min="0" max="100" data-p="riparto_zes" value="${p.riparto_zes == null ? '' : p.riparto_zes}" placeholder="predefinito: 60"><small>Lascia vuoto per il valore dei parametri (60%, prudenziale sul riparto 2025).</small></label>
      </div>
      <div class="ir-actions"><span class="ir-muted">${S.rep.derived.dataset.conflitti ? `${I('alert')} Risolvi prima i conflitti nella sala confronti.` : ''}</span><button class="ir-btn ir-btn-primary ir-btn-lg" data-a="compute" ${S.busy || jobActive() ? 'disabled' : ''}>${I('chart')} ${S.kpi ? 'Ricalcola gli indicatori' : 'Calcola gli indicatori'}</button></div>
    </div>`;
  }

  const KPI_GROUPS = [
    ['Conto economico', ['RICAVI', 'VP', 'VA', 'EBITDA', 'EBIT', 'EBT', 'UTILE', 'EBITDA_M', 'ROS', 'NET_M', 'VAR_RICAVI', 'VAR_EBITDA']],
    ['Stato patrimoniale', ['AC', 'AI', 'AT', 'PC', 'PCNS', 'PN', 'CCN', 'DEBFIN', 'PFN', 'CIN', 'CCN_COMM', 'IMM_NETTE', 'ALTRE_NETTE']],
    ['Indici reddituali', ['ROE', 'ROI', 'ROA', 'ROD', 'LEVA']],
    ['Liquidità e circolante', ['CR', 'QR', 'CASH_R', 'CCN_RICAVI', 'DSO', 'DPO', 'DPO_TOT', 'DIO', 'CCC']],
    ['Solidità patrimoniale', ['AUTONOMIA', 'INDEBITAMENTO', 'PN_TERZI', 'MS_PRIMARIO', 'MS_SECONDARIO']],
    ['Gestione finanziaria', ['PFN_EBITDA', 'PFN_PN', 'LEVERAGE', 'COPERTURA_OF', 'OF_RICAVI']],
    ['Z-Score', ['Z_X1', 'Z_X2', 'Z_X3', 'Z_X4', 'Z_X5', 'ZSCORE']],
    ['Rendiconto finanziario', ['RF_A', 'RF_B', 'RF_C', 'FCF']],
    ['Fiscale', ['ETR']],
    ['Rating', ['RATING']],
  ];

  function kpiCard() {
    const k = S.kpi;
    const nodes = k.nodes;
    const annual = (k.periods && k.periods.annual) || [];
    const checks = k.checks || [];
    const failed = checks.filter((c) => c.ok === false);
    const passed = checks.filter((c) => c.ok === true);
    const notRun = checks.filter((c) => c.ok === null);
    const all = Object.values(nodes);
    const ev = { good: 0, warn: 0, bad: 0 };
    all.forEach((n) => { if (n.eval && ev[n.eval.level] != null) ev[n.eval.level]++; });
    const evT = ev.good + ev.warn + ev.bad || 1;
    const nv = all.filter((n) => n.value == null).length;

    const checkRows = checks.map((c) => `<tr class="${c.ok === false ? 'row-bad' : ''}"><td>${esc(c.label)}</td><td>${plabel(c.period)}</td>
      <td class="ir-right">${c.a.ref ? `<a href="#" data-a="trace" data-ref="${esc(c.a.ref)}">${fmt(c.a.value, 'eur')}</a>` : '—'}</td>
      <td class="ir-right">${c.b.ref ? `<a href="#" data-a="trace" data-ref="${esc(c.b.ref)}">${fmt(c.b.value, 'eur')}</a>` : '—'}</td>
      <td class="ir-right">${c.diff == null ? '—' : fmt(c.diff, 'eur')}</td>
      <td>${c.ok === true ? '<span class="ir-pill ir-pill-good">superato</span>' : c.ok === false ? '<span class="ir-pill ir-pill-bad">non superato</span>' : '<span class="ir-pill">non eseguibile</span>'}${c.ok === false && c.note ? `<div class="ir-muted">${esc(c.note)}</div>` : ''}</td></tr>`).join('');

    const groupTables = KPI_GROUPS.map(([title, keys]) => {
      const rows = keys.filter((key) => annual.some((p) => nodes[`${key}@${p}`])).map((key) => {
        const any = annual.map((p) => nodes[`${key}@${p}`]).find(Boolean);
        return `<tr><td class="ir-lbl">${esc(any.label)}</td>${annual.map((p) => kpiCell(nodes[`${key}@${p}`])).join('')}</tr>`;
      }).join('');
      return rows ? `<details class="ir-group" open><summary>${title}</summary><div class="ir-scroll"><table class="ir-table ir-kpi"><thead><tr><th>Indicatore</th>${annual.map((p) => `<th class="ir-right">${p}</th>`).join('')}</tr></thead><tbody>${rows}</tbody></table></div></details>` : '';
    }).join('');

    const others = all.filter((n) => !/^\d{4}$/.test(n.period) && !['CRED_ENTRO', 'CRED_OLTRE', 'DEB_ENTRO', 'DEB_OLTRE'].includes(n.key));
    const otherRows = others.map((n) => `<tr><td class="ir-lbl">${esc(n.label)}</td><td>${plabel(n.period)}</td>${kpiCell(n)}<td>${n.eval ? `<span class="ir-pill ir-pill-${n.eval.level}">${esc(n.eval.text)}</span>` : ''}</td></tr>`).join('');

    const approved = k.approved_at;
    const conflicts = S.rep.derived.dataset.conflitti;
    return `<div class="ir-card ir-rise">
      <div class="ir-substep"><span>4e</span><h3>Cruscotto degli indicatori</h3></div>
      <div class="ir-dash">
        <div class="ir-dash-tile">${ring(checks.length ? Math.round((passed.length / checks.length) * 100) : 0, 96, 9, `${passed.length}/${checks.length}`, 'quadrature')}<div><b>Controlli di quadratura</b><p class="ir-muted">${failed.length ? `<span class="ir-bad-t">${plural(failed.length, 'controllo non superato', 'controlli non superati')}</span>: probabile errore di lettura o voce mancante.` : 'Nessun errore.'}${notRun.length ? ` ${notRun.length} non eseguibili per dati mancanti.` : ''}</p></div></div>
        <div class="ir-dash-tile ir-dash-ev"><b>Giudizio sugli indicatori con soglia</b>
          <div class="ir-evbar"><div class="g" style="--w:${(ev.good / evT) * 100}%"></div><div class="w" style="--w:${(ev.warn / evT) * 100}%"></div><div class="b" style="--w:${(ev.bad / evT) * 100}%"></div></div>
          <div class="ir-evleg"><span class="g">${ev.good} adeguati</span><span class="w">${ev.warn} da monitorare</span><span class="b">${ev.bad} critici</span></div>
          <p class="ir-muted">${all.length} indicatori calcolati${nv ? `, ${nv} non valutabili (il pannello di ciascuno indica cosa manca)` : ''}. Clicca su un valore per vederne formula e fonti.</p></div>
      </div>
      ${failed.length ? `<div class="ir-alert ir-alert-error">${I('alert')}<div>Uno o più controlli di quadratura non sono superati: accanto a ogni controllo fallito è indicata, quando individuabile, la possibile causa. Verifica i dati coinvolti prima di approvare.</div></div>` : ''}
      <details class="ir-details" ${failed.length ? 'open' : ''}><summary>Dettaglio dei controlli (${checks.length})</summary><div class="ir-scroll"><table class="ir-table"><thead><tr><th>Controllo</th><th>Periodo</th><th class="ir-right">Valore A</th><th class="ir-right">Valore B</th><th class="ir-right">Differenza</th><th>Esito</th></tr></thead><tbody>${checkRows}</tbody></table></div></details>
      ${groupTables}
      ${otherRows ? `<details class="ir-group" open><summary>Altri indicatori (Centrale Rischi, scadenziari, CCII, DSCR, stress test, ZES, debito)</summary><div class="ir-scroll"><table class="ir-table ir-kpi"><thead><tr><th>Indicatore</th><th>Riferimento</th><th class="ir-right">Valore</th><th>Esito</th></tr></thead><tbody>${otherRows}</tbody></table></div></details>` : ''}
      <div class="ir-approve">
        ${approved ? `<div class="ir-alert ir-alert-ok">${I('check')}<div>Cruscotto approvato da ${esc(k.approved_by)} il ${dateIt(k.approved_at)}.</div></div>` : '<span class="ir-muted">Approvando confermi che dati e indicatori possono essere usati per scrivere il report.</span>'}
        <button class="ir-btn ir-btn-primary ir-btn-lg" data-a="approve" ${conflicts || S.busy ? 'disabled' : ''}>${approved ? 'Vai al report' : 'Confermo: scriviamo il report'} ${I('right')}</button>
      </div>
    </div>`;
  }

  function kpiCell(n) {
    if (!n) return '<td class="ir-right ir-muted">—</td>';
    const lvl = n.eval ? 'l-' + n.eval.level : n.value == null ? 'l-nv' : '';
    return `<td class="ir-right ir-cell ${lvl}"><a href="#" data-a="trace" data-ref="K:${esc(n.id)}" title="${esc(n.eval ? n.eval.text : n.formula)}">${nodeVal(n)}</a></td>`;
  }

  // ------------------------------------------------------------------ passo 5

  function step5() {
    const r = S.rep;
    const j = r.job;
    const gen = r.report && r.report.generated_at;
    const secs = (r.report && r.report.sections) || {};
    const errors = Object.entries(secs).filter(([, s]) => s.status === 'error');
    const order = Object.keys(C.sections).filter((s) => r.sections_selected.includes(s));
    const nReady = Object.entries(secs).filter(([k, s]) => k !== 'CTX' && (s.status === 'ok' || s.status === 'skipped')).length;
    if (!gen && !jobActive()) {
      return `<div class="ir-card ir-launch ir-rise">
        ${stepHead(5, 'Si scrive!', 'Prima viene preparata una scheda di inquadramento dell\'impresa (qualifica dimensionale, gruppo, settore) condivisa da tutti i capitoli; poi ogni capitolo viene scritto partendo da tabelle e indicatori approvati, con i numeri inseriti dal plugin tramite riferimenti tracciati. I capitoli saranno numerati in ordine progressivo. Tempo indicativo: 1-2 minuti per capitolo.')}
        <div class="ir-launch-chips"><span class="ir-chip-big">Σ Sommario esecutivo</span>${order.map((s) => `<span class="ir-chip-big">${esc(C.sections[s].title)}</span>`).join('')}</div>
        ${errors.length ? `<div class="ir-alert ir-alert-error">${I('alert')}<div>Errori nella precedente generazione: ${errors.map(([s, e]) => esc(sectionTitle(s) + ': ' + e.error)).join('; ')}</div></div>` : ''}
        ${nReady ? `<div class="ir-alert ir-alert-info">${I('bulb')}<div>La stesura precedente si è interrotta: ${nReady === 1 ? 'un capitolo è già pronto' : `${nReady} capitoli sono già pronti`}. Puoi riprendere dai mancanti senza riscrivere (e ripagare) quelli già fatti.</div></div>
          <div class="ir-launch-btns"><button class="ir-btn ir-btn-primary ir-btn-hero" data-a="resume" ${S.busy ? 'disabled' : ''}>${I('spark')} Riprendi la stesura</button><button class="ir-btn ir-btn-ghost ir-btn-lg" data-a="write" ${S.busy ? 'disabled' : ''}>${I('refresh')} Ricomincia da capo</button></div>`
        : `<button class="ir-btn ir-btn-primary ir-btn-hero" data-a="write" ${S.busy ? 'disabled' : ''}>${I('spark')} Genera il report</button>`}
      </div>`;
    }
    if (jobActive() && j.type === 'write') {
      return `<div class="ir-card"><h3 class="ir-room-sub">${I('layers')} Capitoli</h3><ul class="ir-gen">${j.items.map((s) => `<li class="${j.done.includes(s) ? (j.errors && j.errors[s] ? 'err' : 'ok') : j.current === s ? 'run' : ''}"><span class="ir-gen-i">${j.done.includes(s) ? I(j.errors && j.errors[s] ? 'x' : 'check') : j.current === s ? '<span class="ir-spin"></span>' : ''}</span>${esc(sectionTitle(s))}${j.errors && j.errors[s] ? ' — ' + esc(j.errors[s]) : ''}${secs[s] && secs[s].status === 'skipped' ? ' — esclusa: ' + esc(secs[s].reason) : ''}</li>`).join('')}</ul></div>`;
    }
    return viewer();
  }

  function viewer() {
    const d = S.doc;
    if (!d || !d.model) return '<div class="ir-card"><p><span class="ir-spin"></span> Caricamento del report…</p></div>';
    const m = d.model;
    const r = S.rep;
    const secs = (r.report && r.report.sections) || {};
    const pending = m.pending || [];
    const rewriteErr = Object.entries(secs).filter(([, s]) => s.status === 'ok' && s.rewrite_error);
    const skipped = Object.entries(secs).filter(([, s]) => s.status === 'skipped');
    const allWarn = m.sections.reduce((a, s) => a + s.warnings.length, 0);
    const ap = m.appendices;
    const apList = ap ? [['ir-ap-calc', ap.calc], ['ir-ap-data', ap.data], ['ir-ap-cites', ap.cites]].filter(([, x]) => x && x.entries.length) : [];
    const dash = m.dashboard || [];
    const toc = [...(dash.length ? ['<li><a href="#ir-cruscotto">Cruscotto di sintesi</a></li>'] : []), '<li><a href="#ir-premessa">Premessa metodologica</a></li>',
      ...m.sections.map((s) => `<li><a href="#ir-${s.id}">${esc(s.title)}</a>${s.warnings.length ? ` <span class="ir-pill ir-pill-warn" title="Avvisi">${s.warnings.length}</span>` : ''}</li>`),
      '<li><a href="#ir-documentazione">Documentazione esaminata</a></li>',
      ...(m.appendice && m.appendice.length ? ['<li><a href="#ir-appendice">Appendice contabile</a></li>'] : []),
      '<li><a href="#ir-fonti">Fonti normative</a></li>', '<li><a href="#ir-disclaimer">Disclaimer</a></li>'].join('');
    const tocInt = ['<li><a href="#ir-checklist">Checklist delle operazioni</a></li>', ...apList.map(([id, x]) => `<li><a href="#${id}">${esc(x.title)}</a></li>`)].join('');
    const ctx = r.report && r.report.context;
    const q = ctx && ctx.data && ctx.data.qualifica_dimensionale;
    const esiti = { pmi: 'rientra nella definizione di PMI', non_pmi: 'NON rientra nella definizione di PMI', da_verificare: 'qualifica di PMI da verificare' };
    const ctxBox = ctx && ctx.status === 'error'
      ? `<div class="ir-alert ir-alert-warn ir-internal">${I('alert')}<div>Scheda di inquadramento non generata (${esc(ctx.error)}): i capitoli sono stati scritti senza la verifica della qualifica dimensionale e dei rapporti di gruppo. Usa «Rigenera tutto» per riprovare.</div></div>`
      : q ? `<div class="ir-alert ir-alert-info ir-internal">${I('company')}<div><strong>Inquadramento usato in tutti i capitoli:</strong> ${esc(esiti[q.esito] || '')}. ${esc(q.motivazione || '')}${q.verifiche_necessarie && q.verifiche_necessarie.length ? ` <em>Da verificare: ${esc(q.verifiche_necessarie.join('; '))}</em>` : ''}</div></div>` : '';

    const sections = m.sections.map((s) => `
      <section id="ir-${s.id}" class="ir-doc-sec">
        <div class="ir-sec-tools"><button class="ir-btn ir-btn-ghost ir-btn-sm" data-a="rewrite" data-sid="${s.id}" ${jobActive() ? 'disabled' : ''}>${I('refresh')} Rigenera</button></div>
        <h1>${esc(s.title)}</h1>
        ${s.warnings.length ? `<div class="ir-alert ir-alert-warn"><div><strong>Controlli sul testo:</strong><ul>${s.warnings.map((w) => `<li>${esc(w)}</li>`).join('')}</ul></div></div>` : ''}
        ${renderBlocks(s.blocks, s)}
      </section>`).join('');

    const outdated = m.outdated || [];
    const issues = m.meta.bozza_motivi || [];
    const needsApproval = !(r.kpi && r.kpi.approved_at);
    const banner = !pending.length && issues.length
      ? `<div class="ir-done-banner warn ir-rise"><span>${I('alert')}</span><div><h3>Bozza: il report non è allineato ai dati</h3><p>${esc(issues.map((x) => x.charAt(0).toUpperCase() + x.slice(1)).join('. '))}. Finché non lo sistemi, PDF e Word escono con la scritta «Bozza».</p></div>
        ${needsApproval ? `<button class="ir-btn ir-btn-primary" data-a="goto" data-step="4">Vai a dati e indicatori</button>` : `<button class="ir-btn ir-btn-primary" data-a="realign" ${jobActive() ? 'disabled' : ''}>${I('refresh')} Riscrivi ${plural(outdated.length, 'capitolo', 'capitoli')}</button>`}</div>`
      : pending.length
      ? `<div class="ir-done-banner warn ir-rise"><span>${I('alert')}</span><div><h3>Report incompleto: ${pending.length === 1 ? 'manca un capitolo' : `mancano ${pending.length} capitoli`}</h3><p>PDF e Word escono con la scritta «Bozza» finché il report non è completo. I capitoli già pronti non vengono riscritti.</p></div>
        <button class="ir-btn ir-btn-primary" data-a="resume" ${jobActive() ? 'disabled' : ''}>${I('spark')} Completa i capitoli mancanti (${pending.length})</button></div>`
      : `<div class="ir-done-banner ir-rise"><span>${I('check')}</span><div><h3>Il report è pronto</h3><p>Ogni numero evidenziato è cliccabile e porta alla sua fonte. Il report per il cliente è pulito: niente nomi di file, operatori o note di lavorazione.</p></div>
        <button class="ir-btn ir-btn-primary" data-a="docx" data-kind="cliente">${I('download')} Word</button>
        <button class="ir-btn ir-btn-primary" data-a="pdf">${I('download')} PDF</button></div>`;

    return `${banner}
      <div class="ir-viewer">
      <aside class="ir-toc ir-card">
        <h3>Indice</h3><ol>${toc}</ol>
        <h3 class="ir-toc-int">Uso interno dello studio</h3><ol>${tocInt}</ol>
        <div class="ir-toc-actions">
          <button class="ir-btn ir-btn-primary" data-a="docx" data-kind="cliente">${I('download')} Report per il cliente (.docx)</button>
          <button class="ir-btn ir-btn-ghost" data-a="docx" data-kind="audit">${I('shield')} Fascicolo di audit interno (.docx)</button>
          <button class="ir-btn ir-btn-primary" data-a="pdf">${I('download')} Report per il cliente (PDF)</button>
          <button class="ir-btn ir-btn-ghost" data-a="print">${I('print')} Stampa dal browser</button>
          <button class="ir-btn ir-btn-ghost" data-a="write" ${jobActive() ? 'disabled' : ''}>${I('refresh')} Rigenera tutto</button>
        </div>
        <p class="ir-muted">Il fascicolo di audit (checklist, controlli di quadratura, tracciabilità di ogni numero, citazioni) resta allo studio. I file Word si aprono anche in Google Docs.</p>
      </aside>
      <article class="ir-paper">
        ${outdated.length ? `<div class="ir-alert ir-alert-warn"><div><strong>Capitoli scritti su dati poi modificati:</strong> ${outdated.map((s) => esc(s.title)).join(' · ')}. Tabelle e testo di questi capitoli possono non coincidere con grafici e indicatori aggiornati.</div></div>` : ''}
        ${pending.length ? `<div class="ir-alert ir-alert-error"><div><strong>Capitoli previsti e non generati:</strong><ul>${pending.map((p) => `<li>${esc(p.title)} — ${p.status === 'error' ? 'errore: ' + esc(p.error || 'causa non registrata') : 'stesura non eseguita (elaborazione interrotta)'}</li>`).join('')}</ul></div></div>` : ''}
        ${rewriteErr.length ? `<div class="ir-alert ir-alert-warn">Rigenerazione non riuscita, è stata mantenuta la versione precedente: ${rewriteErr.map(([s, e]) => `${esc(sectionTitle(s))} (${esc(e.rewrite_error.msg)})`).join(' · ')}</div>` : ''}
        ${skipped.length ? `<div class="ir-alert ir-alert-info">Capitoli esclusi perché privi di indicatori calcolabili con i documenti forniti: ${skipped.map(([s]) => esc(sectionTitle(s))).join(', ')}. Sono elencati nella checklist interna.</div>` : ''}
        ${ctxBox}
        ${m.meta.perimetro_parziale ? `<div class="ir-alert ir-alert-warn">Il report non contiene tutte le analisi previste dalla finalità «${esc(m.meta.finalita_dichiarata)}»: in copertina la finalità è riportata come perimetro parziale e la premessa elenca le analisi mancanti.</div>` : ''}
        ${allWarn ? `<div class="ir-alert ir-alert-warn">Il testo contiene ${allWarn} avvisi (numeri non collegati a una fonte o riferimenti non validi, evidenziati in giallo/rosso). Verificali prima della consegna.</div>` : ''}
        <div class="ir-cover">
          <svg class="ir-cv-art" viewBox="0 0 400 400" aria-hidden="true"><circle cx="330" cy="70" r="150" fill="#009fe3" opacity=".08"/><circle cx="380" cy="10" r="90" fill="#009fe3" opacity=".10"/><circle cx="250" cy="120" r="34" fill="#00c2ff" opacity=".12"/></svg>
          <div class="ir-band"></div>
          <div class="ir-cover-body">
            <div class="ir-cv-top">${m.meta.logo ? `<img class="ir-cv-logo" src="${esc(m.meta.logo)}" alt="${esc(m.meta.studio)}">` : `<span class="ir-cv-studio">${esc(m.meta.studio)}</span>`}<span class="ir-cv-conf">Documento riservato</span></div>
            ${m.meta.bozza ? '<div class="ir-cv-draft">BOZZA — NON DEFINITIVA</div>' : ''}
            <div class="ir-cv-kicker">${esc((m.meta.sottotitolo || 'Analisi Economico-Finanziaria e Strategica').toUpperCase())}</div>
            <div class="ir-cv-for">Preparato per</div>
            <div class="ir-cv-name">${esc(m.meta.ragione_sociale)}</div>
            <div class="ir-cv-meta">${esc(m.meta.forma)}${m.meta.piva ? ' · P.IVA ' + esc(m.meta.piva) : ''} · ${esc(m.meta.periodo.charAt(0).toUpperCase() + m.meta.periodo.slice(1))}</div>
            ${(m.meta.cover_kpis || []).length ? `<div class="ir-cv-kpis">${m.meta.cover_kpis.map((k) => `<div class="ir-cv-kpi"><span>${esc(k.label)}</span><b>${esc(k.value)}</b><small>${esc(k.note)}</small></div>`).join('')}</div>` : ''}
            ${m.meta.cover_summary && m.meta.cover_summary.year ? `<div class="ir-cv-sum"><span class="ir-cv-sum-t">Gli indicatori dell'esercizio ${esc(m.meta.cover_summary.year)} in sintesi</span>
              <span class="ir-cv-chip good"><i>✓</i>${m.meta.cover_summary.good} adeguati</span><span class="ir-cv-chip warn"><i>!</i>${m.meta.cover_summary.warn} da tenere d'occhio</span><span class="ir-cv-chip bad"><i>✕</i>${m.meta.cover_summary.bad} critici</span>${m.meta.cover_summary.note ? `<small class="ir-cv-sum-n">${esc(m.meta.cover_summary.note)}</small>` : ''}</div>` : ''}
            <div class="ir-cv-foot">
              <div><strong>${esc(m.meta.data)}</strong><br>Finalità: ${esc(m.meta.finalita)}</div>
              <div class="ir-cv-sign">${esc(m.meta.studio)}${m.meta.sito ? ' · ' + esc(m.meta.sito) : ''}${m.meta.consulente ? `<br>${esc(m.meta.consulente).replace(/\n/g, '<br>')}` : ''}</div>
            </div>
          </div>
        </div>
        ${dash.length ? `<section id="ir-cruscotto" class="ir-doc-sec ir-dashboard"><h1>Cruscotto di sintesi</h1><p class="ir-dash-intro">${esc(m.meta.ragione_sociale)} in sintesi: i numeri, gli andamenti e i giudizi principali dell'analisi, calcolati sui dati riportati nel documento.</p>${dash.map(chartFig).join('')}</section>` : ''}
        <section id="ir-premessa" class="ir-doc-sec"><h1>Premessa metodologica</h1>${renderBlocks(m.premessa)}</section>
        ${sections}
        <section id="ir-documentazione" class="ir-doc-sec"><h1>Documentazione esaminata e perimetro dell'analisi</h1>${renderBlocks(m.documentazione || [])}</section>
        ${m.appendice && m.appendice.length ? `<section id="ir-appendice" class="ir-doc-sec"><h1>Appendice — Prospetti contabili riclassificati e indici</h1>${m.appendice.map(renderTable).join('')}</section>` : ''}
        <section id="ir-fonti" class="ir-doc-sec"><h1>Fonti normative e bibliografia</h1>${renderBlocks(m.fonti)}</section>
        <section id="ir-disclaimer" class="ir-doc-sec"><h1>Disclaimer professionale</h1>${renderBlocks(m.disclaimer)}</section>
        <section id="ir-checklist" class="ir-doc-sec ir-internal"><h1>Checklist delle operazioni</h1><div class="ir-alert ir-alert-info">Sezione a uso interno: non compare nel report per il cliente né nella stampa. È riportata nel fascicolo di audit.</div>${renderBlocks(m.checklist)}</section>
        ${apList.map(([id, x]) => renderAppendix(id, x)).join('')}
      </article>
    </div>`;
  }

  // Il file Word contiene i grafici come immagini: il browser converte gli stessi SVG in PNG
  // (a risoluzione doppia) e li invia al server, una sola volta per ciascun disegno.
  function svgToPng(svg, w, h) {
    return new Promise((resolve, reject) => {
      const img = new Image();
      img.onload = () => {
        const c = document.createElement('canvas');
        c.width = w * 2; c.height = h * 2;
        const ctx = c.getContext('2d');
        ctx.fillStyle = '#ffffff'; ctx.fillRect(0, 0, c.width, c.height);
        ctx.drawImage(img, 0, 0, c.width, c.height);
        resolve(c.toDataURL('image/png'));
      };
      img.onerror = () => reject(new Error('Conversione del grafico non riuscita.'));
      img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
    });
  }
  async function uploadCharts() {
    const m = S.doc && S.doc.model;
    if (!m) return;
    const all = [...(m.dashboard || []), ...m.sections.flatMap((s) => s.blocks.filter((b) => b.type === 'chart'))];
    S.chartsSent = S.chartsSent || {};
    const images = {};
    for (const c of all) {
      const key = `${c.id}@${c.hash}`;
      if (S.chartsSent[key]) continue;
      try { images[key] = await svgToPng(c.svg, c.w, c.h); } catch (e) { /* il grafico manca solo nel Word: i dati restano nelle tabelle */ }
    }
    if (!Object.keys(images).length) return;
    await api(`/reports/${S.rep.id}/charts`, { method: 'POST', json: { images } });
    Object.keys(images).forEach((k) => { S.chartsSent[k] = true; });
  }

  // Grafico del report: SVG costruito dal server con i soli valori del motore di calcolo.
  function chartFig(c) {
    return `<figure class="ir-chart" data-chart="${esc(c.id)}" data-hash="${esc(c.hash)}"><figcaption><strong>${esc(c.title)}</strong>${c.subtitle ? `<span>${esc(c.subtitle)}</span>` : ''}</figcaption><div class="ir-chart-svg">${c.svg}</div>${c.note ? `<p class="ir-chart-note">${esc(c.note)}</p>` : ''}</figure>`;
  }

  // Appendici di tracciabilità (uso interno): stesse voci del modello condiviso lato server.
  function renderAppendix(id, ap) {
    const line = (l) => `<div class="ir-ap-line ${l.style === 'i' ? 'ir-ap-i' : l.style === 'muted' ? 'ir-muted' : ''}">${l.k ? `<strong>${esc(l.k)}:</strong> ` : ''}${esc(l.v)}</div>`;
    const entries = ap.entries.map((e) => {
      if (e.n) return `<div class="ir-ap-entry" id="ir-cite-${e.n}"><div class="ir-ap-head"><span class="ir-ap-val">[${e.n}]</span> ${esc(e.source)}</div><div class="ir-ap-line ir-ap-i">${esc(e.text)}</div></div>`;
      return `<div class="ir-ap-entry"><div class="ir-ap-head">${esc(e.label)}: <span class="ir-ap-val">${esc(e.value)}</span></div>
        ${e.formula ? `<div class="ir-ap-line"><strong>Formula:</strong> ${esc(e.formula)}</div>` : ''}
        ${e.inputs && e.inputs.length ? `<ul class="ir-ap-inputs">${e.inputs.map((i) => `<li>${esc(i.sym)} = ${i.ref ? `<a href="#" class="ir-ref" data-a="trace" data-ref="${esc(i.ref)}">${esc(i.value)}</a>` : esc(i.value)}<span class="ir-muted">${esc(i.desc)}</span></li>`).join('')}</ul>` : ''}
        ${(e.lines || []).map(line).join('')}</div>`;
    }).join('');
    return `<section id="${id}" class="ir-doc-sec ir-appendix ir-internal"><h1>${esc(ap.title)}</h1><p>${esc(ap.intro)}</p>${entries}</section>`;
  }

  function renderInline(runs, sec) {
    return runs.map((r) => {
      const t = r.b ? (s) => `<strong>${s}</strong>` : (s) => s;
      switch (r.t) {
        case 'text': return t(esc(r.v));
        case 'ref': return t(`<a href="#" class="ir-ref" data-a="trace" data-ref="${esc(r.ref)}">${esc(r.v)}</a>`);
        case 'flag': return `<mark class="ir-flag" title="Numero scritto senza collegamento a una fonte: verificare">${esc(r.v)}</mark>`;
        case 'bad': return `<mark class="ir-badref">${esc(r.v)}</mark>`;
        case 'link': return `<a href="${esc(r.href)}" target="_blank" rel="noopener">${esc(r.v)}</a>`;
        case 'cite': return sec ? `<sup class="ir-internal"><a href="#" class="ir-cite" data-a="cite" data-sid="${sec.id}" data-c="${r.c}">[${(sec.cite_base || 0) + r.c + 1}]</a></sup>` : '';
        case 'src': return `<sup class="ir-internal"><a href="#" class="ir-cite" data-a="trace" data-ref="${esc(r.ref)}" title="Fonte del fatto riportato">fonte</a></sup>`;
        default: return '';
      }
    }).join('');
  }

  function renderBlocks(blocks, sec) {
    return blocks.map((b) => {
      switch (b.type) {
        case 'h2': return `<h2>${renderInline(b.inline, sec)}</h2>`;
        case 'p': return `<p>${renderInline(b.inline, sec)}</p>`;
        case 'ul': return `<ul>${b.items.map((i) => `<li>${renderInline(i, sec)}</li>`).join('')}</ul>`;
        case 'ol': return `<ol>${b.items.map((i) => `<li>${renderInline(i, sec)}</li>`).join('')}</ol>`;
        case 'table': return sec && sec.tables[b.id] ? renderTable(sec.tables[b.id]) : '';
        case 'chart': return chartFig(b);
        default: return '';
      }
    }).join('');
  }

  function renderTable(t) {
    return `<figure class="ir-tbl"><figcaption>${esc(t.title)}</figcaption><div class="ir-scroll"><table><thead><tr>${t.columns.map((c, i) => `<th class="${i ? 'ir-right' : ''}">${esc(c)}</th>`).join('')}</tr></thead><tbody>${t.rows.map((r) => `<tr class="${r.total ? 'tot' : ''}"><td>${esc(r.label)}</td>${r.cells.map((c) => `<td class="ir-right ${c.level ? 'l-' + c.level : ''}">${c.ref ? `<a href="#" class="ir-ref" data-a="trace" data-ref="${esc(c.ref)}">${esc(c.v)}</a>` : esc(c.v)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>${t.notes.length ? `<div class="ir-notes">${t.notes.map((n) => `<div>${esc(n)}</div>`).join('')}</div>` : ''}</figure>`;
  }

  // ------------------------------------------------------------------ pannello di tracciabilità

  function getNode(id) {
    const fromDoc = S.doc && S.doc.nodes && S.doc.nodes[id];
    const fromKpi = S.kpi && S.kpi.nodes && S.kpi.nodes[id];
    return S.rep.step === 5 ? fromDoc || fromKpi : fromKpi || fromDoc;
  }
  function getData(key) {
    const fromDs = S.dataset && S.dataset.entries.find((e) => e.key === key);
    const fromDoc = S.doc && S.doc.data && S.doc.data[key];
    return S.rep.step === 5 ? fromDoc || fromDs : fromDs || fromDoc;
  }
  function getInfo(id) {
    const list = (S.doc && S.doc.info) || (S.dataset && S.dataset.info) || [];
    return list.find((i) => i.id === id);
  }

  function sourceHtml(c) {
    if (!c) return '';
    const pos = c.page ? `pag. ${c.page}${c.pos ? ', ' + esc(c.pos) : ''}` : esc(c.pos || 'posizione n.d.');
    const ext = (S.rep.files.find((f) => f.id === c.file_id) || {}).ext;
    return `<div class="ir-src">
      <div>${I('file')} <strong>${esc(fileName(c.file_id))}</strong> — ${pos}</div>
      <div class="ir-quote">«${esc(c.quote)}»</div>
      <div class="ir-muted">${c.raw != null ? `Valore stampato: ${num(c.raw, 2)}${c.scale !== 1 ? ` × ${num(c.scale, 0)} (scala del documento)` : ''} · ` : ''}stato: ${c.stato === 'assente' ? 'voce assente nel prospetto (zero)' : 'rilevato'} · affidabilità: ${esc(c.aff)}${c.note ? ' · ' + esc(c.note) : ''}</div>
      <a class="ir-btn ir-btn-ghost ir-btn-sm" href="${fileUrl(c.file_id, ext === 'pdf' ? c.page : null)}" target="_blank" rel="noopener">${I('ext')} Apri il documento${c.page && ext === 'pdf' ? ' a pagina ' + c.page : ''}</a>
    </div>`;
  }

  function traceDrawer() {
    if (!S.trace.length) return '';
    const ref = S.trace[S.trace.length - 1];
    let body = '';
    if (ref.startsWith('K:')) {
      const n = getNode(ref.slice(2));
      if (!n) body = '<p>Indicatore non trovato.</p>';
      else {
        body = `<div class="ir-tr-kind">${I('chart')} Indicatore calcolato</div>
          <h2>${esc(n.label)}</h2><div class="ir-muted">Periodo: ${plabel(n.period)}</div>
          <div class="ir-tr-val ${n.eval ? 'l-' + n.eval.level : ''}">${nodeVal(n)}</div>
          ${n.eval ? `<div class="ir-tr-eval"><span class="ir-pill ir-pill-${n.eval.level}">${esc(n.eval.text)}</span> ${esc(n.eval.soglia)}<div class="ir-muted">Fonte della soglia: ${esc(n.eval.fonte)}</div></div>` : ''}
          <h3>Formula</h3><div class="ir-formula">${esc(n.formula)}</div>
          <h3>Valori utilizzati</h3>
          <table class="ir-table"><tbody>${n.inputs.map((i) => `<tr><td><strong>${esc(i.sym)}</strong><div class="ir-muted">${esc(i.label)}</div></td><td class="ir-right">${i.param ? `${i.value != null && Math.abs(i.value) < 1 && i.value !== 0 ? num(i.value * 100, 4) + '%' : num(i.value, 2)}<div class="ir-muted">parametro: ${esc(i.param)}</div>` : i.ref ? `<a href="#" data-a="trace" data-ref="${esc(i.ref)}">${inputVal(i)}</a><div class="ir-muted">${i.ref.startsWith('V:') ? 'dato dal documento →' : 'indicatore →'}</div>` : num(i.value)}</td></tr>`).join('')}</tbody></table>
          ${n.value == null ? `<div class="ir-alert ir-alert-warn"><div><strong>Non valutabile.</strong> ${esc(n.nv_reason || '')}${n.missing.length ? '<ul>' + n.missing.map((x) => `<li>${esc(x)}</li>`).join('') + '</ul>' : ''}</div></div>` : ''}
          ${n.note ? `<h3>Nota</h3><p>${esc(n.note)}</p>` : ''}`;
      }
    } else if (ref.startsWith('V:')) {
      const e = getData(ref.slice(2));
      if (!e) body = '<p>Dato non trovato.</p>';
      else {
        const s = e.source;
        const canAdvise = S.rep.step === 4 && S.dataset && e.candidates.length && (e.status === 'conflict' || e.status === 'to_verify' || e.candidates.length > 1);
        body = `<div class="ir-tr-kind">${I('file')} Dato estratto da documento</div>
          <h2>${esc(e.label)}</h2><div class="ir-muted">Periodo: ${plabel(e.period)}</div>
          <div class="ir-tr-val">${e.value == null ? 'non disponibile' : fmt(e.value, e.unit)}</div>
          ${e.status === 'conflict' ? `<div class="ir-alert ir-alert-error">${I('alert')}<div>Fonti discordanti: scegli il valore corretto.</div></div>` : ''}
          ${s && s.manual ? `<div class="ir-alert ir-alert-warn"><div>Inserito manualmente da ${esc(s.by)} il ${dateIt(s.at)}. Motivazione: ${esc(s.note)}</div></div>` : ''}
          ${e.verified ? `<div class="ir-alert ir-alert-ok">${I('check')}<div>Verificato da ${esc(e.verified.by)} il ${dateIt(e.verified.at)}.</div></div>` : ''}
          ${e.status === 'chosen' ? `<div class="ir-alert ir-alert-ok">${I('check')}<div>Valore scelto dal consulente tra fonti discordanti.</div></div>` : ''}
          ${e.status === 'auto' && e.auto ? `<div class="ir-alert ir-alert-info">${I('refresh')}<div>Fonti discordanti risolte con regola contabile. ${esc(e.auto.note)} Valori scartati: ${e.auto.discarded.map((x) => fmt(x.value, e.unit)).join(', ')}.</div></div>` : ''}
          ${e.candidates.length > 1 ? compareBars(e) : ''}
          <h3>${e.candidates.length > 1 ? `Fonti (${e.candidates.length})` : 'Fonte'}</h3>
          ${e.candidates.map((c, i) => `<div class="ir-cand-mini ${s && s.id === c.id ? 'sel' : ''}">${e.candidates.length > 1 ? `<span class="ir-cand-l c${i}">${LETTERS[i]}</span>` : ''}${sourceHtml(c)}${S.rep.step === 4 && e.candidates.length > 1 ? `<button class="ir-btn ir-btn-primary ir-btn-sm" data-a="choose" data-key="${esc(e.key)}" data-c="${c.id}">${I('check')} Usa questo valore (${fmt(c.value, e.unit)})</button>` : ''}</div>`).join('') || '<p class="ir-muted">Nessuna fonte documentale (dato manuale).</p>'}
          ${canAdvise ? advisorBox(e) : ''}
          ${S.rep.step === 4 ? entryActions(e) : ''}`;
      }
    } else if (ref.startsWith('I:')) {
      const i = getInfo(ref.slice(2));
      body = i ? `<div class="ir-tr-kind">Informazione dal documento</div><h2>${esc(C.info_fields[i.field] || i.field)}</h2><div class="ir-tr-val ir-tr-text">${esc(i.value)}</div>${sourceHtml({ ...i, raw: null, scale: 1, stato: 'rilevato', aff: '—' })}` : '<p>Informazione non trovata.</p>';
    } else if (ref.startsWith('CITE:')) {
      const [, sid, ci] = ref.split(':');
      const sec = S.doc.model.sections.find((x) => x.id === sid);
      const c = sec && sec.citations[+ci];
      if (c) {
        const src = c.src.kind === 'file' ? fileName(c.src.file_id) : c.src.kind === 'interview' ? 'Note dell\'intervista al management' : c.src.kind === 'norm' ? 'Riferimento normativo interno (maggio 2026)' : c.title;
        body = `<div class="ir-tr-kind">Citazione documentale</div><h2>${esc(src)}</h2>${c.page_start ? `<div class="ir-muted">Pagina ${c.page_start}${c.page_end && c.page_end !== c.page_start ? '-' + c.page_end : ''}</div>` : ''}<div class="ir-quote ir-quote-big">«${esc(c.cited_text)}»</div>${c.src.kind === 'file' ? `<a class="ir-btn ir-btn-ghost" href="${fileUrl(c.src.file_id, c.page_start)}" target="_blank" rel="noopener">${I('ext')} Apri il documento</a>` : ''}`;
      }
    } else if (ref === 'ADD') {
      body = addManualForm();
    } else if (ref.startsWith('EDIT:')) {
      body = editForm(ref.slice(5));
    }
    return `<div class="ir-drawer-bg" data-a="close-trace"></div><aside class="ir-drawer">
      <div class="ir-drawer-top">${S.trace.length > 1 ? `<button class="ir-btn ir-btn-ghost ir-btn-sm" data-a="trace-back">${I('left')} Indietro</button>` : '<span></span>'}<button class="ir-btn ir-btn-ghost ir-btn-sm" data-a="close-trace">${I('x')} Chiudi</button></div>
      ${body}</aside>`;
  }

  function inputVal(i) {
    if (i.ref.startsWith('K:')) { const n = getNode(i.ref.slice(2)); return n ? nodeVal(n) : 'n.d.'; }
    const e = getData(i.ref.slice(2));
    return e && e.value != null ? fmt(e.value, e.unit) : i.value != null ? num(i.value) : 'non disponibile';
  }

  function entryActions(e) {
    return `<h3>Azioni</h3><div class="ir-btns">
      ${e.status === 'to_verify' || (e.source && !e.verified && !e.source.manual) ? `<button class="ir-btn ir-btn-ghost" data-a="confirm" data-key="${esc(e.key)}">${I('check')} Ho verificato: il valore è corretto</button>` : ''}
      <button class="ir-btn ir-btn-ghost" data-a="edit" data-key="${esc(e.key)}">${I('pen')} Correggi manualmente</button>
      ${e.status !== 'excluded' ? `<button class="ir-btn ir-btn-ghost" data-a="exclude" data-key="${esc(e.key)}">${I('x')} Escludi questo dato</button>` : ''}
      ${e.override ? `<button class="ir-btn ir-btn-ghost" data-a="reset" data-key="${esc(e.key)}">${I('refresh')} Annulla l'intervento</button>` : ''}
    </div>`;
  }

  function editForm(key) {
    const e = getData(key);
    return `<div class="ir-tr-kind">${I('pen')} Correzione manuale</div><h2>${esc(e ? e.label : key)}</h2><div class="ir-muted">Periodo: ${plabel(key.split('@')[1])}</div>
      <form data-a="save-manual" data-key="${esc(key)}" class="ir-form">
        <label>Valore corretto (in euro, senza scala; usa il punto o la virgola per i decimali)<input name="value" required value="${e && e.value != null ? e.value : ''}"><small class="ir-muted" data-readback></small></label>
        <label>Nota obbligatoria: fonte del valore o motivo della correzione<textarea name="note" rows="3" required placeholder="es. Nota integrativa pag. 12, tabella debiti per scadenza: la quota oltre 12 mesi è 85.000"></textarea></label>
        <button class="ir-btn ir-btn-primary" type="submit">${I('check')} Salva correzione</button>
      </form>`;
  }

  function addManualForm() {
    const opts = Object.entries(C.dictionary).map(([k, d]) => `<option value="${k}">${esc(d.group)} — ${esc(d.label)}</option>`).join('');
    return `<div class="ir-tr-kind">${I('plus')} Inserimento manuale</div><h2>Aggiungi un dato mancante</h2>
      <p class="ir-muted">Usa questa funzione solo per dati presenti in un documento che l'estrazione non ha rilevato, o per dati comunicati formalmente dall'azienda. Il dato sarà marcato come "manuale" in tutte le tracce del report.</p>
      <form data-a="save-manual-new" class="ir-form">
        <label>Voce<select name="code">${opts}</select></label>
        <label>Periodo (AAAA per esercizi, AAAA-MM-GG per date, AAAA-MM per mesi della Centrale Rischi)<input name="period" required pattern="\\d{4}(-\\d{2}(-\\d{2})?)?"></label>
        <label>Valore (in euro, senza scala)<input name="value" required><small class="ir-muted" data-readback></small></label>
        <label>Nota obbligatoria: documento, pagina o motivazione<textarea name="note" rows="3" required></textarea></label>
        <button class="ir-btn ir-btn-primary" type="submit">${I('plus')} Aggiungi</button>
      </form>`;
  }

  // ------------------------------------------------------------------ render ed eventi

  function render() {
    const msg = S.msg ? `<div class="ir-toast ir-toast-${S.msg.type === 'error' ? 'error' : S.msg.type === 'ok' ? 'ok' : 'info'}"><span>${I(S.msg.type === 'error' ? 'alert' : S.msg.type === 'ok' ? 'check' : 'bulb')}</span><div>${esc(S.msg.text)}</div><button class="ir-x" data-a="close-msg">${I('x')}</button></div>` : '';
    const scrollY = window.scrollY;
    const drawer = document.querySelector('.ir-drawer');
    const dScroll = drawer ? drawer.scrollTop : 0;
    // la fabbrica animata non viene ricreata se il lavoro non è avanzato (le animazioni proseguono)
    const oldFactory = root.querySelector('.ir-factory');
    const oldTrackScroll = oldFactory ? oldFactory.querySelector('.ir-f-floor').scrollLeft : 0;
    root.innerHTML = msg + (S.view === 'list' ? viewList() : viewReport());
    const nf = root.querySelector('.ir-factory');
    if (nf && oldFactory && oldFactory.dataset.sig === nf.dataset.sig) {
      nf.replaceWith(oldFactory);
    } else if (nf) {
      if (oldFactory) { nf.querySelectorAll('.anim').forEach((x) => x.classList.remove('anim')); nf.classList.add('no-enter'); }
      const floor = nf.querySelector('.ir-f-floor');
      const run = nf.querySelector('.ir-st.run') || nf.querySelectorAll('.ir-st.done');
      const target = run && run.length !== undefined ? run[run.length - 1] : run;
      floor.scrollLeft = oldTrackScroll;
      if (target) setTimeout(() => floor.scrollTo({ left: Math.max(0, target.offsetLeft - floor.clientWidth / 2 + target.clientWidth / 2), behavior: 'smooth' }), 50);
      const w = nf.querySelector('.ir-f-walker.walking');
      if (w) setTimeout(() => w.classList.remove('walking'), 1700);
      tickTimers();
    }
    if (S.fx.pending) S.fx.factory = S.fx.pending;
    const jw = root.querySelector('.ir-js-walker.walking');
    if (jw) setTimeout(() => jw.classList.remove('walking'), 1500);
    if (S.view === 'report') S.prevStep = S.rep.step;
    if (S.view === 'report' && S.rep.step === 3) updateSelCount();
    window.scrollTo(0, scrollY);
    const nd = document.querySelector('.ir-drawer');
    if (nd) nd.scrollTop = dScroll;
    document.body.classList.toggle('ir-busy', S.busy);
  }

  // orologi e suggerimenti a rotazione nella fabbrica
  function tickTimers() {
    const now = Date.now() / 1000;
    root.querySelectorAll('[data-since]').forEach((el) => {
      const s = Math.max(0, Math.round(now - +el.dataset.since));
      el.textContent = `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')} trascorsi`;
    });
  }
  setInterval(tickTimers, 1000);
  let tipI = 0;
  setInterval(() => {
    const t = root.querySelector('[data-tip]');
    if (!t) return;
    tipI = (tipI + 1) % TIPS.length;
    t.classList.add('out');
    setTimeout(() => { t.textContent = TIPS[tipI]; t.classList.remove('out'); }, 350);
  }, 7000);

  const parseNum = (s) => {
    s = String(s).trim().replace(/[\s€']/g, '').replace(/[−–]/g, '-');
    if (/^\(.+\)$/.test(s)) s = '-' + s.slice(1, -1); // (1.234) = negativo, come nei bilanci
    // solo scritture non ambigue: 1.234.567,89 · 1234567,89 · 1234567.89
    if (/^-?\d{1,3}(\.\d{3})+(,\d+)?$/.test(s)) s = s.replace(/\./g, '').replace(',', '.');
    else if (/^-?\d+(,\d+)?$/.test(s)) s = s.replace(',', '.');
    else if (!/^-?\d+\.\d{1,2}$/.test(s)) throw new Error('Importo non riconosciuto: scrivilo come 1.234.567,89 oppure 1234567,89.');
    return Number(s);
  };

  async function override(key, type, extra = {}) {
    S.rep = await api(`/reports/${S.rep.id}/override`, { method: 'POST', json: { key, type, ...extra } });
    S.kpi = null;
    await loadDataset();
  }

  async function advise(key, refresh) {
    if (S.advising[key]) return;
    S.advising[key] = true;
    render();
    try {
      const a = await api(`/reports/${S.rep.id}/advise`, { method: 'POST', json: { key, refresh: !!refresh } });
      if (S.dataset) { if (!S.dataset.advice || Array.isArray(S.dataset.advice)) S.dataset.advice = {}; S.dataset.advice[key] = a; }
    } catch (e) { S.msg = { text: e.message, type: 'error' }; }
    delete S.advising[key];
    render();
  }

  root.addEventListener('click', (ev) => {
    const el = ev.target.closest('[data-a]');
    if (!el || el.tagName === 'FORM') return;
    const a = el.dataset.a;
    if (el.tagName === 'A' && el.getAttribute('href') === '#') ev.preventDefault();
    if (el.tagName === 'A' && el.getAttribute('href') !== '#' && !['trace', 'cite', 'entry', 'open'].includes(a)) return;
    switch (a) {
      case 'close-msg': S.msg = null; render(); break;
      case 'open': ev.preventDefault(); guard(() => openReport(+el.dataset.id)); break;
      case 'del-report':
        if (confirm('Eliminare definitivamente il report e i documenti caricati?')) guard(async () => { await api('/reports/' + el.dataset.id, { method: 'DELETE' }); await loadList(); });
        break;
      case 'back': stopPolling(); S.view = 'list'; S.rep = null; S.fx.factory = null; guard(loadList); break;
      case 'goto': guard(async () => {
        const step = +el.dataset.step;
        if (step === 4 && !S.dataset) await loadDataset();
        if (step === 5) await loadDoc();
        await save({ step });
        window.scrollTo(0, 0);
      }); break;
      case 'db-confirm':
        if (confirm('Confermi i dati di bilancio della banca dati senza confrontarli con il bilancio depositato? Ogni voce resterà segnata come confermata da te, con la nota, e potrai annullare la conferma voce per voce.')) {
          guard(async () => { const r = await api(`/reports/${S.rep.id}/openapi-confirm`, { method: 'POST' }); const n = r.confirmed; delete r.confirmed; S.rep = r; await loadDataset(); flash(`${plural(n, 'dato confermato', 'dati confermati')}: ora puoi calcolare gli indicatori.`, 'ok'); });
        }
        break;
      case 'lookup-check': {
        const svc = el.dataset.service === 'risk' ? 'risk' : 'company';
        const cur = svc === 'risk' ? S.lookupRisk : S.lookup;
        guard(async () => {
          const r = await api(`/reports/${S.rep.id}/openapi`, { method: 'POST', json: { request_id: cur.id, service: svc } });
          const res = { ...r.openapi, report: r.id }; delete r.openapi; S.rep = r;
          if (svc === 'risk') S.lookupRisk = res; else S.lookup = res;
        });
        break;
      }
      case 'lookup-apply': {
        const form = root.querySelector('form[data-a="save-profile"]');
        const fd = form ? Object.fromEntries(new FormData(form).entries()) : {};
        const profile = {};
        PROFILE_KEYS.forEach((k) => { if (fd[k] !== undefined) profile[k] = fd[k]; });
        root.querySelectorAll('[data-prop]').forEach((b) => {
          const x = b.checked && S.lookup.proposals.find((q) => q.field === b.dataset.prop);
          if (x) profile[x.field] = x.value;
        });
        guard(async () => {
          await save({ profile });
          S.lookup.proposals = S.lookup.proposals.map((x) => { const cur = String(S.rep.profile[x.field] || ''); return { ...x, current: cur, same: cur.trim().toLowerCase() === String(x.value).trim().toLowerCase() }; });
          flash('Anagrafica aggiornata con i dati della banca dati. Controlla i campi e scegli la finalità per proseguire.', 'ok');
        });
        break;
      }
      case 'save-interview': {
        const text = root.querySelector('[data-f="int-text"]').value;
        const date = root.querySelector('[data-f="int-date"]').value;
        guard(async () => { await save({ interview: { text, date } }); flash('Note dell\'intervista salvate.', 'ok'); });
        break;
      }
      case 'del-file':
        ev.preventDefault();
        if (confirm('Rimuovere il file e i dati estratti da esso?')) guard(async () => { S.rep = await api(`/reports/${S.rep.id}/files/${el.dataset.id}`, { method: 'DELETE' }); if (S.dataset) await loadDataset(); });
        break;
      case 'sel-preset': {
        const rec = recommendedSet();
        root.querySelectorAll('[data-sec]').forEach((b) => { if (!b.disabled) b.checked = el.dataset.p === 'all' ? true : el.dataset.p === 'none' ? false : rec.has(b.dataset.sec); });
        updateSelCount();
        break;
      }
      case 'save-sections': {
        const boxes = [...root.querySelectorAll('[data-sec]')];
        const unchecked = boxes.filter((b) => b.dataset.mand && !b.checked && !b.disabled);
        if (unchecked.length && !confirm(`Stai escludendo ${unchecked.length} capitoli obbligatori per la finalità scelta. Confermi?`)) return;
        const sel = boxes.filter((b) => b.checked).map((b) => b.dataset.sec);
        if (!sel.length) { flash('Seleziona almeno un capitolo.', 'error'); return; }
        guard(async () => { await save({ sections_selected: sel, step: 4 }); await loadDataset(); window.scrollTo(0, 0); });
        break;
      }
      case 'extract': guard(async () => { const r = await api(`/reports/${S.rep.id}/extract`, { method: 'POST', json: {} }); S.rep.job = r.job; startPolling(); window.scrollTo({ top: 0, behavior: 'smooth' }); }); break;
      case 'reextract': guard(async () => { const r = await api(`/reports/${S.rep.id}/extract`, { method: 'POST', json: { files: [el.dataset.id] } }); S.rep.job = r.job; startPolling(); window.scrollTo({ top: 0, behavior: 'smooth' }); }); break;
      case 'cancel-job': guard(async () => { S.rep = await api(`/reports/${S.rep.id}/cancel`, { method: 'POST' }); stopPolling(); S.fx.factory = null; }); break;
      case 'filter': S.filter = el.dataset.f; render(); break;
      case 'entry': S.trace = ['V:' + el.dataset.key]; render(); break;
      case 'trace': ev.preventDefault(); S.trace.push(el.dataset.ref); render(); break;
      case 'cite': ev.preventDefault(); S.trace = ['CITE:' + el.dataset.sid + ':' + el.dataset.c]; render(); break;
      case 'trace-back': S.trace.pop(); render(); break;
      case 'close-trace': S.trace = []; render(); break;
      case 'add-manual': S.trace = ['ADD']; render(); break;
      case 'edit': S.trace.push('EDIT:' + el.dataset.key); render(); break;
      case 'edit-direct': S.trace = ['V:' + el.dataset.key, 'EDIT:' + el.dataset.key]; render(); break;
      case 'toggle-verify': S.openVerify = S.openVerify === el.dataset.key ? null : el.dataset.key; render(); break;
      case 'advise': advise(el.dataset.key, el.dataset.refresh); break;
      case 'choose': guard(async () => { await override(el.dataset.key, 'choice', { candidate: el.dataset.c }); flash('Valore scelto: lo trovi tra gli interventi manuali, con la tua firma.', 'ok'); }); break;
      case 'confirm': guard(async () => { await override(el.dataset.key, 'confirm'); }); break;
      case 'exclude': {
        const note = prompt('Motivo dell\'esclusione (obbligatorio):');
        if (note && note.trim().length >= 5) guard(async () => { await override(el.dataset.key, 'exclude', { note }); });
        break;
      }
      case 'reset': guard(async () => { await override(el.dataset.key, 'reset'); }); break;
      case 'compute': guard(async () => {
        const r = await api(`/reports/${S.rep.id}/compute`, { method: 'POST' });
        S.rep = r;
        S.kpi = { ...r.kpi, nodes: r.kpi_full.nodes, checks: r.kpi_full.checks, periods: r.kpi_full.periods };
        flash('Indicatori calcolati: controlla il cruscotto e le quadrature.', 'ok');
      }); break;
      case 'approve': {
        if (S.kpi.approved_at) { guard(async () => { await save({ step: 5 }); await loadDoc(); window.scrollTo(0, 0); }); break; }
        const why = (S.rep.derived.reserve || []).join(' e ');
        let note = '';
        if (why) {
          note = prompt(`ATTENZIONE: ci sono ${why}.\n\nPuoi approvare con riserva: la premessa del report dirà che una parte dei valori è provvisoria. Scrivi il motivo (almeno 15 caratteri, resta nel fascicolo di audit):`, '');
          if (note === null) return;
          if (note.trim().length < 15) { flash('Per approvare con riserva serve una motivazione di almeno 15 caratteri.', 'error'); return; }
        } else if (!confirm('Confermi che dati e KPI sono corretti e possono essere usati per la stesura del report?')) return;
        guard(async () => { S.rep = await api(`/reports/${S.rep.id}/approve`, { method: 'POST', json: { note } }); S.kpi = S.rep.kpi; await loadDoc(); window.scrollTo(0, 0); });
        break;
      }
      case 'realign': guard(async () => { const r = await api(`/reports/${S.rep.id}/write`, { method: 'POST', json: { sections: S.doc.model.outdated.map((s) => s.id) } }); S.rep.job = r.job; startPolling(); window.scrollTo({ top: 0, behavior: 'smooth' }); }); break;
      case 'write':
        if (S.rep.report && (S.rep.report.generated_at || Object.keys(S.rep.report.sections || {}).length) && !confirm('Rigenerare l\'intero report? Tutti i capitoli già scritti saranno sostituiti e la stesura verrà rieseguita per intero.')) return;
        guard(async () => { const r = await api(`/reports/${S.rep.id}/write`, { method: 'POST', json: {} }); S.rep.job = r.job; S.rep.report = { sections: {} }; startPolling(); window.scrollTo({ top: 0, behavior: 'smooth' }); });
        break;
      case 'resume': guard(async () => { const r = await api(`/reports/${S.rep.id}/write`, { method: 'POST', json: { resume: true } }); S.rep.job = r.job; startPolling(); window.scrollTo({ top: 0, behavior: 'smooth' }); }); break;
      case 'rewrite': guard(async () => { const r = await api(`/reports/${S.rep.id}/write`, { method: 'POST', json: { sections: [el.dataset.sid] } }); S.rep.job = r.job; startPolling(); window.scrollTo({ top: 0, behavior: 'smooth' }); }); break;
      case 'print': printReport(); break;
      case 'pdf': window.location.href = `${B.rest}/reports/${S.rep.id}/pdf?_wpnonce=${encodeURIComponent(B.nonce)}`; break;
      case 'quick-run':
        if (confirm('Confermi i dati di bilancio della banca dati senza confrontarli con il bilancio depositato? Ogni voce resterà segnata come confermata da te. Se una quadratura non torna, il lavoro si ferma prima della stesura.')) guard(quickRun);
        break;
      case 'docx': guard(async () => {
        await uploadCharts();
        window.location.href = `${B.rest}/reports/${S.rep.id}/docx?kind=${el.dataset.kind}&_wpnonce=${encodeURIComponent(B.nonce)}`;
      }); break;
    }
  });

  root.addEventListener('submit', (ev) => {
    const f = ev.target;
    const a = f.dataset.a;
    ev.preventDefault();
    const fd = Object.fromEntries(new FormData(f).entries());
    if (a === 'create') {
      guard(async () => { const r = await api('/reports', { method: 'POST', json: { title: fd.title } }); await openReport(r.id); });
    } else if (a === 'quick') {
      guard(() => quickCheckup(fd.code.trim()));
    } else if (a === 'lookup') {
      guard(async () => {
        const r = await api(`/reports/${S.rep.id}/openapi`, { method: 'POST', json: { code: fd.code, refresh: !!fd.refresh } });
        S.lookup = { ...r.openapi, report: r.id }; delete r.openapi; S.rep = r;
        if ((B.openapi || {}).risk && S.lookup.status === 'done') {
          // storico di bilancio e rischi: un errore qui non annulla l'anagrafica già acquisita
          try {
            const r2 = await api(`/reports/${S.rep.id}/openapi`, { method: 'POST', json: { code: fd.code, refresh: !!fd.refresh, service: 'risk' } });
            S.lookupRisk = { ...r2.openapi, report: r2.id }; delete r2.openapi; S.rep = r2;
          } catch (e) { S.lookupRisk = { status: 'error', message: e.message, report: S.rep.id }; }
        }
      });
    } else if (a === 'save-profile') {
      const profile = {};
      PROFILE_KEYS.forEach((k) => { if (fd[k] !== undefined) profile[k] = fd[k]; });
      guard(async () => { await save({ profile, step: 2 }); window.scrollTo(0, 0); });
    } else if (a === 'save-manual') {
      guard(async () => { await override(f.dataset.key, 'manual', { value: parseNum(fd.value), note: fd.note }); S.trace = ['V:' + f.dataset.key]; });
    } else if (a === 'save-manual-new') {
      guard(async () => { const key = fd.code + '@' + fd.period; await override(key, 'manual', { value: parseNum(fd.value), note: fd.note }); S.trace = ['V:' + key]; });
    }
  });

  // rilegge l'importo mentre si scrive: «1.234» e «1,234» si confondono facilmente
  root.addEventListener('input', (ev) => {
    const out = ev.target.name === 'value' && ev.target.parentElement.querySelector('[data-readback]');
    if (!out) return;
    if (!ev.target.value.trim()) { out.textContent = ''; return; }
    try { out.textContent = 'Sarà salvato: ' + parseNum(ev.target.value).toLocaleString('it-IT', { minimumFractionDigits: 2, maximumFractionDigits: 2, useGrouping: 'always' }); } catch (e) { out.textContent = e.message; }
  });

  root.addEventListener('change', (ev) => {
    const el = ev.target;
    if (el.dataset.upload) { uploadFiles(el.dataset.upload, [...el.files]); return; }
    if (el.dataset.sec) { updateSelCount(); return; }
    if (el.name === 'finalita') { root.querySelectorAll('.ir-choice').forEach((c) => c.classList.toggle('on', c.querySelector('input').checked)); return; }
    if (el.dataset.p) {
      const p = {};
      p[el.dataset.p] = el.type === 'checkbox' ? el.checked : el.value;
      guard(async () => { await save({ params: p }); });
    }
  });

  // trascina e rilascia sui documenti
  root.addEventListener('dragover', (ev) => { const d = ev.target.closest('[data-drop]'); if (d) { ev.preventDefault(); d.classList.add('drag'); } });
  root.addEventListener('dragleave', (ev) => { const d = ev.target.closest('[data-drop]'); if (d && !d.contains(ev.relatedTarget)) d.classList.remove('drag'); });
  root.addEventListener('drop', (ev) => { const d = ev.target.closest('[data-drop]'); if (d) { ev.preventDefault(); d.classList.remove('drag'); uploadFiles(d.dataset.drop, [...ev.dataTransfer.files]); } });
  document.addEventListener('keydown', (ev) => { if (ev.key === 'Escape' && S.trace.length) { S.trace = []; render(); } });

  function printReport() {
    const paper = document.querySelector('.ir-paper');
    if (!paper) return;
    const w = window.open('', '_blank');
    const css = [...document.querySelectorAll('link[rel="stylesheet"]')].filter((l) => l.href.includes('integra-report')).map((l) => `<link rel="stylesheet" href="${l.href}">`).join('');
    // stampa del report per il cliente: niente parti interne, evidenziazioni di lavoro o collegamenti
    const clone = paper.cloneNode(true);
    clone.querySelectorAll('.ir-internal, .ir-sec-tools, .ir-alert').forEach((el) => el.remove());
    clone.querySelectorAll('mark.ir-flag, mark.ir-badref').forEach((el) => el.replaceWith(document.createTextNode(el.textContent)));
    clone.querySelectorAll('a.ir-ref').forEach((el) => el.replaceWith(document.createTextNode(el.textContent)));
    w.document.write(`<!doctype html><html lang="it"><head><meta charset="utf-8"><title>${esc(S.rep.profile.ragione_sociale)} — Report</title>${css}</head><body class="ir-print"><table class="ir-print-frame"><thead><tr><td><div class="ir-print-space"></div></td></tr></thead><tbody><tr><td><article class="ir-paper">${clone.innerHTML}</article></td></tr></tbody><tfoot><tr><td><div class="ir-print-space"></div></td></tr></tfoot></table></body></html>`);
    w.document.close();
    setTimeout(() => w.print(), 600);
  }

  // avvio
  guard(loadList);
})();
