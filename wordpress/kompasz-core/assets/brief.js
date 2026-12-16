/* Kompasz – Projekt indítása: beszélgetős ajánlatkérő (Clutch Project Brief mintájára).
   Az állapot a böngészőben él (localStorage), a szerver minden lépésnél megmondja a következő kérdést. */
(function () {
  'use strict';
  var C = window.KOMPASZ_BRIEF;
  if (!C) return;
  var KEY = 'kompasz_brief_v1';
  var log = document.getElementById('kb-log');
  var box = document.getElementById('kb-input');
  var bar = document.getElementById('kb-bar');
  var hp = document.getElementById('kb-hp');
  var S = null;          // {fields, history, step, prompt, matches, composed, done}
  var undo = [];
  var busy = false;

  function el(tag, attrs, kids) {
    var e = document.createElement(tag);
    for (var k in (attrs || {})) {
      if (k === 'text') e.textContent = attrs[k];
      else if (k === 'on') for (var ev in attrs.on) e.addEventListener(ev, attrs.on[ev]);
      else if (attrs[k] !== null && attrs[k] !== undefined && attrs[k] !== false) e.setAttribute(k, attrs[k] === true ? '' : attrs[k]);
    }
    (kids || []).forEach(function (c) { if (c) e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
    return e;
  }
  function save() { try { localStorage.setItem(KEY, JSON.stringify(S)); } catch (e) {} }
  function clone(o) { return JSON.parse(JSON.stringify(o)); }

  function api(path, body) {
    return fetch(C.api + path, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': C.nonce },
      body: JSON.stringify(Object.assign({ website_hp: hp ? hp.value : '' }, body))
    }).then(function (r) { return r.json().then(function (j) { if (!r.ok) throw new Error(j.error || j.message || 'Hiba történt.'); return j; }); });
  }

  /* ---------- Üzenetek ---------- */
  function bubble(role, text) {
    var b = el('div', { 'class': 'kb-msg ' + (role === 'user' ? 'me' : 'bot') });
    String(text).split('\n').forEach(function (line, i) { if (i) b.appendChild(el('br')); b.appendChild(document.createTextNode(line)); });
    log.appendChild(b);
    log.scrollTop = log.scrollHeight;
    b.scrollIntoView({ block: 'end', behavior: 'smooth' });
  }
  function renderLog() { log.innerHTML = ''; S.history.forEach(function (m) { bubble(m.role, m.text); }); }
  function typing(on) {
    var t = document.getElementById('kb-typing');
    if (on && !t) log.appendChild(el('div', { id: 'kb-typing', 'class': 'kb-msg bot kb-typing' }, [el('i'), el('i'), el('i')]));
    if (!on && t) t.remove();
    log.scrollTop = log.scrollHeight;
  }

  /* ---------- Lépés küldése ---------- */
  function send(action, value, shown) {
    if (busy) return;
    busy = true;
    undo.push(clone(S));
    if (shown) { S.history.push({ role: 'user', text: shown }); bubble('user', shown); }
    box.innerHTML = '';
    typing(true);
    api('lepes', { fields: S.fields, history: S.history, action: action, value: value, composed: S.composed || false })
      .then(function (r) {
        typing(false);
        S.fields = r.fields; S.step = r.step; S.prompt = r.prompt; S.matches = r.matches || S.matches; S.composed = r.composed || (r.step === 'brief' ? S.composed : false);
        if (r.notice === 'ai_off' && !S.aiNotice) { S.aiNotice = true; }
        r.messages.forEach(function (m) { S.history.push({ role: 'assistant', text: m }); bubble('assistant', m); });
        S.progress = r.progress;
        progress(r.progress, r.step);
        save();
        busy = false;
        renderInput();
      })
      .catch(function (e) {
        typing(false); busy = false;
        S = undo.pop() || S;
        renderLog();
        bubble('assistant', 'Hoppá, ez most nem sikerült (' + e.message + '). Próbáld újra.');
        renderInput();
      });
  }

  function progress(p, step) {
    if (bar) bar.style.width = (p || 0) + '%';
    var order = ['describe', 'services', 'goals', 'budget', 'company', 'brief', 'agencies', 'contact'];
    var map = { stage: 'goals', start: 'budget', billing: 'budget', place: 'budget', city: 'budget', company_confirm: 'company' };
    var cur = order.indexOf(map[step] || step);
    document.querySelectorAll('#kb-steps li').forEach(function (li, i) { li.className = i < cur ? 'done' : (i === cur ? 'now' : ''); });
  }

  /* ---------- Beviteli módok ---------- */
  function controls(extra) {
    var row = el('div', { 'class': 'kb-ctl' });
    if (undo.length) row.appendChild(el('button', { type: 'button', 'class': 'kb-link', text: '← Vissza', on: { click: back } }));
    (extra || []).forEach(function (x) { if (x) row.appendChild(x); });
    row.appendChild(el('button', { type: 'button', 'class': 'kb-link kb-restart', text: 'Újrakezdem', on: { click: restart } }));
    return row;
  }
  function back() { if (busy || !undo.length) return; S = undo.pop(); save(); renderLog(); progress(S.progress, S.step); renderInput(); }
  function restart() { if (!confirm('Biztosan újrakezded? A beírt adatok törlődnek.')) return; try { localStorage.removeItem(KEY); } catch (e) {} undo = []; init(true); }
  function skipBtn() { return S.prompt.skip ? el('button', { type: 'button', 'class': 'kb-link', text: 'Kihagyom', on: { click: function () { send('skip', '', 'Ezt most kihagyom.'); } } }) : null; }

  function textInput(placeholder, big) {
    var ta = el('textarea', { rows: big ? 5 : 2, placeholder: placeholder || 'Írd ide…', 'aria-label': 'Válasz' });
    var go = el('button', { type: 'submit', 'class': 'kb-send', text: 'Küldés' });
    var f = el('form', { 'class': 'kb-text', on: { submit: function (e) { e.preventDefault(); var v = ta.value.trim(); if (v) send('text', v, v); } } }, [ta, go]);
    ta.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); f.requestSubmit ? f.requestSubmit() : go.click(); } });
    setTimeout(function () { ta.focus(); }, 30);
    return f;
  }

  function renderInput() {
    box.innerHTML = '';
    if (S.done) return renderDone();
    var p = S.prompt || {};
    var mode = p.input;
    if (mode === 'chips') renderChips(p);
    else if (mode === 'company') renderCompany();
    else if (mode === 'company_confirm') renderCompanyConfirm(p);
    else if (mode === 'brief') renderBrief();
    else if (mode === 'agencies') renderAgencies();
    else if (mode === 'contact') renderContact();
    else {
      var ph = S.step === 'describe' ? 'Pl.: Kozmetikai webshopunk van, a Google Ads kampányaink drágák és kevés a vásárlás. Havi 500 ezer forintból szeretnénk több rendelést…' : 'Írd ide a saját szavaiddal…';
      box.appendChild(textInput(ph, S.step === 'describe'));
      box.appendChild(controls([skipBtn()]));
    }
  }

  function renderChips(p) {
    var wrap = el('div', { 'class': 'kb-chips' });
    var sel = p.multi ? (S.fields.services || []).slice() : [];
    var next = el('button', { type: 'button', 'class': 'kb-send', text: 'Tovább' });
    p.chips.forEach(function (c) {
      var b = el('button', { type: 'button', 'class': 'kb-chip' + (sel.indexOf(c.value) > -1 ? ' on' : ''), text: c.label, 'aria-pressed': sel.indexOf(c.value) > -1 ? 'true' : 'false' });
      b.addEventListener('click', function () {
        if (!p.multi) return send('choice', c.value, c.label);
        var i = sel.indexOf(c.value);
        if (i > -1) sel.splice(i, 1); else sel.push(c.value);
        b.classList.toggle('on'); b.setAttribute('aria-pressed', i > -1 ? 'false' : 'true');
      });
      wrap.appendChild(b);
    });
    box.appendChild(wrap);
    if (p.multi) {
      next.addEventListener('click', function () { if (!sel.length) return; send('choice', sel, sel.map(function (v) { return C.services[v] || v; }).join(', ')); });
      box.appendChild(el('div', { 'class': 'kb-row' }, [next]));
    }
    // Gomb helyett a saját szavaival is válaszolhat
    box.appendChild(textInput('…vagy írd le a saját szavaiddal', false));
    box.appendChild(controls([skipBtn()]));
  }

  function renderCompany() {
    var inp = el('input', { type: 'text', placeholder: 'nev@cegnev.hu vagy cegnev.hu', 'aria-label': 'Céges e-mail vagy weboldal', value: S.fields.email || S.fields.website || '' });
    var f = el('form', { 'class': 'kb-text', on: { submit: function (e) { e.preventDefault(); var v = inp.value.trim(); if (v) send('company', { lookup: v }, v); } } },
      [inp, el('button', { type: 'submit', 'class': 'kb-send', text: 'Megkeresem' })]);
    box.appendChild(f);
    box.appendChild(controls([skipBtn()]));
    setTimeout(function () { inp.focus(); }, 30);
  }

  function renderCompanyConfirm(p) {
    var c = S.fields.company || {};
    var wrap = el('div', { 'class': 'kb-chips' });
    wrap.appendChild(el('button', { type: 'button', 'class': 'kb-chip on', text: 'Igen, ez az', on: { click: function () { send('choice', 'yes', 'Igen, ez az.'); } } }));
    wrap.appendChild(el('button', { type: 'button', 'class': 'kb-chip', text: 'Javítom', on: { click: function () { companyForm(c); } } }));
    box.appendChild(wrap);
    box.appendChild(controls());
  }

  function companyForm(c) {
    box.innerHTML = '';
    var name = el('input', { type: 'text', value: c.name || '', required: true });
    var ind = el('input', { type: 'text', value: c.industry || '', placeholder: 'pl. Kereskedelem, webshop' });
    var size = el('select', {}, [el('option', { value: '', text: '– létszám –' })]);
    Object.keys(C.options.size).forEach(function (k) { size.appendChild(el('option', { value: k, text: C.options.size[k], selected: c.size === k })); });
    var f = el('form', { 'class': 'kb-form', on: { submit: function (e) { e.preventDefault(); send('company', { name: name.value, industry: ind.value, size: size.value }, [name.value, ind.value, C.options.size[size.value] || ''].filter(Boolean).join(' · ')); } } }, [
      el('label', {}, ['Cégnév', name]), el('label', {}, ['Iparág', ind]), el('label', {}, ['Létszám', size]),
      el('div', { 'class': 'kb-row' }, [el('button', { type: 'submit', 'class': 'kb-send', text: 'Mentés' })])
    ]);
    box.appendChild(f);
    box.appendChild(controls());
  }

  function renderBrief() {
    var f = S.fields;
    var lines = function (a) { return (a || []).join('\n'); };
    var split = function (t) { return t.split('\n').map(function (s) { return s.trim(); }).filter(Boolean); };
    var title = el('input', { type: 'text', value: f.title || '', maxlength: 160, required: true });
    var sum = el('textarea', { rows: 6 }); sum.value = f.summary || '';
    var goals = el('textarea', { rows: 3 }); goals.value = lines(f.goals);
    var del = el('textarea', { rows: 4 }); del.value = lines(f.deliverables);
    var q = el('textarea', { rows: 3 }); q.value = lines(f.questions);
    var meta = [];
    ['budget', 'start', 'billing', 'place'].forEach(function (k) { if (f[k]) meta.push(C.options[k][f[k]] + (k === 'place' && f.city ? ' (' + f.city + ')' : '')); });
    var co = f.company || {};
    var form = el('form', { 'class': 'kb-form kb-brief', on: { submit: function (e) {
      e.preventDefault();
      send('brief', { title: title.value, summary: sum.value, goals: split(goals.value), deliverables: split(del.value), questions: split(q.value) }, 'Jóváhagyom a briefet.');
    } } }, [
      el('div', { 'class': 'kb-bhead', text: 'PROJEKT-BRIEF' }),
      el('label', {}, ['Cím', title]), el('label', {}, ['Összefoglaló', sum]),
      el('label', {}, ['Célok (soronként egy)', goals]), el('label', {}, ['Feladatok, várt eredmények (soronként egy)', del]),
      el('label', {}, ['Kérdések az ügynökségekhez (soronként egy)', q]),
      el('p', { 'class': 'kb-meta', text: [ (f.services || []).map(function (s) { return C.services[s]; }).join(', ') ].concat(meta, [co.name ? co.name + (co.size ? ' · ' + C.options.size[co.size] : '') : '']).filter(Boolean).join(' · ') }),
      el('div', { 'class': 'kb-row' }, [el('button', { type: 'submit', 'class': 'kb-send', text: 'Jóváhagyom' })])
    ]);
    box.appendChild(form);
    box.appendChild(controls());
  }

  function renderAgencies() {
    var list = S.matches || [];
    var sel = (S.fields.agencies && S.fields.agencies.length ? S.fields.agencies : (C.preselect ? [C.preselect.id] : [])).slice();
    var count = el('span');
    var go = el('button', { type: 'button', 'class': 'kb-send' });
    function upd() { go.textContent = 'Elküldöm nekik (' + sel.length + ')'; go.disabled = !sel.length; count.textContent = sel.length + ' / 5 kiválasztva'; }
    var grid = el('div', { 'class': 'kb-agencies' });
    list.forEach(function (a) {
      var cb = el('input', { type: 'checkbox', checked: sel.indexOf(a.id) > -1 });
      cb.addEventListener('change', function () {
        var i = sel.indexOf(a.id);
        if (cb.checked && i < 0) { if (sel.length >= 5) { cb.checked = false; alert('Legfeljebb 5 ügynökséget jelölhetsz be.'); return; } sel.push(a.id); }
        if (!cb.checked && i > -1) sel.splice(i, 1);
        card.classList.toggle('on', cb.checked); upd();
      });
      var logo = a.logo ? el('img', { src: a.logo, alt: '', loading: 'lazy' }) : el('span', { 'class': 'kb-ini', text: a.initials });
      var card = el('label', { 'class': 'kb-ag' + (cb.checked ? ' on' : '') }, [
        cb, el('span', { 'class': 'kb-logo' }, [logo]),
        el('span', { 'class': 'kb-agb' }, [
          el('strong', { text: a.name }),
          el('span', { 'class': 'kb-agm', text: [a.city, a.rating ? String(a.rating).replace('.', ',') + '/5' + (a.count ? ' (' + a.count + ')' : '') : '', a.team, a.price].filter(Boolean).join(' · ') }),
          a.reasons && a.reasons.length ? el('span', { 'class': 'kb-why', text: '✓ ' + a.reasons.join(' · ') }) : null,
          el('a', { href: a.link, target: '_blank', rel: 'noopener', 'class': 'kb-link', text: 'Adatlap' })
        ])
      ]);
      grid.appendChild(card);
    });
    go.addEventListener('click', function () {
      var names = list.filter(function (a) { return sel.indexOf(a.id) > -1; }).map(function (a) { return a.name; });
      send('agencies', sel, 'Ezeknek küldjük: ' + names.join(', '));
    });
    upd();
    box.appendChild(grid);
    box.appendChild(el('div', { 'class': 'kb-row' }, [count, go]));
    box.appendChild(controls());
  }

  function renderContact() {
    var f = S.fields, u = C.user || {};
    var name = el('input', { type: 'text', required: true, autocomplete: 'name', value: u.name || '' });
    var email = el('input', { type: 'email', required: true, autocomplete: 'email', value: f.email || u.email || '' });
    var comp = el('input', { type: 'text', autocomplete: 'organization', value: (f.company && f.company.name) || '' });
    var pos = el('input', { type: 'text', autocomplete: 'organization-title' });
    var phone = el('input', { type: 'tel', autocomplete: 'tel' });
    var ok = el('input', { type: 'checkbox', required: true });
    var err = el('p', { 'class': 'kb-err', hidden: true });
    var btn = el('button', { type: 'submit', 'class': 'kb-send', text: 'Ajánlatkérés elküldése' });
    var form = el('form', { 'class': 'kb-form', on: { submit: function (e) {
      e.preventDefault();
      if (busy) return;
      busy = true; btn.disabled = true; err.hidden = true;
      api('kuldes', { fields: S.fields, history: S.history, contact: { name: name.value, email: email.value, company: comp.value, position: pos.value, phone: phone.value, consent: ok.checked } })
        .then(function (r) { S.done = { email: r.email, id: r.id, fresh: r.new_account }; save(); busy = false; renderDone(); })
        .catch(function (x) { busy = false; btn.disabled = false; err.textContent = x.message; err.hidden = false; });
    } } }, [
      el('label', {}, ['Neved', name]), el('label', {}, ['E-mail-cím (ez lesz a fiókod)', email]), el('label', {}, ['Cég neve', comp]),
      el('label', {}, ['Beosztás (nem kötelező)', pos]), el('label', {}, ['Telefonszám (nem kötelező)', phone]),
      el('label', { 'class': 'kb-check' }, [ok, el('span', {}, ['Elfogadom az ', el('a', { href: C.terms, target: '_blank', text: 'ÁSZF-et' }), ', és megismertem az ', el('a', { href: C.privacy, target: '_blank', text: 'adatkezelési tájékoztatót' }), '.'])]),
      el('p', { 'class': 'kb-note', text: 'A neved és az elérhetőséged csak azok az ügynökségek kapják meg, amelyek jelzik, hogy érdekli őket a projekt. Elküldés után megerősítő e-mailt kapsz; a benne lévő linkkel be is lépsz a fiókodba.' }),
      err, el('div', { 'class': 'kb-row' }, [btn])
    ]);
    box.appendChild(form);
    box.appendChild(controls());
  }

  function renderDone() {
    box.innerHTML = '';
    if (bar) bar.style.width = '100%';
    document.querySelectorAll('#kb-steps li').forEach(function (li) { li.className = 'done'; });
    var d = S.done;
    box.appendChild(el('div', { 'class': 'kb-done' }, [
      el('h2', { text: 'Kész, elmentettük a projektedet!' }),
      el('p', { text: (d.fresh ? 'Létrehoztuk a fiókodat. ' : '') + 'Küldtünk egy megerősítő e-mailt ide: ' + d.email + '. A benne lévő linkre kattintva megerősíted az ajánlatkérést és belépsz a fiókodba; rövid ellenőrzés után kiküldjük a kiválasztott ügynökségeknek.' }),
      el('p', {}, [el('a', { 'class': 'kb-send', href: C.projects, text: 'Projektjeim' }), ' ', el('button', { type: 'button', 'class': 'kb-link', text: 'Új projekt indítása', on: { click: function () { try { localStorage.removeItem(KEY); } catch (e) {} undo = []; init(true); } } })])
    ]));
  }

  /* ---------- Indítás ---------- */
  function init(fresh) {
    var saved = null;
    if (!fresh) { try { saved = JSON.parse(localStorage.getItem(KEY) || 'null'); } catch (e) {} }
    // Új ügynökséggel/szolgáltatással nyitott link: új beszélgetés
    if (saved && C.preselect && saved.fields && saved.fields.preselect !== C.preselect.id) saved = null;
    if (saved && saved.history && saved.history.length && !saved.done) { S = saved; renderLog(); progress(S.progress, S.step); renderInput(); return; }
    S = { fields: { services: C.service ? [C.service] : [], preselect: C.preselect ? C.preselect.id : 0 }, history: [], step: 'describe', prompt: null, matches: null, composed: false, done: null };
    log.innerHTML = '';
    if (C.preselect) bubble('assistant', 'Ajánlatot kérsz a(z) ' + C.preselect.name + ' ügynökségtől – mellé még legfeljebb 4 hasonló ügynökséget is ajánlok.');
    if (C.preselect) S.history.push({ role: 'assistant', text: 'Ajánlatot kérsz a(z) ' + C.preselect.name + ' ügynökségtől – mellé még legfeljebb 4 hasonló ügynökséget is ajánlok.' });
    busy = false;
    send('start', '', '');
    undo = [];
  }
  init(false);
})();
