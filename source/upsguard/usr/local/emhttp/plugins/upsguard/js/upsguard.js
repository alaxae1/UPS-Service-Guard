/*!
 * UPS Service Guard - WebGUI (vanilla JS, no dependencies).
 * - Data-only refresh: the dashboard polls api.php?action=status and patches the DOM in place
 *   (no page reloads, no flicker). Polling pauses while the browser tab is hidden.
 * - Every string from the server is inserted with textContent (no innerHTML with data).
 * - Destructive actions always ask for confirmation in a modal.
 */
(function () {
  'use strict';

  var root = document.getElementById('ugApp');
  if (!root) { return; }
  var BASE = root.getAttribute('data-base') || '/plugins/upsguard';
  var API = BASE + '/api.php';
  var SPRITE = BASE + '/images/icons.svg';
  var POLL_MS = 5000;

  var RE_DOCKER = /^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/;
  var RE_VM = /^[\p{L}\p{N}][\p{L}\p{N} ._()+-]{0,63}$/u;

  var L = {
    tabs: { dash: 'Pulpit', services: 'Usługi', stages: 'Etapy', protect: 'Ochrona', settings: 'Ustawienia', history: 'Historia i logi' },
    power: { online: 'Zasilanie sieciowe', onbatt: 'Praca na baterii', unknown: 'Stan nieznany' },
    phase: { idle: 'Normalna praca', onbatt: 'Obsługa zaniku zasilania', shutdown: 'Wyłączanie (etap krytyczny)' },
    status: { running: 'działa', paused: 'wstrzymana', stopped: 'zatrzymana', missing: 'nie istnieje', unknown: 'nieznany', unavailable: 'usługa niedostępna' },
    action: { keep: 'Pozostaw działające', stop: 'Zatrzymaj', pause: 'Wstrzymaj (pause)', signal: 'Wyślij sygnał', start: 'Uruchom' },
    type: { docker: 'Kontener Docker', vm: 'Maszyna wirtualna', shell: 'Polecenie shell' }
  };

  var S = {
    tab: 'dash', cfg: null, saved: '', status: null, discover: null, signals: [], timer: null,
    sig: {}, upsDefault: '', busy: false, open: new Set()
  };

  // ------------------------------------------------------------------ helpers
  function h(tag, attrs) {
    var e = document.createElement(tag);
    if (attrs) {
      Object.keys(attrs).forEach(function (k) {
        var v = attrs[k];
        if (v === null || v === undefined || v === false) { return; }
        if (k === 'class') { e.className = v; } else if (k === 'text') { e.textContent = v; } else if (k.slice(0, 2) === 'on') { e.addEventListener(k.slice(2), v); } else if (v === true) { e.setAttribute(k, ''); } else { e.setAttribute(k, v); }
      });
    }
    for (var i = 2; i < arguments.length; i++) { add(e, arguments[i]); }
    return e;
  }
  function add(parent, c) {
    if (c === null || c === undefined || c === false) { return; }
    if (Array.isArray(c)) { c.forEach(function (x) { add(parent, x); }); return; }
    parent.appendChild(typeof c === 'string' || typeof c === 'number' ? document.createTextNode(String(c)) : c);
  }
  function icon(name, cls) {
    var NS = 'http://www.w3.org/2000/svg';
    var s = document.createElementNS(NS, 'svg');
    s.setAttribute('class', 'ic' + (cls ? ' ' + cls : ''));
    s.setAttribute('aria-hidden', 'true');
    var u = document.createElementNS(NS, 'use');
    u.setAttribute('href', SPRITE + '#i-' + name);
    s.appendChild(u);
    return s;
  }
  function clear(e) { while (e.firstChild) { e.removeChild(e.firstChild); } return e; }
  function fmtDur(sec) {
    if (sec === null || sec === undefined || isNaN(sec)) { return '–'; }
    sec = Math.max(0, Math.round(sec));
    var hh = Math.floor(sec / 3600), mm = Math.floor((sec % 3600) / 60), ss = sec % 60;
    if (hh) { return hh + ' h ' + mm + ' min'; }
    if (mm) { return mm + ' min ' + (ss < 10 ? '0' : '') + ss + ' s'; }
    return ss + ' s';
  }
  function fmtTime(ts) {
    var d = new Date(ts * 1000);
    var today = new Date();
    var t = d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    return d.toDateString() === today.toDateString() ? t : d.toLocaleDateString([], { day: '2-digit', month: '2-digit' }) + ' ' + t;
  }
  function clone(o) { return JSON.parse(JSON.stringify(o)); }
  function svcName(s) { return s.label || s.target || '(bez nazwy)'; }
  function isProtected(s) {
    return (S.cfg ? S.cfg.protected : []).some(function (p) { return p.type === s.type && p.target.toLowerCase() === String(s.target).toLowerCase(); });
  }

  function api(action, data) {
    var opts = { credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
    var url = API + '?action=' + encodeURIComponent(action);
    if (data !== undefined) {
      var body = new URLSearchParams();
      body.set('action', action);
      // Unraid checks and then REMOVES csrf_token from $_POST, so it is sent a second time as ug_csrf
      var token = typeof window.csrf_token === 'string' ? window.csrf_token : '';
      body.set('csrf_token', token);
      body.set('ug_csrf', token);
      body.set('data', JSON.stringify(data));
      opts.method = 'POST';
      opts.headers['X-CSRF-Token'] = token;
      opts.body = body;
    }
    return fetch(url, opts).then(function (r) {
      return r.json().catch(function () { return { ok: false, error: 'HTTP ' + r.status }; });
    }).catch(function (e) { return { ok: false, error: String(e) }; });
  }

  function toast(msg, ok) {
    var old = root.querySelector('.toast');
    if (old) { old.remove(); }
    var t = h('div', { class: 'toast glass ' + (ok === false ? 'bad' : 'ok'), role: 'status' }, icon(ok === false ? 'triangle-alert' : 'circle-check'), h('span', { text: msg }));
    root.appendChild(t);
    setTimeout(function () { t.remove(); }, 4200);
  }

  /** Modal; resolves true when confirmed. */
  function modal(opts) {
    return new Promise(function (resolve) {
      var close = function (v) { scrim.remove(); document.removeEventListener('keydown', onKey); resolve(v); };
      var onKey = function (e) { if (e.key === 'Escape') { close(false); } };
      var foot = h('div', { class: 'foot' });
      if (opts.cancel !== false) { foot.appendChild(h('button', { class: 'btn ghost', type: 'button', onclick: function () { close(false); } }, opts.cancelText || 'Anuluj')); }
      var okBtn = h('button', { class: 'btn ' + (opts.danger ? 'danger' : 'primary'), type: 'button', onclick: function () { close(true); } }, opts.okIcon ? icon(opts.okIcon, 'sm') : null, opts.okText || 'OK');
      foot.appendChild(okBtn);
      var box = h('div', { class: 'modal glass', role: 'dialog', 'aria-modal': 'true' },
        h('h3', null, icon(opts.icon || 'info'), opts.title), h('div', { class: 'body' }, opts.body), foot);
      var scrim = h('div', { class: 'scrim', onclick: function (e) { if (e.target === scrim) { close(false); } } }, box);
      root.appendChild(scrim);
      document.addEventListener('keydown', onKey);
      okBtn.focus();
    });
  }

  // ------------------------------------------------------------------ shell
  var els = {};
  function buildShell() {
    clear(root);
    els.badges = h('div', { class: 'ug-badges' });
    var head = h('header', { class: 'ug-head' },
      h('div', { class: 'ug-brand' }, h('div', { class: 'ug-logo' }, icon('battery-charging', 'lg')),
        h('div', null, h('h1', { text: 'UPS Service Guard' }), h('p', { text: 'Zarządzanie usługami podczas pracy na UPS · v' + root.getAttribute('data-version') }))),
      els.badges);
    els.tabs = h('nav', { class: 'ug-tabs glass', role: 'tablist' });
    var tabIcons = { dash: 'gauge', services: 'layers', stages: 'list-ordered', protect: 'shield', settings: 'settings', history: 'history' };
    Object.keys(L.tabs).forEach(function (k) {
      els.tabs.appendChild(h('button', { class: 'ug-tab', role: 'tab', type: 'button', 'data-tab': k, 'aria-selected': String(k === S.tab), onclick: function () { switchTab(k); } }, icon(tabIcons[k], 'sm'), L.tabs[k]));
    });
    els.main = h('main');
    els.savebar = h('div', { class: 'savebar glass', hidden: true },
      h('span', { class: 'muted' }, icon('info', 'sm'), ' Masz niezapisane zmiany konfiguracji.'),
      h('div', { class: 'actions' },
        h('button', { class: 'btn ghost', type: 'button', onclick: discardChanges }, 'Odrzuć'),
        h('button', { class: 'btn primary', type: 'button', onclick: saveConfig }, icon('save', 'sm'), 'Zapisz')));
    add(root, [head, els.tabs, els.main, els.savebar]);
  }

  function switchTab(k) {
    S.tab = k;
    Array.prototype.forEach.call(els.tabs.children, function (b) { b.setAttribute('aria-selected', String(b.getAttribute('data-tab') === k)); });
    S.sig = {};
    render();
    if (k === 'services' || k === 'protect') { loadDiscover(false); }
    if (k === 'history') { loadLog(); }
  }

  function markDirty() {
    var dirty = JSON.stringify(S.cfg) !== S.saved;
    els.savebar.hidden = !dirty;
  }
  function discardChanges() { S.cfg = JSON.parse(S.saved); markDirty(); S.sig = {}; render(); }

  function saveConfig() {
    var errs = clientValidate();
    if (errs.length) { showErrors(errs); return; }
    api('save_config', S.cfg).then(function (r) {
      if (r.ok) {
        toast('Konfiguracja zapisana.');
        loadConfig().then(function () { S.sig = {}; render(); refresh(); });
      } else {
        showErrors(r.errors || [r.error || 'Nieznany błąd']);
      }
    });
  }
  function showErrors(errs) {
    modal({ title: 'Nie zapisano – popraw konfigurację', icon: 'triangle-alert', cancel: false, okText: 'Rozumiem',
      body: h('ul', null, errs.map(function (e) { return h('li', { text: e }); })) });
  }
  function clientValidate() {
    var e = [];
    S.cfg.services.forEach(function (s, i) {
      var n = '#' + (i + 1) + ' ' + svcName(s);
      if (s.type === 'docker' && !RE_DOCKER.test(s.target)) { e.push(n + ': nieprawidłowa nazwa kontenera'); }
      if (s.type === 'vm' && !RE_VM.test(s.target)) { e.push(n + ': nieprawidłowa nazwa VM'); }
      if (s.type === 'shell' && !s.label) { e.push(n + ': podaj nazwę usługi'); }
      if (s.type === 'shell' && s.action !== 'keep' && !s.cmd_stop) { e.push(n + ': brak polecenia stop'); }
      if (isProtected(s) && (s.action !== 'keep' || s.stop_on_shutdown)) { e.push(n + ': usługa jest chroniona – nie może być zatrzymywana'); }
    });
    return e;
  }

  // ------------------------------------------------------------------ badges / status
  function renderBadges() {
    var st = S.status;
    clear(els.badges);
    if (!st) { return; }
    var p = st.ups.power_state;
    add(els.badges, h('span', { class: 'chip ' + (p === 'online' ? 'ok' : p === 'onbatt' ? 'warn' : 'bad') }, h('span', { class: 'dot' }), L.power[p]));
    if (!st.enabled) { add(els.badges, h('span', { class: 'chip bad' }, icon('power', 'sm'), 'Wyłączona')); }
    if (st.dry_run) { add(els.badges, h('span', { class: 'chip info', title: 'Tryb testowy: akcje są tylko logowane' }, icon('flask-conical', 'sm'), 'DRY-RUN')); }
    var hk = st.hook;
    add(els.badges, h('span', { class: 'chip ' + (hk.flash && hk.live ? 'ok' : 'warn'), title: 'Integracja z hookami nut3' }, icon('plug', 'sm'),
      !hk.nut3 ? 'nut3 nie znaleziono' : (hk.flash && hk.live ? 'Hook NUT aktywny' : 'Hook NUT nieaktywny')));
    if (st.runner) { add(els.badges, h('span', { class: 'chip warn' }, icon('activity', 'sm'), 'Monitorowanie aktywne')); }
    root.setAttribute('data-power', p);
  }

  function refresh() {
    if (document.hidden) { return Promise.resolve(); }
    return api('status').then(function (r) {
      if (!r.ok) { return; }
      S.status = r;
      renderBadges();
      if (S.tab === 'dash') { renderDash(); }
      if (S.tab === 'history') { renderHistoryList(); }
    });
  }
  function startPolling() {
    if (S.timer) { clearInterval(S.timer); }
    S.timer = setInterval(refresh, POLL_MS);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { refresh(); } });
  }

  function loadConfig() {
    return api('config').then(function (r) {
      if (!r.ok) { toast('Nie można wczytać konfiguracji: ' + (r.error || ''), false); return; }
      S.cfg = r.config; S.saved = JSON.stringify(r.config); S.signals = r.signals || []; S.upsDefault = r.ups_default || '';
      S.cfgErrors = r.errors || [];
      markDirty();
    });
  }
  function loadDiscover(force) {
    if (S.discover && !force) { return Promise.resolve(); }
    return api('discover').then(function (r) { if (r.ok) { S.discover = r; S.sig = {}; render(); } });
  }

  // ------------------------------------------------------------------ render
  function render() {
    if (!S.cfg) { return; }
    var fn = { dash: renderDash, services: renderServices, stages: renderStages, protect: renderProtect, settings: renderSettings, history: renderHistory }[S.tab];
    fn();
  }

  // ---- dashboard (patched in place on every poll)
  function renderDash() {
    var st = S.status;
    if (!els.dash || !els.main.contains(els.dash.root)) { buildDash(); }
    if (!st) { return; }
    var d = els.dash, u = st.ups, state = st.state;
    // UPS gauge
    var charge = u.charge === null ? null : Math.round(u.charge);
    var C = 2 * Math.PI * 54;
    d.bar.setAttribute('stroke-dasharray', String(C));
    d.bar.setAttribute('stroke-dashoffset', String(C * (1 - (charge === null ? 0 : charge) / 100)));
    d.bar.style.stroke = charge === null ? 'rgba(255,255,255,.2)' : charge < 30 ? 'var(--ug-red)' : charge < 60 ? 'var(--ug-amber)' : 'var(--ug-green)';
    d.charge.textContent = charge === null ? '–' : charge + '%';
    d.runtime.textContent = fmtDur(u.runtime);
    d.load.textContent = u.load === null ? '–' : Math.round(u.load) + '%';
    d.power.textContent = u.power === null ? '–' : Math.round(u.power) + ' W';
    d.upsStatus.textContent = u.available ? (u.status || '–') : 'brak danych';
    d.upsName.textContent = (u.model ? u.model + ' · ' : '') + u.ups;
    d.upsErr.hidden = u.available;
    d.upsErr.lastChild.textContent = u.error ? ' ' + u.error : '';
    // phase
    var onSince = state.onbatt_since ? st.now - state.onbatt_since : null;
    d.phase.textContent = L.phase[state.phase] || state.phase;
    d.phaseInfo.textContent = state.phase === 'idle' ? 'Brak aktywnego zdarzenia.' :
      (state.power === 'online' && state.online_since ? 'Zasilanie wróciło ' + fmtDur(st.now - state.online_since) + ' temu – przywracanie po ' + S.cfg.general.restore_delay + ' s stabilnego zasilania.' :
        'Na baterii od ' + fmtDur(onSince) + (state.shutdown_reason ? ' · ' + state.shutdown_reason : ''));
    d.cfgWarn.hidden = !(st.config_errors && st.config_errors.length);
    // timeline
    var sig = JSON.stringify([state.phase, state.stages_done, state.shutdown_done, state.shutdown_requested, onSince === null ? -1 : Math.floor(onSince / 5)]);
    if (S.sig.timeline !== sig) {
      S.sig.timeline = sig;
      clear(d.timeline);
      var delay = S.cfg.general.onbatt_delay;
      add(d.timeline, step('Opóźnienie', 'clock', 'ignoruje zaniki < ' + delay + ' s',
        state.phase === 'idle' ? '' : (onSince !== null && onSince >= delay ? 'done' : 'active')));
      S.cfg.stages.forEach(function (sg) {
        var done = state.stages_done.indexOf(sg.id) >= 0;
        var cls = !sg.enabled ? 'off' : done ? 'done' : (state.phase === 'onbatt' && onSince !== null && onSince >= delay ? 'active' : '');
        add(d.timeline, step(sg.name, done ? 'circle-check' : 'layers', stageTrigger(sg), cls));
      });
      add(d.timeline, step('Wyłączenie', 'power', 'LOWBATT / FSD / ' + (S.cfg.general.shutdown_battery_below ? 'bateria < ' + S.cfg.general.shutdown_battery_below + '%' : 'NUT'),
        state.shutdown_done ? 'crit' : state.shutdown_requested ? 'crit' : ''));
    }
    // services table
    var ssig = JSON.stringify([st.services, state.services, S.cfg.services.length, S.saved.length]);
    if (S.sig.svc !== ssig) {
      S.sig.svc = ssig;
      clear(d.svcBody);
      var list = S.cfg.services.slice().sort(function (a, b) { return a.priority - b.priority; });
      if (!list.length) {
        add(d.svcBody, h('tr', null, h('td', { colspan: '5', class: 'empty' }, 'Brak skonfigurowanych usług – dodaj je w zakładce „Usługi”.')));
      }
      list.forEach(function (s) {
        var live = st.services[s.id] || 'unknown';
        var rec = state.services[s.id];
        add(d.svcBody, h('tr', null,
          h('td', null, h('div', { class: 'nm' }, icon(s.type === 'vm' ? 'monitor' : s.type === 'shell' ? 'terminal' : 'box', 'sm'), h('span', { text: svcName(s) }),
            isProtected(s) ? h('span', { class: 'chip info', title: 'Chroniona' }, icon('shield', 'sm')) : null)),
          h('td', null, h('span', { class: 'chip ' + (live === 'running' ? 'ok' : live === 'paused' ? 'warn' : live === 'stopped' ? '' : 'bad') }, L.status[live] || live)),
          h('td', { class: 'hide-sm' }, s.action === 'keep' ? '–' : L.action[s.action] + ' · etap ' + s.stage),
          h('td', { class: 'hide-sm mono' }, String(s.priority)),
          h('td', null, rec ? h('span', { class: 'chip warn', title: 'Zatrzymana przez wtyczkę (' + rec.ctx + ')' }, icon('pause', 'sm'), h('span', { class: 'lbl-sm', text: rec.dry ? 'dry-run' : 'przez upsguard' })) : '')));
      });
    }
    renderHistoryInto(d.hist, st.history.slice(0, 12), 'dash');
  }
  function step(title, ic, desc, cls) {
    return h('div', { class: 'step ' + (cls || '') }, h('div', { class: 't' }, icon(ic, 'sm'), h('span', { text: title })), h('div', { class: 'd', text: desc }));
  }
  function stageTrigger(sg) {
    var p = [];
    if (sg.after_seconds > 0) { p.push('po ' + fmtDur(sg.after_seconds)); }
    if (sg.battery_below > 0) { p.push('bateria < ' + sg.battery_below + '%'); }
    if (sg.runtime_below > 0) { p.push('czas < ' + fmtDur(sg.runtime_below)); }
    return p.length ? p.join(' lub ') : 'zaraz po opóźnieniu';
  }

  function buildDash() {
    clear(els.main);
    var d = els.dash = {};
    var NS = 'http://www.w3.org/2000/svg';
    var ring = document.createElementNS(NS, 'svg');
    ring.setAttribute('viewBox', '0 0 132 132');
    var track = document.createElementNS(NS, 'circle');
    track.setAttribute('class', 'track'); track.setAttribute('cx', '66'); track.setAttribute('cy', '66'); track.setAttribute('r', '54');
    d.bar = document.createElementNS(NS, 'circle');
    d.bar.setAttribute('class', 'bar'); d.bar.setAttribute('cx', '66'); d.bar.setAttribute('cy', '66'); d.bar.setAttribute('r', '54');
    ring.appendChild(track); ring.appendChild(d.bar);
    d.charge = h('b', { text: '–' });
    function metric(ic, label, key) { d[key] = h('strong', { text: '–' }); return h('div', { class: 'metric' }, h('small', null, icon(ic, 'sm'), label), d[key]); }
    d.upsName = h('span', { class: 'faint' });
    d.upsErr = h('div', { class: 'warnbox amber', hidden: true }, icon('triangle-alert', 'sm'), h('span', { text: '' }));
    var upsCard = h('section', { class: 'card glass' },
      h('div', { class: 'card-h' }, h('h2', null, icon('zap'), 'Stan UPS'), d.upsName),
      h('div', { class: 'ups-hero' }, h('div', { class: 'ring' }, ring, h('div', { class: 'lbl' }, d.charge, h('span', { text: 'bateria' }))),
        h('div', { class: 'metrics' }, metric('clock', 'Czas pracy', 'runtime'), metric('gauge', 'Obciążenie', 'load'), metric('activity', 'Moc', 'power'), metric('info', 'Status NUT', 'upsStatus'))),
      d.upsErr);

    d.phase = h('strong', { text: '–' });
    d.phaseInfo = h('span', { class: 'muted' });
    d.timeline = h('div', { class: 'timeline' });
    d.cfgWarn = h('div', { class: 'warnbox', hidden: true }, icon('triangle-alert', 'sm'), h('span', { text: 'Plik konfiguracji zawiera błędy – wtyczka jest wstrzymana. Otwórz zakładkę „Ustawienia” i zapisz poprawną konfigurację.' }));
    var stageSel = h('select', { 'aria-label': 'Etap do wykonania' },
      S.cfg.stages.map(function (sg) { return h('option', { value: String(sg.id), text: sg.name }); }), h('option', { value: 'shutdown', text: 'Etap wyłączenia' }));
    var phaseCard = h('section', { class: 'card glass' },
      h('div', { class: 'card-h' }, h('h2', null, icon('activity'), 'Aktywny etap')),
      h('div', { class: 'phase-line' }, d.phase, d.phaseInfo),
      d.timeline, d.cfgWarn,
      h('div', { class: 'actions', style: 'margin-top:1rem' },
        h('button', { class: 'btn primary', type: 'button', onclick: runSimulation }, icon('flask-conical', 'sm'), 'Test trybu (dry-run)'),
        h('span', { class: 'split' }, h('button', { class: 'btn', type: 'button', onclick: function () { runStage(stageSel.value); } }, icon('play', 'sm'), 'Wykonaj etap ręcznie'), stageSel),
        h('button', { class: 'btn', type: 'button', onclick: restoreNow }, icon('rotate-ccw', 'sm'), 'Przywróć usługi')));

    d.svcBody = h('tbody');
    var svcCard = h('section', { class: 'card glass' },
      h('div', { class: 'card-h' }, h('h2', null, icon('layers'), 'Usługi'), h('button', { class: 'btn ghost', type: 'button', onclick: function () { switchTab('services'); } }, 'Edytuj')),
      h('table', { class: 'tbl' }, h('thead', null, h('tr', null, h('th', { text: 'Usługa' }), h('th', { text: 'Stan' }), h('th', { class: 'hide-sm', text: 'Na baterii' }), h('th', { class: 'hide-sm', text: 'Prio' }), h('th', { text: '' }))), d.svcBody));
    d.hist = h('div', { class: 'hist' });
    var histCard = h('section', { class: 'card glass' },
      h('div', { class: 'card-h' }, h('h2', null, icon('history'), 'Ostatnie zdarzenia'), h('button', { class: 'btn ghost', type: 'button', onclick: function () { switchTab('history'); } }, 'Wszystkie')),
      d.hist);
    d.root = h('div', { class: 'grid dash' }, upsCard, phaseCard, h('div', { class: 'span-all grid two' }, svcCard, histCard));
    els.main.appendChild(d.root);
    S.sig = {};
  }

  function renderHistoryInto(box, items, key) {
    var sig = JSON.stringify(items.length ? [items.length, items[0].at, items[0].msg] : []);
    if (S.sig['hist' + key] === sig) { return; }
    S.sig['hist' + key] = sig;
    clear(box);
    if (!items.length) { add(box, h('div', { class: 'empty', text: 'Brak zdarzeń.' })); return; }
    var ic = { onbatt: 'battery-warning', online: 'plug', stage: 'layers', shutdown: 'power', action: 'circle-check', restore: 'rotate-ccw', error: 'triangle-alert',
      blocked: 'shield-alert', dry: 'flask-conical', simulate: 'flask-conical', manual: 'play', comm: 'activity', boot: 'server', skip: 'info', idle: 'circle-check' };
    items.forEach(function (it) {
      add(box, h('div', { class: 'hist-row ' + it.level }, icon(ic[it.type] || 'info', 'sm'), h('span', { class: 'when', text: fmtTime(it.at) }), h('span', { text: it.msg })));
    });
  }

  // ---- actions
  function runSimulation() {
    api('simulate', {}).then(function (r) {
      if (!r.ok) { toast(r.error || 'Błąd symulacji', false); return; }
      var p = r.plan;
      function rows(list, verbOverride) {
        if (!list.length) { return h('p', { class: 'faint', text: 'Brak akcji.' }); }
        return h('ol', null, list.map(function (a) {
          var verb = verbOverride || (a.action === 'signal' ? 'Wyślij ' + a.signal + ' do' : L.action[a.action]);
          return h('li', null, verb + ' ' + a.name + ' (prio ' + a.priority + ', teraz: ' + (L.status[a.status] || a.status) + ')',
            a.note ? h('span', { class: 'chip warn', style: 'margin-left:.4rem' }, a.note) : null);
        }));
      }
      var body = h('div', null,
        h('div', { class: 'warnbox blue' }, icon('info', 'sm'), h('span', { text: 'Symulacja niczego nie wykonała. Etap 1 zaczyna się po ' + p.delay + ' s pracy na baterii.' + (p.dry_run ? ' Wtyczka działa w trybie DRY-RUN.' : '') })),
        p.stages.map(function (sg) {
          var cfgStage = S.cfg.stages.filter(function (x) { return x.id === sg.id; })[0] || sg;
          return h('div', { class: 'plan-sec' }, h('h4', { text: sg.name + (sg.enabled ? '' : ' (wyłączony)') + ' – ' + stageTrigger(cfgStage) }), rows(sg.actions));
        }),
        h('div', { class: 'plan-sec' }, h('h4', { text: 'Etap wyłączenia (LOWBATT / FSD)' }), rows(p.shutdown, 'Zatrzymaj')),
        h('div', { class: 'plan-sec' }, h('h4', { text: 'Po powrocie zasilania (kolejność przywracania)' }), rows(p.restore, 'Uruchom/wznów')));
      modal({ title: 'Test trybu (dry-run) – plan działania', icon: 'flask-conical', body: body, cancel: false, okText: 'Zamknij' });
      refresh();
    });
  }
  function runStage(st) {
    var label = st === 'shutdown' ? 'etap wyłączenia (zatrzyma wszystkie usługi „zatrzymaj przy wyłączeniu”)' : 'etap ' + st;
    var dry = S.status && S.status.dry_run;
    modal({ title: 'Wykonać ' + label + '?', icon: 'triangle-alert', danger: !dry, okText: dry ? 'Wykonaj (dry-run)' : 'Wykonaj teraz', okIcon: 'play',
      body: h('p', { text: dry ? 'Tryb DRY-RUN jest włączony – akcje zostaną tylko zapisane w logu.' : 'Usługi z tego etapu zostaną naprawdę zatrzymane/wstrzymane. Można je przywrócić przyciskiem „Przywróć usługi”.' }) })
      .then(function (ok) {
        if (!ok) { return; }
        api('run_stage', { stage: st }).then(function (r) { toast(r.ok ? 'Zlecono wykonanie – postęp w historii.' : (r.error || 'Błąd'), r.ok); setTimeout(refresh, 1500); });
      });
  }
  function restoreNow() {
    var onbatt = S.status && S.status.ups.power_state === 'onbatt';
    modal({ title: 'Przywrócić usługi?', icon: 'rotate-ccw', danger: onbatt, okText: 'Przywróć', okIcon: 'rotate-ccw',
      body: h('p', { text: (onbatt ? 'UWAGA: UPS nadal pracuje na baterii – uruchomienie usług skróci czas pracy. ' : '') + 'Zostaną uruchomione/wznowione usługi zatrzymane przez wtyczkę, w odwrotnej kolejności priorytetów.' }) })
      .then(function (ok) {
        if (!ok) { return; }
        api('restore', {}).then(function (r) { toast(r.ok ? 'Zlecono przywracanie.' : (r.error || 'Błąd'), r.ok); setTimeout(refresh, 1500); });
      });
  }

  // ---- services editor
  function field(label, input, hint) { return h('label', { class: 'f' }, label, input, hint ? h('span', { class: 'hint', text: hint }) : null); }
  function sel(value, options, onchange) {
    var s = h('select', { onchange: function () { onchange(s.value); } });
    options.forEach(function (o) { s.appendChild(h('option', { value: o[0], text: o[1], selected: String(o[0]) === String(value) })); });
    return s;
  }
  function num(value, min, max, onchange) {
    var i = h('input', { type: 'number', value: String(value), min: String(min), max: String(max), step: '1', inputmode: 'numeric' });
    i.addEventListener('input', function () {
      var v = parseInt(i.value, 10);
      var ok = !isNaN(v) && v >= min && v <= max && /^\d+$/.test(i.value);
      i.classList.toggle('invalid', !ok);
      if (ok) { onchange(v); }
    });
    return i;
  }
  function txt(value, onchange, attrs) {
    var i = h('input', Object.assign({ type: 'text', value: value || '', autocomplete: 'off', spellcheck: 'false' }, attrs || {}));
    i.addEventListener('input', function () { onchange(i.value); });
    return i;
  }
  function sw(label, checked, onchange) {
    var i = h('input', { type: 'checkbox', checked: !!checked, onchange: function () { onchange(i.checked); } });
    return h('label', { class: 'switch' }, i, h('span'), label);
  }

  function renderServices() {
    clear(els.main);
    var list = h('div', { class: 'svc-list' });
    var card = h('section', { class: 'card glass' },
      h('div', { class: 'card-h' }, h('h2', null, icon('layers'), 'Usługi zarządzane podczas zaniku zasilania'),
        h('div', { class: 'actions' },
          h('button', { class: 'btn', type: 'button', onclick: pickDiscovered }, icon('search', 'sm'), 'Dodaj wykryte'),
          h('button', { class: 'btn', type: 'button', onclick: function () { addService({ type: 'shell', label: '', action: 'stop' }); } }, icon('terminal', 'sm'), 'Polecenie shell'),
          h('button', { class: 'btn ghost icon', type: 'button', title: 'Odśwież listę kontenerów i VM', onclick: function () { loadDiscover(true); } }, icon('refresh-cw', 'sm')))),
      h('p', { class: 'muted', style: 'margin:-.3rem 0 .9rem' }, 'Priorytet: niższa liczba = zatrzymywana wcześniej, przywracana później. Każda zmiana wymaga zapisania.'),
      discoverNotes(), list);
    var sorted = S.cfg.services.map(function (s, i) { return [s, i]; }).sort(function (a, b) { return a[0].stage - b[0].stage || a[0].priority - b[0].priority; });
    if (!sorted.length) { add(list, h('div', { class: 'empty', text: 'Brak usług. Użyj „Dodaj wykryte”, aby wybrać kontenery i maszyny wirtualne.' })); }
    sorted.forEach(function (p) { add(list, serviceCard(p[0])); });
    add(els.main, card);
  }
  function discoverNotes() {
    var d = S.discover;
    if (!d) { return null; }
    var n = [];
    if (!d.docker.available) { n.push('Docker nie działa lub nie jest zainstalowany – kontenery będą pomijane bez błędu.'); }
    if (!d.vm.available) { n.push('Usługa VM (libvirt) nie działa – maszyny wirtualne będą pomijane bez błędu.'); }
    return n.length ? h('div', { class: 'warnbox amber', style: 'margin-bottom:.8rem' }, icon('info', 'sm'), h('span', { text: n.join(' ') })) : null;
  }

  function svcSummary(s) {
    var p = [s.action === 'signal' ? 'Sygnał ' + s.signal : L.action[s.action]];
    if (s.action !== 'keep') { p.push('etap ' + s.stage); }
    p.push('prio ' + s.priority);
    if (s.stop_on_shutdown) { p.push('stop przy wyłączeniu'); }
    if (s.restore) { p.push('przywracana'); }
    return p.join(' · ');
  }
  function serviceCard(s) {
    var c = h('div', { class: 'svc' + (s.enabled ? '' : ' disabled') + (S.open.has(s) ? ' open' : '') });
    var summary;
    function update(k, v, rerender) {
      s[k] = v; markDirty();
      if (rerender) { c.replaceWith(serviceCard(s)); } else { checkProt(); if (summary) { summary.textContent = svcSummary(s); } }
    }
    var warn = h('div', { class: 'warnbox', hidden: true }, icon('shield-alert', 'sm'), h('span', { text: 'Ta usługa jest na liście chronionych – nie może być zatrzymana, wstrzymana ani dostać sygnału. Ustaw „Pozostaw działające” i wyłącz „Zatrzymaj przy wyłączeniu”.' }));
    function checkProt() {
      var bad = isProtected(s) && (s.action !== 'keep' || s.stop_on_shutdown);
      warn.hidden = !bad;
      c.classList.toggle('protected-warn', bad);
      if (bad) { S.open.add(s); c.classList.add('open'); }
    }
    var live = S.status && S.status.services[s.id];
    var targetInput;
    if (s.type === 'shell') {
      targetInput = txt(s.label, function (v) { s.label = v; s.target = v; markDirty(); }, { maxlength: '60', placeholder: 'np. Backup rclone' });
    } else {
      var items = S.discover ? (S.discover[s.type] || { items: [] }).items : [];
      var names = items.map(function (x) { return x.name; });
      var dl = 'ug-dl-' + s.type;
      if (!document.getElementById(dl)) { root.appendChild(h('datalist', { id: dl }, names.map(function (n) { return h('option', { value: n }); }))); }
      targetInput = txt(s.target, function (v) {
        s.target = v.trim(); markDirty(); checkProt();
        targetInput.classList.toggle('invalid', !(s.type === 'vm' ? RE_VM : RE_DOCKER).test(s.target));
      }, { list: dl, maxlength: s.type === 'vm' ? '64' : '128' });
    }
    var actions = [['keep', L.action.keep], ['stop', L.action.stop]];
    if (s.type !== 'shell') { actions.push(['pause', L.action.pause]); }
    if (s.type === 'docker') { actions.push(['signal', L.action.signal]); }
    var body = h('div', { class: 'svc-body' },
      field(s.type === 'shell' ? 'Nazwa usługi' : (s.type === 'vm' ? 'Nazwa VM' : 'Nazwa kontenera'), targetInput),
      s.type !== 'shell' ? field('Etykieta (opcjonalnie)', txt(s.label, function (v) { update('label', v); }, { maxlength: '60' })) : null,
      field('Akcja na baterii', sel(s.action, actions, function (v) { update('action', v, true); })),
      s.action === 'signal' ? field('Sygnał', sel(s.signal, S.signals.map(function (x) { return [x, x]; }), function (v) { update('signal', v); })) : null,
      field('Etap', sel(s.stage, S.cfg.stages.map(function (sg) { return [sg.id, sg.id + ' · ' + sg.name]; }), function (v) { update('stage', parseInt(v, 10)); })),
      field('Priorytet', num(s.priority, 1, 999, function (v) { update('priority', v); }), '1–999, niższy = wcześniej'),
      field('Limit czasu (s)', num(s.timeout, 5, 900, function (v) { update('timeout', v); }), s.type === 'vm' ? 'na łagodne wyłączenie' : 'na zatrzymanie'),
      s.type === 'shell' ? field('Polecenie STOP', cmdInput(s, 'cmd_stop'), 'ścieżka bezwzględna, bez składni powłoki') : null,
      s.type === 'shell' ? field('Polecenie START', cmdInput(s, 'cmd_start')) : null,
      s.type === 'shell' ? field('Polecenie STATUS', cmdInput(s, 'cmd_status'), 'kod 0 = działa') : null,
      h('div', { class: 'svc-toggles' },
        sw('Przywracaj po powrocie zasilania', s.restore, function (v) { update('restore', v); }),
        sw('Zatrzymaj przy wyłączeniu', s.stop_on_shutdown, function (v) { update('stop_on_shutdown', v); }),
        s.type === 'vm' ? sw('Wymuś wyłączenie po limicie (destroy)', s.force, function (v) { update('force', v); }) : null));
    summary = h('small', { class: 'svc-sum', text: svcSummary(s) });
    var toggle = h('button', { class: 'btn ghost icon svc-chev', type: 'button', title: 'Pokaż/ukryj ustawienia', 'aria-expanded': String(S.open.has(s)), onclick: function () {
      if (S.open.has(s)) { S.open.delete(s); } else { S.open.add(s); }
      c.classList.toggle('open', S.open.has(s));
      toggle.setAttribute('aria-expanded', String(S.open.has(s)));
    } }, icon('chevron-down', 'sm'));
    var top = h('div', { class: 'svc-top' },
      h('div', { class: 'svc-ico ' + s.type }, icon(s.type === 'vm' ? 'monitor' : s.type === 'shell' ? 'terminal' : 'box')),
      h('div', { class: 'svc-name' }, h('b', { text: svcName(s) }), h('small', { text: L.type[s.type] + (live ? ' · ' + (L.status[live] || live) : '') }), summary),
      toggle,
      sw('', s.enabled, function (v) { update('enabled', v, true); }),
      h('button', { class: 'btn ghost icon', type: 'button', title: 'Usuń usługę', onclick: function () {
        modal({ title: 'Usunąć „' + svcName(s) + '”?', icon: 'trash-2', danger: true, okText: 'Usuń', body: h('p', { text: 'Usługa zniknie z konfiguracji po zapisaniu zmian.' }) }).then(function (ok) {
          if (!ok) { return; }
          S.cfg.services = S.cfg.services.filter(function (x) { return x !== s; }); markDirty(); c.remove();
        });
      } }, icon('trash-2', 'sm')));
    add(c, [top, body, warn]);
    checkProt();
    return c;
  }
  function cmdInput(s, key) {
    var i = txt(s[key], function (v) { s[key] = v; markDirty(); i.classList.toggle('invalid', v !== '' && !/^\/[A-Za-z0-9._\/+-]+(\s|$)/.test(v)); }, { placeholder: '/bin/bash /boot/config/plugins/upsguard/scripts/stop.sh', class: 'mono' });
    return i;
  }
  function addService(s) {
    var base = { id: '', enabled: true, type: 'docker', target: '', label: '', action: 'stop', signal: 'SIGTERM', priority: 50, stage: 1, restore: true,
      stop_on_shutdown: true, timeout: s.type === 'vm' ? 120 : 60, force: false, cmd_start: '', cmd_stop: '', cmd_status: '' };
    var obj = Object.assign(base, s);
    S.cfg.services.push(obj);
    S.open.add(obj);
    markDirty();
    renderServices();
  }
  function pickDiscovered() {
    loadDiscover(true).then(function () {
      var d = S.discover;
      var have = {};
      S.cfg.services.forEach(function (s) { have[s.type + ':' + s.target] = true; });
      var boxes = [];
      var picker = h('div', { class: 'picker' });
      ['docker', 'vm'].forEach(function (t) {
        var items = (d && d[t] && d[t].items) || [];
        add(picker, h('h4', { style: 'margin:.4rem 0 .2rem', text: t === 'docker' ? 'Kontenery Docker' : 'Maszyny wirtualne' }));
        if (!d || !d[t].available) { add(picker, h('p', { class: 'faint', text: 'Niedostępne na tym serwerze.' })); return; }
        var free = items.filter(function (x) { return !have[t + ':' + x.name]; });
        if (!free.length) { add(picker, h('p', { class: 'faint', text: 'Wszystkie są już dodane.' })); }
        free.forEach(function (x) {
          var cb = h('input', { type: 'checkbox', value: x.name });
          var prot = isProtected({ type: t, target: x.name });
          boxes.push([t, cb, prot]);
          add(picker, h('label', null, cb, icon(t === 'vm' ? 'monitor' : 'box', 'sm'), h('span', { text: x.name }), h('span', { class: 'faint', text: ' · ' + (L.status[x.state] || x.state) }),
            prot ? h('span', { class: 'chip info' }, icon('shield', 'sm'), 'chroniona') : null));
        });
      });
      modal({ title: 'Dodaj wykryte usługi', icon: 'search', body: picker, okText: 'Dodaj zaznaczone', okIcon: 'plus' }).then(function (ok) {
        if (!ok) { return; }
        var n = 0;
        boxes.forEach(function (b) {
          if (!b[1].checked) { return; }
          n++;
          S.cfg.services.push({ id: '', enabled: true, type: b[0], target: b[1].value, label: '', action: b[2] ? 'keep' : 'stop', signal: 'SIGTERM',
            priority: b[0] === 'vm' ? 20 : 50, stage: 1, restore: true, stop_on_shutdown: !b[2], timeout: b[0] === 'vm' ? 120 : 60, force: false, cmd_start: '', cmd_stop: '', cmd_status: '' });
        });
        if (n) { markDirty(); renderServices(); toast('Dodano ' + n + ' usług(i) – pamiętaj o zapisaniu.'); }
      });
    });
  }

  // ---- stages
  function renderStages() {
    clear(els.main);
    var g = S.cfg.general;
    var cards = S.cfg.stages.map(function (sg) {
      var count = S.cfg.services.filter(function (s) { return s.enabled && s.stage === sg.id && s.action !== 'keep'; }).length;
      return h('section', { class: 'card glass' },
        h('div', { class: 'card-h' }, h('h2', null, icon('layers'), 'Etap ' + sg.id), sw('Włączony', sg.enabled, function (v) { sg.enabled = v; markDirty(); })),
        h('div', { class: 'form-grid' },
          field('Nazwa', txt(sg.name, function (v) { sg.name = v; markDirty(); }, { maxlength: '40' })),
          field('Po czasie na baterii (s)', num(sg.after_seconds, 0, 86400, function (v) { sg.after_seconds = v; markDirty(); }), '0 = nie używaj'),
          field('Gdy bateria poniżej (%)', num(sg.battery_below, 0, 100, function (v) { sg.battery_below = v; markDirty(); }), '0 = nie używaj'),
          field('Gdy czas pracy poniżej (s)', num(sg.runtime_below, 0, 86400, function (v) { sg.runtime_below = v; markDirty(); }), '0 = nie używaj')),
        h('p', { class: 'muted', style: 'margin-top:.7rem', text: 'Etap startuje, gdy spełniony jest którykolwiek warunek (zawsze po opóźnieniu ' + g.onbatt_delay + ' s). Bez warunków – zaraz po opóźnieniu. Akcji w etapie: ' + count + '.' }));
    });
    add(els.main, h('div', { class: 'grid' },
      h('div', { class: 'warnbox blue' }, icon('info', 'sm'), h('span', { text: 'Etapy wykonują się zawsze po kolei: jeśli warunek etapu 3 spełni się wcześniej, najpierw wykonają się etapy 1 i 2. Powrót zasilania anuluje etapy, które jeszcze nie ruszyły.' })),
      cards,
      h('section', { class: 'card glass' }, h('div', { class: 'card-h' }, h('h2', null, icon('power'), 'Etap wyłączenia')),
        h('p', { class: 'muted', text: 'Uruchamiany przez zdarzenia NUT LOWBATT, FSD, SHUTDOWN, ONBATT_SHUTDOWN, przez flagę LB w statusie UPS lub przez próg krytyczny z Ustawień. Zatrzymuje wszystkie usługi z opcją „Zatrzymaj przy wyłączeniu” w kolejności priorytetów i zapisuje stan. Dodatkowo skrypt zdarzenia Unraid „stopping” dokańcza zatrzymanie, zanim Unraid sam wyłączy VM i Dockera.' }))));
  }

  // ---- protected list
  function renderProtect() {
    clear(els.main);
    var chips = h('div', { class: 'prot-list' });
    S.cfg.protected.forEach(function (p, i) {
      add(chips, h('span', { class: 'chip' }, icon(p.type === 'vm' ? 'monitor' : 'box', 'sm'), h('span', { text: p.target }),
        h('button', { type: 'button', title: 'Usuń z listy', 'aria-label': 'Usuń ' + p.target, onclick: function () { S.cfg.protected.splice(i, 1); markDirty(); renderProtect(); } }, icon('x', 'sm'))));
    });
    if (!S.cfg.protected.length) { add(chips, h('span', { class: 'faint', text: 'Lista jest pusta.' })); }
    var type = sel('docker', [['docker', 'Kontener Docker'], ['vm', 'Maszyna wirtualna']], function () { syncList(); });
    var name = h('input', { type: 'text', placeholder: 'np. homeassistant', list: 'ug-prot-dl', autocomplete: 'off' });
    var dl = h('datalist', { id: 'ug-prot-dl' });
    function syncList() {
      clear(dl);
      var items = S.discover && S.discover[type.value] ? S.discover[type.value].items : [];
      items.forEach(function (x) { dl.appendChild(h('option', { value: x.name })); });
    }
    syncList();
    function addProt() {
      var t = type.value, n = name.value.trim();
      if (!(t === 'vm' ? RE_VM : RE_DOCKER).test(n)) { name.classList.add('invalid'); return; }
      if (S.cfg.protected.some(function (p) { return p.type === t && p.target.toLowerCase() === n.toLowerCase(); })) { return; }
      var used = S.cfg.services.filter(function (s) { return s.type === t && s.target.toLowerCase() === n.toLowerCase() && (s.action !== 'keep' || s.stop_on_shutdown); });
      S.cfg.protected.push({ type: t, target: n });
      markDirty();
      renderProtect();
      if (used.length) {
        modal({ title: 'Uwaga: usługa ma akcje wyłączenia', icon: 'shield-alert', cancel: false, okText: 'Rozumiem',
          body: h('p', { text: '„' + n + '” jest skonfigurowana do zatrzymania. Dopóki tego nie zmienisz w zakładce „Usługi”, konfiguracji nie da się zapisać, a silnik i tak odmówi zatrzymania chronionej usługi.' }) });
      }
    }
    add(els.main, h('section', { class: 'card glass' },
      h('div', { class: 'card-h' }, h('h2', null, icon('shield'), 'Usługi chronione – nigdy nie zatrzymuj')),
      h('p', { class: 'muted', style: 'margin-bottom:.9rem', text: 'Np. serwer DNS, Home Assistant, router VPN. Chroniona usługa nie może dostać akcji zatrzymania, wstrzymania ani sygnału – UI ostrzega, zapis jest blokowany, a silnik odmawia wykonania.' }),
      chips,
      h('div', { class: 'row', style: 'margin-top:1rem' }, field('Typ', type), field('Nazwa', name), dl,
        h('button', { class: 'btn', type: 'button', onclick: addProt }, icon('plus', 'sm'), 'Dodaj'))));
  }

  // ---- settings
  function renderSettings() {
    clear(els.main);
    var g = S.cfg.general;
    function set(k) { return function (v) { g[k] = v; markDirty(); }; }
    var hk = S.status ? S.status.hook : { nut3: false, flash: false, live: false };
    var errs = S.cfgErrors && S.cfgErrors.length ? h('div', { class: 'warnbox span-all' }, icon('triangle-alert', 'sm'),
      h('div', null, h('b', { text: 'Wczytany plik konfiguracji zawiera błędy (wtyczka wstrzymana):' }), h('ul', null, S.cfgErrors.map(function (e) { return h('li', { text: e }); })))) : null;
    add(els.main, h('div', { class: 'grid two' }, errs,
      h('section', { class: 'card glass' }, h('div', { class: 'card-h' }, h('h2', null, icon('settings'), 'Ogólne')),
        h('div', { class: 'svc-toggles', style: 'margin-bottom:1rem' },
          sw('Wtyczka włączona', g.enabled, set('enabled')),
          sw('Tryb DRY-RUN (tylko loguj)', g.dry_run, set('dry_run'))),
        h('div', { class: 'form-grid' },
          field('UPS (nazwa@host)', txt(g.ups_name, function (v) { g.ups_name = v.trim(); markDirty(); }, { placeholder: S.upsDefault }), 'puste = z ustawień nut3'),
          field('Opóźnienie ONBATT (s)', num(g.onbatt_delay, 0, 3600, set('onbatt_delay')), 'ignoruje krótkie zaniki'),
          field('Odpytywanie UPS na baterii (s)', num(g.poll_interval, 2, 60, set('poll_interval')), 'tylko podczas zdarzenia'),
          field('Krytyczny poziom baterii (%)', num(g.shutdown_battery_below, 0, 95, set('shutdown_battery_below')), '0 = tylko zdarzenia NUT'))),
      h('section', { class: 'card glass' }, h('div', { class: 'card-h' }, h('h2', null, icon('rotate-ccw'), 'Przywracanie')),
        h('div', { class: 'svc-toggles', style: 'margin-bottom:1rem' },
          sw('Przywracaj po restarcie serwera', g.restore_after_reboot, set('restore_after_reboot')),
          sw('LOWBATT uruchamia etap wyłączenia', g.shutdown_on_lowbatt, set('shutdown_on_lowbatt'))),
        h('div', { class: 'form-grid' },
          field('Stabilne zasilanie przed przywróceniem (s)', num(g.restore_delay, 0, 3600, set('restore_delay'))),
          field('Odstęp między usługami (s)', num(g.restore_gap, 0, 60, set('restore_gap'))),
          field('Czekaj na Docker/VM po starcie (s)', num(g.restore_wait, 0, 7200, set('restore_wait'))),
          field('Limit „stopping” przy wyłączeniu (s)', num(g.stopping_timeout, 10, 900, set('stopping_timeout')), 'zgraj z Shutdown time-out Unraid'))),
      h('section', { class: 'card glass' }, h('div', { class: 'card-h' }, h('h2', null, icon('plug'), 'Integracja z NUT (nut3)')),
        h('div', { class: 'svc-toggles', style: 'margin-bottom:1rem' },
          sw('Instaluj hook w xnut-notify-hooks.sh', g.hook_integration, set('hook_integration')),
          sw('Watchdog (cron co minutę)', g.watchdog, set('watchdog'))),
        h('p', { class: 'muted', text: 'Hook: ' + (!hk.nut3 ? 'nie znaleziono /boot/config/plugins/nut3' : 'flash ' + (hk.flash ? '✓' : '✗') + ' · /etc/nut ' + (hk.live ? '✓' : '✗')) }),
        h('div', { class: 'actions', style: 'margin-top:.8rem' },
          h('button', { class: 'btn', type: 'button', onclick: function () { hookOp('install'); } }, icon('plug', 'sm'), 'Zainstaluj hook'),
          h('button', { class: 'btn ghost', type: 'button', onclick: function () { hookOp('remove'); } }, icon('x', 'sm'), 'Usuń hook'))),
      h('section', { class: 'card glass' }, h('div', { class: 'card-h' }, h('h2', null, icon('file-text'), 'Logi')),
        h('div', { class: 'form-grid' },
          field('Poziom logowania', sel(g.log_level, [['debug', 'debug'], ['info', 'info'], ['warning', 'warning'], ['error', 'error']], set('log_level'))),
          field('Maks. rozmiar pliku (KB)', num(g.log_max_kb, 64, 8192, set('log_max_kb'))),
          field('Liczba archiwów', num(g.log_keep, 1, 10, set('log_keep'))),
          field('Wpisów historii', num(g.history_max, 20, 2000, set('history_max')))))));
  }
  function hookOp(op) {
    var go = function () {
      api('hook', { op: op }).then(function (r) {
        toast(r.ok ? ((r.messages && r.messages.length) ? r.messages.join(' · ') : 'Bez zmian.') : (r.error || 'Błąd'), r.ok);
        refresh().then(function () { if (S.tab === 'settings') { renderSettings(); } });
      });
    };
    if (op === 'remove') {
      modal({ title: 'Usunąć hook z nut3?', icon: 'plug', danger: true, okText: 'Usuń', body: h('p', { text: 'Zdarzenia NUT nie będą przekazywane natychmiast – zostanie tylko watchdog (do 1 minuty opóźnienia), jeśli jest włączony.' }) })
        .then(function (ok) { if (ok) { go(); } });
    } else { go(); }
  }

  // ---- history & log
  function renderHistory() {
    clear(els.main);
    els.histBox = h('div', { class: 'hist', style: 'max-height:560px' });
    els.logBox = h('pre', { class: 'log', text: 'Ładowanie…' });
    add(els.main, h('div', { class: 'grid two' },
      h('section', { class: 'card glass' }, h('div', { class: 'card-h' }, h('h2', null, icon('history'), 'Historia zdarzeń'),
        h('button', { class: 'btn ghost', type: 'button', onclick: function () {
          modal({ title: 'Wyczyścić historię?', icon: 'trash-2', danger: true, okText: 'Wyczyść', body: h('p', { text: 'Plik logu pozostaje bez zmian.' }) })
            .then(function (ok) { if (ok) { api('clear_history', {}).then(function () { refresh(); }); } });
        } }, icon('trash-2', 'sm'), 'Wyczyść')), els.histBox),
      h('section', { class: 'card glass' }, h('div', { class: 'card-h' }, h('h2', null, icon('file-text'), 'Log (upsguard.log)'),
        h('button', { class: 'btn ghost icon', type: 'button', title: 'Odśwież', onclick: loadLog }, icon('refresh-cw', 'sm'))), els.logBox)));
    S.sig.histfull = null;
    renderHistoryList();
  }
  function renderHistoryList() { if (els.histBox && S.status) { renderHistoryInto(els.histBox, S.status.history, 'full'); } }
  function loadLog() {
    api('log').then(function (r) {
      if (!els.logBox) { return; }
      els.logBox.textContent = r.ok ? (r.lines.length ? r.lines.join('\n') : 'Log jest pusty.') : (r.error || 'Błąd');
      els.logBox.scrollTop = els.logBox.scrollHeight;
    });
  }

  // ------------------------------------------------------------------ boot
  window.addEventListener('beforeunload', function (e) {
    if (S.cfg && JSON.stringify(S.cfg) !== S.saved) { e.preventDefault(); e.returnValue = ''; }
  });
  buildShell();
  loadConfig().then(function () { return refresh(); }).then(function () { render(); startPolling(); });
})();
