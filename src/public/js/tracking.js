/* Portal KN · ubicación periódica del técnico (solo con el portal abierto, en horario laboral). */
(function () {
  'use strict';
  var el = document.getElementById('tracking-config');
  if (!el || !navigator.geolocation) return;
  var cfg = JSON.parse(el.textContent);
  var offset = cfg.now - Date.now() / 1000;            // reloj del servidor
  var token = (document.querySelector('meta[name=csrf-token]') || {}).content;

  function companyTime() {                               // hora de la empresa (America/Santo_Domingo)
    return new Date((Date.now() / 1000 + offset + cfg.utcOffset * 60) * 1000);
  }
  function inWindow() {
    var t = companyTime(), dow = t.getUTCDay() === 0 ? 7 : t.getUTCDay(), m = t.getUTCHours() * 60 + t.getUTCMinutes();
    return cfg.days.indexOf(dow) !== -1 && m >= cfg.from && m < cfg.to;
  }
  function send() {
    if (!inWindow() || document.hidden) return;
    navigator.geolocation.getCurrentPosition(function (p) {
      var body = new FormData();
      body.append('gps_lat', p.coords.latitude);
      body.append('gps_lng', p.coords.longitude);
      body.append('gps_acc', Math.round(p.coords.accuracy || 0));
      fetch(cfg.url, { method: 'POST', body: body, credentials: 'same-origin',
        headers: { 'X-CSRF-TOKEN': token, 'Accept': 'application/json' } }).catch(function () {});
    }, function () {}, { enableHighAccuracy: true, timeout: 20000, maximumAge: 60000 });
  }
  send();
  setInterval(send, cfg.interval * 60 * 1000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) send(); });
})();
