/* 2.45 · Página del candidato: inicia, guarda cada respuesta al marcarla, cuenta el tiempo y entrega. El tiempo real lo lleva el servidor. */
(function () {
  'use strict';
  var root = document.getElementById('ev');
  if (!root) return;
  var base = root.dataset.base, csrf = (document.querySelector('meta[name=csrf-token]') || {}).content || '';
  var left = root.dataset.left ? +root.dataset.left : null, timer = null, answered = {}, total = 0, done = false;
  var $ = function (s) { return root.querySelector(s); };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function post(path, body) {
    return fetch(base + path, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' }, body: JSON.stringify(body || {}) })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { j._status = r.status; return j; }); });
  }
  function finish() {
    done = true; clearInterval(timer);
    root.innerHTML = '<section class="card done"><h2>Evaluación entregada</h2><p>Gracias. Sus respuestas fueron recibidas. La empresa se comunicará con usted.</p></section>';
    window.scrollTo(0, 0);
  }
  function tick() {
    var b = $('[data-timer]');
    if (left == null || !b) return;
    var m = Math.floor(left / 60), s = left % 60;
    b.textContent = '⏱ ' + m + ':' + (s < 10 ? '0' : '') + s;
    b.classList.toggle('warn', left <= 300);
    if (left <= 0) { post('/entregar').then(finish); return; }
    left--;
  }
  function progress() {
    var n = Object.keys(answered).length, p = $('[data-progress]');
    if (p) p.innerHTML = 'Respondidas: <b>' + n + ' de ' + total + '</b>.' + (n < total ? ' <span class="err">Las preguntas sin responder valen 0.</span>' : '');
  }
  function render(data) {
    total = data.questions.length;
    var html = '<div class="top"><b>' + esc(data.candidate) + '</b><span class="badge" data-timer></span></div>', sec = null;
    root.querySelector('header .badge').remove();
    data.questions.forEach(function (q) {
      if (q.section !== sec) { sec = q.section; html += '<div class="sec">' + esc(sec) + '</div>'; }
      if (q.chosen !== null && q.chosen !== undefined) answered[q.id] = 1;
      html += '<div class="q' + (answered[q.id] ? ' answered' : '') + '" data-q="' + q.id + '"><p>' + q.n + '. ' + esc(q.text) + '</p>' +
        q.options.map(function (o, i) {
          return '<label><input type="radio" name="q' + q.id + '" value="' + i + '"' + (q.chosen === i ? ' checked' : '') + '><span><span class="l">' + 'ABCDEFGH'[i] + ')</span> ' + esc(o) + '</span></label>';
        }).join('') + '<div class="saving" data-saving></div></div>';
    });
    $('[data-questions]').innerHTML = html;
    $('[data-finish]').hidden = false;
    progress(); tick(); timer = setInterval(tick, 1000);
  }
  root.addEventListener('change', function (e) {
    var input = e.target; if (input.type !== 'radio' || done) return;
    var box = input.closest('[data-q]'), id = +box.dataset.q, info = box.querySelector('[data-saving]');
    info.textContent = 'Guardando…';
    post('/respuesta', { id: id, option: +input.value }).then(function (j) {
      if (j._status === 409 && j.finished) { finish(); return; }
      if (j._status >= 400) { info.innerHTML = '<span class="err">No se guardó. Revise su conexión y marque de nuevo.</span>'; return; }
      answered[id] = 1; box.classList.add('answered'); info.textContent = '✓ Guardada';
      if (typeof j.seconds_left === 'number') left = j.seconds_left;
      progress();
    }).catch(function () { info.innerHTML = '<span class="err">Sin conexión: marque de nuevo cuando vuelva.</span>'; });
  });
  root.addEventListener('click', function (e) {
    if (e.target.closest('[data-start]')) {
      var btn = e.target.closest('[data-start]'); btn.disabled = true; btn.textContent = 'Iniciando…';
      post('/iniciar').then(function (j) {
        if (j.finished) { finish(); return; }
        $('[data-intro]').hidden = true; left = j.seconds_left; render(j.data);
      }).catch(function () { btn.disabled = false; btn.textContent = 'Estoy listo, iniciar evaluación'; });
    }
    if (e.target.closest('[data-submit]')) {
      var n = Object.keys(answered).length;
      if (!confirm(n < total ? 'Tiene ' + (total - n) + ' pregunta(s) sin responder. ¿Entregar de todas formas?' : '¿Entregar la evaluación? No podrá cambiar sus respuestas.')) return;
      post('/entregar').then(finish);
    }
  });
  document.addEventListener('visibilitychange', function () { if (!done && left != null) post('/evento', { type: document.hidden ? 'blur' : 'focus' }); });
  if (root.dataset.status === 'started' && window.EV_DATA) { $('[data-intro]') && ($('[data-intro]').hidden = true); render(window.EV_DATA); }
})();
