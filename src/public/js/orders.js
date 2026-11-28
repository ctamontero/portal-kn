/* Portal KN · órdenes de campo: fotos desde la cámara y aviso de paso pendiente. */
(function () {
  'use strict';

  /* ---------- Fotos: varias tomas, reducidas en el teléfono antes de subir ---------- */
  var MAX_SIDE = 1600, QUALITY = 0.82;

  function shrink(file) {
    return new Promise(function (resolve) {
      if (!/^image\/(jpeg|png|webp)$/.test(file.type)) { resolve(file); return; }
      var url = URL.createObjectURL(file), img = new Image();
      img.onload = function () {
        var scale = Math.min(1, MAX_SIDE / Math.max(img.width, img.height));
        if (scale === 1 && file.size < 1500000) { URL.revokeObjectURL(url); resolve(file); return; }
        var c = document.createElement('canvas');
        c.width = Math.round(img.width * scale); c.height = Math.round(img.height * scale);
        c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
        URL.revokeObjectURL(url);
        c.toBlob(function (blob) {
          if (!blob) { resolve(file); return; }
          var name = (file.name || 'foto').replace(/\.[^.]+$/, '') + '.jpg';
          resolve(new File([blob], name, { type: 'image/jpeg', lastModified: Date.now() }));
        }, 'image/jpeg', QUALITY);
      };
      img.onerror = function () { URL.revokeObjectURL(url); resolve(file); };
      img.src = url;
    });
  }

  document.querySelectorAll('[data-evidence-form]').forEach(function (form) {
    var input = form.querySelector('[data-camera]');
    var preview = form.querySelector('[data-preview]');
    var submit = form.querySelector('[data-upload]');
    var bag = typeof DataTransfer !== 'undefined' ? new DataTransfer() : null;

    function render() {
      preview.innerHTML = '';
      var files = bag ? bag.files : input.files;
      Array.prototype.forEach.call(files, function (f, i) {
        var box = document.createElement('div'); box.className = 'thumb';
        var im = document.createElement('img'); im.src = URL.createObjectURL(f); im.alt = '';
        box.appendChild(im);
        if (bag) {
          var x = document.createElement('button'); x.type = 'button'; x.textContent = '×'; x.title = 'Quitar';
          x.onclick = function () {
            var next = new DataTransfer();
            Array.prototype.forEach.call(bag.files, function (g, j) { if (j !== i) next.items.add(g); });
            bag = next; input.files = bag.files; render();
          };
          box.appendChild(x);
        }
        preview.appendChild(box);
      });
      submit.disabled = files.length === 0;
      submit.textContent = files.length ? 'Subir ' + files.length + ' foto(s)' : 'Subir fotos';
    }

    input.addEventListener('change', function () {
      var fresh = Array.prototype.slice.call(input.files);
      Promise.all(fresh.map(shrink)).then(function (small) {
        if (bag) { small.forEach(function (f) { if (bag.files.length < 12) bag.items.add(f); }); input.files = bag.files; }
        render();
      });
    });
    form.addEventListener('submit', function () { submit.disabled = true; submit.textContent = 'Subiendo…'; });
  });

  /* ---------- GPS en cada paso (solo en la pantalla del técnico) ---------- */
  var fieldPage = !!document.querySelector('[data-step-card]');
  function setField(form, name, value) {
    var i = form.querySelector('input[name="' + name + '"]');
    if (!i) { i = document.createElement('input'); i.type = 'hidden'; i.name = name; form.appendChild(i); }
    i.value = value;
  }
  document.querySelectorAll('form[data-gps]').forEach(function (form) {
    if (!fieldPage || !navigator.geolocation) return;
    form.addEventListener('submit', function (ev) {
      if (form.dataset.gpsDone) return;                  // segundo paso: ya trae la ubicación
      if (!form.checkValidity()) return;
      ev.preventDefault();
      var b = form.querySelector('button[type=submit]');
      if (b) { b.disabled = true; b.dataset.label = b.textContent; b.textContent = 'Obteniendo ubicación…'; }
      var go = function () { form.dataset.gpsDone = '1'; if (b) b.textContent = 'Enviando…'; HTMLFormElement.prototype.submit.call(form); };
      navigator.geolocation.getCurrentPosition(function (p) {
        setField(form, 'gps_lat', p.coords.latitude);
        setField(form, 'gps_lng', p.coords.longitude);
        setField(form, 'gps_acc', Math.round(p.coords.accuracy || 0));
        go();
      }, go, { enableHighAccuracy: true, timeout: 10000, maximumAge: 30000 });
    });
  });

  /* ---------- Evitar doble envío en los pasos ---------- */
  document.querySelectorAll('[data-step-action]').forEach(function (f) {
    f.addEventListener('submit', function () { var b = f.querySelector('button[type=submit]'); if (b) { b.disabled = true; } });
  });

  /* ---------- Aviso: paso sin marcar en N minutos ---------- */
  var card = document.querySelector('[data-step-card]');
  var dialog = document.getElementById('step-reminder');
  if (!card || !dialog || typeof dialog.showModal !== 'function') return;

  var limit = (parseInt(card.dataset.reminder, 10) || 5) * 60;
  var offset = (parseInt(card.dataset.now, 10) || 0) - Date.now() / 1000; // reloj del servidor
  var stepAt = parseInt(card.dataset.stepAt, 10) || (Date.now() / 1000 + offset);
  var snoozeUntil = 0, timer = null;

  function serverNow() { return Date.now() / 1000 + offset; }
  function minutesSince() { return Math.floor((serverNow() - stepAt) / 60); }

  function show() {
    if (dialog.open) return;
    var t = dialog.querySelector('[data-reminder-text]');
    if (t) t.textContent = 'Han pasado ' + minutesSince() + ' minutos sin marcar el siguiente paso.';
    dialog.showModal();
    if (navigator.vibrate) navigator.vibrate([300, 150, 300]);
  }

  function check() {
    clearTimeout(timer);
    var due = Math.max(stepAt + limit, snoozeUntil);
    var wait = due - serverNow();
    if (wait <= 0) { show(); } else { timer = setTimeout(check, Math.min(wait, 60) * 1000); }
  }

  dialog.querySelector('[data-reminder-later]').addEventListener('click', function () {
    snoozeUntil = serverNow() + limit; dialog.close(); check();
  });
  dialog.querySelector('[data-reminder-go]').addEventListener('click', function () {
    snoozeUntil = serverNow() + limit; dialog.close();
    card.scrollIntoView({ behavior: 'smooth', block: 'start' });
    var target = card.querySelector('[data-camera]') ? card.querySelector('.camera-btn') : card.querySelector('textarea, form[data-step-action] button[type=submit]');
    if (target) { target.focus(); }
    check();
  });
  document.addEventListener('visibilitychange', function () { if (!document.hidden) check(); });
  check();
})();
