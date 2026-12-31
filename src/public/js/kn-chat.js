/* 2.42 · KN Chat en el portal web (sin dependencias). Consulta nuevos mensajes cada 3 s con la conversación abierta. */
(function () {
  'use strict';
  var root = document.getElementById('knc');
  if (!root) return;
  var D = root.dataset, ME = +D.me, CSRF = (document.querySelector('meta[name=csrf-token]') || {}).content || '';
  var $ = function (s, el) { return (el || root).querySelector(s); };
  var st = { items: [], filter: '', q: '', all: false, cid: null, last: 0, first: 0, conv: null, receipts: { read: 0, delivered: 0 }, reply: null, ids: {}, loadingOld: false, noMore: false };
  var pollTimer = null, inboxTimer = null;

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function linkify(s) { return esc(s).replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" rel="noopener">$1</a>').replace(/(^|\s)(@[\wÁÉÍÓÚÑáéíóúñ.]+)/g, '$1<b>$2</b>'); }
  function api(url, opt) {
    opt = opt || {};
    opt.headers = Object.assign({ 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': CSRF }, opt.headers || {});
    opt.credentials = 'same-origin';
    return fetch(url, opt).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (j) { if (!r.ok) { throw new Error(j.message || ('Error ' + r.status)); } return j; });
    });
  }
  function json(url, method, body) { return api(url, { method: method, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body || {}) }); }
  function hm(iso) { var d = new Date(iso); return d.toLocaleTimeString('es-DO', { hour: 'numeric', minute: '2-digit' }); }
  function dayLabel(iso) {
    var d = new Date(iso), t = new Date(), y = new Date(); y.setDate(t.getDate() - 1);
    if (d.toDateString() === t.toDateString()) return 'Hoy';
    if (d.toDateString() === y.toDateString()) return 'Ayer';
    return d.toLocaleDateString('es-DO', { weekday: 'long', day: 'numeric', month: 'long' });
  }
  function short(iso) {
    if (!iso) return '';
    var d = new Date(iso), t = new Date();
    return d.toDateString() === t.toDateString() ? hm(iso) : d.toLocaleDateString('es-DO', { day: '2-digit', month: '2-digit' });
  }
  function uuid() { return 'w' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10); }
  function badge(n) {
    document.querySelectorAll('[data-chat-badge]').forEach(function (b) { b.textContent = n || ''; b.hidden = !n; });
  }

  // ------------------------------------------------------------------ bandeja
  function loadInbox() {
    var u = D.inbox + '?q=' + encodeURIComponent(st.q) + (st.all ? '&all=1' : '') + (st.hist ? '&historial=1' : '');
    return api(u).then(function (j) { st.items = j.data || []; badge(j.unread); renderList(); }).catch(function () {});
  }
  function renderList() {
    var box = $('[data-items]');
    var items = st.items.filter(function (i) { return !st.filter || i.type === st.filter; });
    if (!items.length) { box.innerHTML = '<p class="muted small" style="padding:12px">' + (st.hist ? 'El historial está vacío.' : 'No hay conversaciones activas.') + '</p>'; return; }
    box.innerHTML = items.map(function (i) {
      var last = i.last ? ((i.last.who ? esc(i.last.who) + ': ' : '') + esc(i.last.text)) : '<i>Sin mensajes</i>';
      return '<div class="knc-item' + (i.id === st.cid ? ' on' : '') + '" data-id="' + i.id + '">' +
        '<div class="knc-ico">' + esc(i.icon) + '</div><div class="w"><div class="t"><span class="n">' + esc(i.name) + '</span><span class="h">' + short(i.at) + '</span></div>' +
        '<div class="t"><span class="p">' + last + '</span>' + (i.unread ? '<span class="u">' + i.unread + '</span>' : '') + '</div>' +
        (i.order ? '<div class="p" style="font-size:11.5px">Orden · ' + esc(i.order.status) + (i.member ? '' : ' · <i>no participa</i>') + '</div>' : (!i.member ? '<div class="p" style="font-size:11.5px"><i>no participa</i></div>' : '')) +
        '</div></div>';
    }).join('');
  }
  root.addEventListener('click', function (e) {
    var it = e.target.closest('.knc-item');
    if (it) { open(+it.dataset.id); return; }
    var f = e.target.closest('[data-filter]');
    if (f) { root.querySelectorAll('[data-filter]').forEach(function (b) { b.classList.toggle('on', b === f); }); st.filter = f.dataset.filter; renderList(); }
    var h = e.target.closest('[data-history]');   // 2.53 · activas / historial (órdenes cerradas o canceladas)
    if (h) { st.hist = !st.hist; h.classList.toggle('on', st.hist); h.textContent = st.hist ? '← Activas' : '🗄 Historial'; loadInbox(); }
  });
  var sTimer;
  $('[data-search]').addEventListener('input', function (e) { clearTimeout(sTimer); sTimer = setTimeout(function () { st.q = e.target.value.trim(); loadInbox(); }, 300); });
  var allT = $('[data-all-toggle]');
  if (allT) allT.addEventListener('change', function () { st.all = allT.checked; loadInbox(); });

  // ------------------------------------------------------------------ conversación
  function open(id) {
    st.cid = id; st.last = 0; st.first = 0; st.ids = {}; st.reply = null; st.noMore = false;
    root.classList.add('open');
    history.replaceState(null, '', location.pathname + '?c=' + id);
    var t = $('[data-thread]');
    t.innerHTML = '<div class="knc-empty"><p class="muted">Cargando…</p></div>';
    renderList();
    api(D.base + '/' + id + '/mensajes').then(function (j) {
      if (st.cid !== id) return;
      st.conv = j.conversation; st.receipts = j.receipts;
      buildThread();
      append(j.messages, true);
      loadInbox();
      clearInterval(pollTimer);
      pollTimer = setInterval(poll, 3000);
    }).catch(function (e) { t.innerHTML = '<div class="knc-empty"><p>' + esc(e.message) + '</p></div>'; });
  }
  function poll() {
    if (!st.cid || document.hidden) return;
    var id = st.cid;
    api(D.base + '/' + id + '/mensajes?after=' + st.last).then(function (j) {
      if (st.cid !== id) return;
      var changed = JSON.stringify(j.conversation) !== JSON.stringify(st.conv);
      st.conv = j.conversation; st.receipts = j.receipts;
      if (changed) { buildHead(); buildCompose(); if (!$('[data-info]').hidden) buildInfo(); }
      if (j.messages.length) { append(j.messages, true); loadInbox(); }
      refreshTicks();
    }).catch(function () {});
  }
  function buildThread() {
    var t = $('[data-thread]');
    t.innerHTML = '<div class="knc-head" data-head></div><div class="knc-msgs" data-msgs></div><div data-compose></div>';
    buildHead(); buildCompose();
    var box = $('[data-msgs]');
    box.addEventListener('scroll', function () { if (box.scrollTop < 60) older(); });
    if (!$('[data-info]').hidden) buildInfo();
  }
  function buildHead() {
    var c = st.conv, h = $('[data-head]');
    if (!h) return;
    var sub = c.type === 'direct' ? 'Conversación directa' : (c.participants.length + ' participante(s)') + (c.order ? ' · ' + esc(c.order.status) : '');
    h.innerHTML = '<button class="btn ghost sm knc-back" type="button" data-back style="display:none">←</button><div class="knc-ico">' + esc(c.icon) + '</div><div><div class="n">' + esc(c.name) + '</div><div class="s">' + sub + (c.muted ? ' · 🔕' : '') + '</div></div>' +
      '<div class="a">' + (c.order ? '<a class="btn ghost sm" href="' + esc(c.order.url) + '">Ver orden</a>' : '') + '<button class="btn ghost sm" type="button" data-toggle-info>ℹ Detalles</button></div>';
    if (window.matchMedia('(max-width:860px)').matches) $('[data-back]').style.display = '';
  }
  function buildCompose() {
    var box = $('[data-compose]'), c = st.conv;
    if (!box) return;
    if (!c.can_write) {
      box.innerHTML = '<div class="knc-ro">' + (c.archived ? '🗄 La orden está cerrada o cancelada: esta conversación está en el historial (solo lectura).'
        : (c.member ? 'En esta conversación usted solo puede leer.' : 'La conversación está cerrada.')) + '</div>';
      return;
    }
    if (box.querySelector('textarea')) return;   // ya está
    box.innerHTML = '<div class="knc-compose" style="position:relative"><div data-reply-box></div><div class="knc-row">' +
      '<button class="ib" type="button" title="Adjuntar foto o archivo" data-attach>📎</button>' +
      '<button class="ib" type="button" title="Enviar mi ubicación" data-loc>📍</button>' +
      '<textarea rows="1" placeholder="Mensaje (@ para mencionar)" data-text></textarea>' +
      '<button class="ib" type="button" title="Nota de voz" data-voice>🎤</button>' +
      '<button class="btn" type="button" data-send>Enviar</button>' +
      '<input type="file" hidden data-file accept="image/*,audio/*,application/pdf,.doc,.docx,.xls,.xlsx,.txt,.csv,.zip"></div></div>';
    var ta = $('[data-text]');
    ta.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); send(); } });
    ta.addEventListener('input', function () { ta.style.height = 'auto'; ta.style.height = Math.min(ta.scrollHeight, 140) + 'px'; mention(ta); });
  }

  function append(list, toEnd) {
    var box = $('[data-msgs]');
    if (!box) return;
    var atBottom = box.scrollHeight - box.scrollTop - box.clientHeight < 80;
    var html = '', prevDay = toEnd ? box.dataset.lastDay : null;
    list.forEach(function (m) {
      if (st.ids[m.id]) return;
      st.ids[m.id] = 1;
      var day = new Date(m.at).toDateString();
      if (day !== prevDay) { html += '<div class="knc-day">' + esc(dayLabel(m.at)) + '</div>'; prevDay = day; }
      html += render(m);
      st.last = Math.max(st.last, m.id);
      st.first = st.first ? Math.min(st.first, m.id) : m.id;
    });
    if (!html) return;
    if (toEnd) {
      box.insertAdjacentHTML('beforeend', html);
      box.dataset.lastDay = prevDay;
      if (atBottom || list.some(function (m) { return m.mine; }) || list.length > 20) box.scrollTop = box.scrollHeight;
    } else {
      var h = box.scrollHeight;
      box.insertAdjacentHTML('afterbegin', html);
      box.scrollTop = box.scrollHeight - h;
    }
    refreshTicks();
  }
  function older() {
    if (st.loadingOld || st.noMore || !st.first) return;
    st.loadingOld = true;
    var id = st.cid;
    api(D.base + '/' + id + '/mensajes?before=' + st.first).then(function (j) {
      if (st.cid !== id) return;
      if (!j.messages.length) st.noMore = true;
      append(j.messages, false);
    }).finally(function () { st.loadingOld = false; });
  }
  function render(m) {
    if (m.sender.kind === 'system') {
      return '<div class="knc-sys" data-mid="' + m.id + '">' + linkify(m.body) + '<time>' + hm(m.at) + '</time></div>';
    }
    var body = '';
    if (m.retracted && m.body == null) body = '<div class="txt">🚫 Mensaje retirado</div>';
    else {
      if (m.reply_to) body += '<div class="quote" data-goto="' + m.reply_to.id + '"><b>' + esc(m.reply_to.name) + '</b><br>' + esc(m.reply_to.text) + '</div>';
      var f = D.files + '/' + m.id;
      if (m.kind === 'image' && m.attachment) body += '<a href="' + f + '" target="_blank"><img class="pic" loading="lazy" src="' + f + '" alt=""></a>';
      if (m.kind === 'audio' && m.attachment) body += '<audio controls preload="none" src="' + f + '"></audio>';
      if (m.kind === 'file' && m.attachment) body += '<a href="' + f + '" target="_blank">📎 ' + esc(m.attachment.name) + '</a> <span class="muted small">' + Math.max(1, Math.round((m.attachment.size || 0) / 1024)) + ' KB</span>';
      if (m.kind === 'location' && m.location) body += '<a href="https://www.google.com/maps?q=' + m.location.lat + ',' + m.location.lng + '" target="_blank" rel="noopener">📍 Ver ubicación en el mapa</a>';
      if (m.body) body += '<div class="txt">' + linkify(m.body) + '</div>';
      if (m.retracted) body += '<div class="small muted">🚫 Retirado por su autor</div>';
    }
    var acts = m.retracted ? '' : '<div class="acts"><button type="button" title="Responder" data-reply="' + m.id + '">↩</button>' + (m.mine ? '<button type="button" title="Retirar" data-retract="' + m.id + '">🗑</button>' : '') + '</div>';
    var tag = m.channel === 'app' ? '<span class="tag" title="Enviado desde la app">app</span>' : (m.channel === 'whatsapp' ? '<span class="tag">WhatsApp</span>' : '');
    return '<div class="knc-m' + (m.mine ? ' mine' : '') + (m.retracted ? ' retracted' : '') + '" data-mid="' + m.id + '" data-who="' + esc(m.sender.name) + '" data-text="' + esc((m.body || '').slice(0, 90)) + '">' +
      (m.mine ? '' : '<div class="who">' + esc(m.sender.name) + tag + '</div>') + body +
      '<div class="meta">' + (m.mine ? tag : '') + '<span>' + hm(m.at) + '</span>' + (m.mine ? '<span class="ticks" data-ticks="' + m.id + '">✓</span>' : '') + '</div>' + acts + '</div>';
  }
  function refreshTicks() {
    root.querySelectorAll('[data-ticks]').forEach(function (t) {
      var id = +t.dataset.ticks, r = st.receipts || {};
      var read = id <= r.read, del = id <= r.delivered;
      t.textContent = read || del ? '✓✓' : '✓';
      t.classList.toggle('read', read);
      t.title = read ? 'Leído por todos' : (del ? 'Recibido por todos' : 'Enviado');
    });
  }

  // ------------------------------------------------------------------ enviar
  function post(form) {
    form.append('client_uuid', uuid());
    if (st.reply) form.append('reply_to', st.reply.id);
    return api(D.base + '/' + st.cid + '/mensajes', { method: 'POST', body: form }).then(function (j) {
      setReply(null); append([j.message], true); loadInbox();
    }).catch(function (e) { alert(e.message); });
  }
  function send() {
    var ta = $('[data-text]'), v = ta.value.trim();
    if (!v) return;
    var f = new FormData(); f.append('body', v);
    ta.value = ''; ta.style.height = 'auto';
    post(f);
  }
  function setReply(m) {
    st.reply = m;
    var b = $('[data-reply-box]');
    if (!b) return;
    b.innerHTML = m ? '<div class="knc-reply"><span>↩ Respondiendo a <b>' + esc(m.who) + '</b>: ' + esc(m.text) + '</span><a href="#" data-cancel-reply>✕</a></div>' : '';
  }
  root.addEventListener('click', function (e) {
    var t = e.target;
    if (t.closest('[data-send]')) send();
    else if (t.closest('[data-attach]')) $('[data-file]').click();
    else if (t.closest('[data-loc]')) location_();
    else if (t.closest('[data-voice]')) voice(t.closest('[data-voice]'));
    else if (t.closest('[data-reply]')) { var el = t.closest('.knc-m'); setReply({ id: +el.dataset.mid, who: el.dataset.who, text: el.dataset.text || '…' }); $('[data-text]') && $('[data-text]').focus(); }
    else if (t.closest('[data-cancel-reply]')) { e.preventDefault(); setReply(null); }
    else if (t.closest('[data-retract]')) {
      if (!confirm('¿Retirar este mensaje? Quedará marcado como retirado.')) return;
      var id = t.closest('[data-retract]').dataset.retract;
      json(D.base + '/mensajes/' + id + '/retirar', 'POST').then(function () {
        var el = root.querySelector('.knc-m[data-mid="' + id + '"]');
        if (el) { el.classList.add('retracted'); el.querySelector('.acts') && el.querySelector('.acts').remove(); el.insertAdjacentHTML('beforeend', '<div class="small muted">🚫 Retirado</div>'); }
      }).catch(function (er) { alert(er.message); });
    } else if (t.closest('[data-goto]')) {
      var g = root.querySelector('[data-mid="' + t.closest('[data-goto]').dataset.goto + '"]');
      if (g) { g.scrollIntoView({ block: 'center' }); g.classList.add('flash'); setTimeout(function () { g.classList.remove('flash'); }, 1500); }
    } else if (t.closest('[data-toggle-info]')) { var inf = $('[data-info]'); inf.hidden = !inf.hidden; root.classList.toggle('with-info', !inf.hidden); if (!inf.hidden) buildInfo(); }
    else if (t.closest('[data-back]')) { root.classList.remove('open'); st.cid = null; clearInterval(pollTimer); history.replaceState(null, '', location.pathname); renderList(); }
  });
  root.addEventListener('change', function (e) {
    if (e.target.matches('[data-file]') && e.target.files[0]) {
      var file = e.target.files[0];
      if (file.size > 20 * 1024 * 1024) { alert('El archivo pasa de 20 MB.'); e.target.value = ''; return; }
      var cap = file.type.indexOf('image/') === 0 ? (prompt('Comentario de la foto (opcional):') || '') : '';
      var f = new FormData(); f.append('file', file); if (cap) f.append('body', cap);
      e.target.value = '';
      post(f);
    }
  });
  function location_() {
    if (!navigator.geolocation) { alert('Este navegador no da la ubicación.'); return; }
    navigator.geolocation.getCurrentPosition(function (p) {
      var f = new FormData(); f.append('latitude', p.coords.latitude); f.append('longitude', p.coords.longitude); post(f);
    }, function () { alert('No se pudo obtener la ubicación.'); }, { enableHighAccuracy: true, timeout: 15000 });
  }
  var rec = null;
  function voice(btn) {
    if (rec) { rec.stop(); return; }
    if (!navigator.mediaDevices || !window.MediaRecorder) { alert('Este navegador no graba notas de voz.'); return; }
    navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
      var chunks = [];
      rec = new MediaRecorder(stream);
      rec.ondataavailable = function (e) { if (e.data.size) chunks.push(e.data); };
      rec.onstop = function () {
        stream.getTracks().forEach(function (t) { t.stop(); });
        btn.classList.remove('rec'); btn.textContent = '🎤'; rec = null;
        var type = (chunks[0] && chunks[0].type) || 'audio/webm';
        var blob = new Blob(chunks, { type: type });
        if (blob.size < 1500) return;
        var f = new FormData(); f.append('file', blob, 'nota-de-voz.' + (type.indexOf('ogg') > -1 ? 'ogg' : (type.indexOf('mp4') > -1 ? 'm4a' : 'webm'))); f.append('voice', '1');
        post(f);
      };
      rec.start(); btn.classList.add('rec'); btn.textContent = '⏹';
    }).catch(function () { alert('No se pudo usar el micrófono.'); });
  }

  // ------------------------------------------------------------------ menciones
  function mention(ta) {
    var old = $('.knc-mention'); if (old) old.remove();
    var m = /(^|\s)@([\wÁÉÍÓÚÑáéíóúñ]*)$/.exec(ta.value.slice(0, ta.selectionStart));
    if (!m || !st.conv) return;
    var q = m[2].toLowerCase();
    var people = st.conv.participants.filter(function (p) { return p.user_id !== ME && (p.name || '').toLowerCase().indexOf(q) > -1; }).slice(0, 8);
    if (!people.length) return;
    var box = document.createElement('div'); box.className = 'knc-mention';
    box.innerHTML = people.map(function (p) { return '<div data-pick="' + esc(p.name.split(' ')[0]) + '">' + esc(p.name) + '</div>'; }).join('');
    box.addEventListener('mousedown', function (e) {
      var d = e.target.closest('[data-pick]'); if (!d) return;
      e.preventDefault();
      var pos = ta.selectionStart, before = ta.value.slice(0, pos).replace(/@[\wÁÉÍÓÚÑáéíóúñ]*$/, '@' + d.dataset.pick + ' ');
      ta.value = before + ta.value.slice(pos); ta.focus(); box.remove();
    });
    $('.knc-compose').appendChild(box);
  }

  // ------------------------------------------------------------------ detalles y participantes
  function buildInfo() {
    var c = st.conv, box = $('[data-info]');
    if (!c) return;
    var ps = c.participants.map(function (p) {
      var ctl = c.can_manage && p.user_id !== ME
        ? '<span><select data-role="' + p.user_id + '"><option value="member"' + (p.role === 'member' ? ' selected' : '') + '>Participa</option><option value="reader"' + (p.role === 'reader' ? ' selected' : '') + '>Solo lectura</option><option value="admin"' + (p.role === 'admin' ? ' selected' : '') + '>Administra</option></select> <a href="#" title="Sacar" data-remove="' + p.user_id + '">✕</a></span>'
        : '<span class="muted small">' + esc(p.role_label) + '</span>';
      return '<div class="pp"><span>' + esc(p.name) + (p.user_id === ME ? ' (usted)' : '') + '</span>' + ctl + '</div>';
    }).join('');
    box.innerHTML = '<b>' + esc(c.icon + ' ' + c.name) + '</b>' +
      (c.order ? '<p class="small"><a href="' + esc(c.order.url) + '">Abrir la orden ' + esc(c.order.code) + '</a> · ' + esc(c.order.status) + '</p>' : '') +
      (c.type === 'group' && c.can_manage ? '<p><button class="btn ghost sm" type="button" data-rename>✏ Cambiar nombre</button></p>' : '') +
      (c.member ? '<p><label class="small"><input type="checkbox" data-mute' + (c.muted ? ' checked' : '') + '> Silenciar avisos (las @menciones sí llegan)</label></p>' : '') +
      '<h3>Participantes (' + c.participants.length + ')</h3>' + ps +
      (c.can_manage ? '<p style="margin-top:10px"><button class="btn ghost sm" type="button" data-add-person>＋ Agregar participante</button></p>' : '') +
      (c.type === 'group' && c.member ? '<p><button class="btn ghost sm" type="button" data-leave style="color:var(--bad);border-color:var(--bad)">Salir del grupo</button></p>' : '');
  }
  root.addEventListener('change', function (e) {
    var r = e.target.closest('[data-role]');
    if (r) json(D.base + '/' + st.cid + '/participantes/' + r.dataset.role, 'PUT', { role: r.value }).then(poll).catch(function (er) { alert(er.message); });
    if (e.target.matches('[data-mute]')) json(D.base + '/' + st.cid + '/silencio', 'PUT', { muted: e.target.checked }).then(poll);
  });
  $('[data-info]').addEventListener('click', function (e) {
    var t = e.target;
    if (t.closest('[data-remove]')) {
      e.preventDefault();
      var uid = t.closest('[data-remove]').dataset.remove, p = st.conv.participants.find(function (x) { return x.user_id === +uid; });
      if (confirm('¿Sacar a ' + (p ? p.name : 'esta persona') + ' de la conversación?')) api(D.base + '/' + st.cid + '/participantes/' + uid, { method: 'DELETE' }).then(poll).catch(function (er) { alert(er.message); });
    } else if (t.closest('[data-add-person]')) {
      pick('Agregar participante', false, null, function (ids) { if (ids[0]) json(D.base + '/' + st.cid + '/participantes', 'POST', { user_id: ids[0] }).then(poll).catch(function (er) { alert(er.message); }); },
        st.conv.participants.map(function (p) { return p.user_id; }));
    } else if (t.closest('[data-rename]')) {
      var n = prompt('Nombre del grupo:', st.conv.title || st.conv.name);
      if (n && n.trim()) json(D.base + '/' + st.cid + '/nombre', 'PUT', { title: n.trim() }).then(function () { poll(); loadInbox(); });
    } else if (t.closest('[data-leave]')) {
      if (confirm('¿Salir de este grupo?')) json(D.base + '/' + st.cid + '/salir', 'POST').then(function () { location.href = location.pathname; });
    }
  });

  // ------------------------------------------------------------------ ventanas: nueva directa / grupo / agregar
  var dlg = document.querySelector('[data-dialog]'), people = null;
  function pick(title, multi, extra, done, exclude) {
    dlg.querySelector('[data-dialog-title]').textContent = title;
    dlg.querySelector('[data-dialog-extra]').innerHTML = extra || '';
    var s = dlg.querySelector('[data-dialog-search]'); s.value = '';
    var list = dlg.querySelector('[data-dialog-people]');
    function draw() {
      var q = s.value.toLowerCase();
      list.innerHTML = (people || []).filter(function (p) { return (!exclude || exclude.indexOf(p.id) < 0) && p.name.toLowerCase().indexOf(q) > -1; }).map(function (p) {
        return '<label><input type="' + (multi ? 'checkbox' : 'radio') + '" name="p" value="' + p.id + '"> ' + esc(p.name) + '<small>' + esc(p.role) + '</small></label>';
      }).join('') || '<p class="muted small" style="padding:8px">Nadie coincide.</p>';
    }
    s.oninput = draw;
    (people ? Promise.resolve() : api(D.users).then(function (j) { people = j.data; })).then(draw);
    dlg.querySelector('[data-dialog-ok]').onclick = function () {
      var ids = Array.prototype.map.call(list.querySelectorAll('input:checked'), function (i) { return +i.value; });
      if (!ids.length && !multi) { alert('Elija una persona.'); return; }
      dlg.close(); done(ids, dlg);
    };
    dlg.showModal();
  }
  var nd = $('[data-new-direct]');
  if (nd) nd.addEventListener('click', function () {
    pick('Nueva conversación directa', false, null, function (ids) { json(D.direct, 'POST', { user_id: ids[0] }).then(function (j) { loadInbox().then(function () { open(j.id); }); }).catch(function (e) { alert(e.message); }); });
  });
  var ng = $('[data-new-group]');
  if (ng) ng.addEventListener('click', function () {
    pick('Nuevo grupo', true, '<input type="text" maxlength="150" placeholder="Nombre del grupo (p. ej. Técnicos Boca Chica)" data-group-title>', function (ids, d) {
      var title = (d.querySelector('[data-group-title]').value || '').trim();
      if (!title) { alert('Escriba el nombre del grupo.'); return; }
      json(D.group, 'POST', { title: title, users: ids }).then(function (j) { loadInbox().then(function () { open(j.id); }); }).catch(function (e) { alert(e.message); });
    });
  });

  // ------------------------------------------------------------------ inicio
  loadInbox().then(function () { if (D.open) open(+D.open); });
  inboxTimer = setInterval(function () { if (!document.hidden) loadInbox(); }, 10000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { loadInbox(); poll(); } });
})();
