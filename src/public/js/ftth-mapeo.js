/* Portal KN 2.28 · Mapeo de elementos FTTH (app Kamsys Agents).
 * Grabar recorrido → Pausar recorrido → Finalizar recorrido. Mientras se graba, se elige el elemento (manga, caja NAP, poste…) y
 * «Colocar aquí» lo marca en la posición GPS con autonumeración. Al finalizar se guarda en el servidor (carpeta «Elementos y
 * Recorridos FTTH») con sus archivos KMZ, KML, CSV y PDF, que luego se descargan desde la app o el portal. */
(function () {
    'use strict';
    var cfg = JSON.parse(document.getElementById('mp-config').textContent);
    var $ = function (id) { return document.getElementById(id); };
    var ABBR = { poste: 'P', nap: 'NAP', mufa: 'M', distribucion: 'CD', splitter: 'SP', reserva: 'R', registro: 'RG', odf: 'ODF', cliente: 'C', otro: '?' };
    var SHORT = { poste: 'Poste', nap: 'Caja NAP', mufa: 'Manga', distribucion: 'Caja distrib.', splitter: 'Splitter', reserva: 'Reserva', registro: 'Registro', odf: 'ODF', cliente: 'Cliente', otro: 'Otro' };
    var hasBridge = !!(window.KamsysAgent && window.KamsysAgent.requestGps);
    var TYPES = {};
    cfg.types.forEach(function (t) { TYPES[t.key] = t; });
    function esc(s) { return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function store(k, v) { try { if (v === undefined) { return JSON.parse(localStorage.getItem(k) || 'null'); } localStorage.setItem(k, JSON.stringify(v)); } catch (e) { return null; } return v; }
    function label(t) { return (TYPES[t] || {}).label || t; }
    function color(t) { return (TYPES[t] || {}).color || '#607d8b'; }
    var toastT = null;
    function toast(m, err, ms) { var t = $('toast'); t.innerHTML = m; t.className = err ? 'err' : ''; t.style.display = 'block'; clearTimeout(toastT); toastT = setTimeout(function () { t.style.display = 'none'; }, ms || (err ? 7000 : 3000)); }

    /* ---------------- mapa ---------------- */
    var o = { maxZoom: 21, maxNativeZoom: 19 };
    var sat = L.layerGroup([L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', L.extend({ attribution: '© Esri' }, o)),
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}', o)]);
    var streets = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}', L.extend({ attribution: '© Esri' }, o));
    var map = L.map('map', { center: cfg.center, zoom: Math.max(cfg.zoom || 15, 16), layers: [sat], zoomControl: false });
    L.control.zoom({ position: 'bottomright' }).addTo(map);
    L.control.layers({ 'Satélite': sat, 'Calles': streets }, null, { position: 'topright' }).addTo(map);
    L.control.scale({ imperial: false }).addTo(map);
    var netLayer = L.layerGroup().addTo(map), recLayer = L.featureGroup().addTo(map);
    var codes = {};
    if (cfg.data) {   // la red ya registrada, de fondo, para orientarse
        fetch(cfg.data, { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (d) {
            (d.elements || []).forEach(function (e) {
                if (e.cd) { codes[String(e.cd).toUpperCase()] = true; }
                if (e.g === 'Point') { L.circleMarker(e.c, { radius: e.t === 'poste' ? 3 : 5, color: '#fff', weight: 1, fillColor: e.k || '#90a4ae', fillOpacity: 0.7, interactive: false }).addTo(netLayer); }
                else if (e.g === 'LineString') { L.polyline(e.c, { color: e.k || '#90a4ae', weight: 2, opacity: 0.5, interactive: false }).addTo(netLayer); }
            });
            draw();
        }).catch(function () { });
    }

    /* ---------------- estado ---------------- */
    var KEY = 'ftth-mapeo';
    var S = store(KEY) || {};
    S.state = S.state || 'idle';          // idle | rec | paused | done
    S.items = S.items || []; S.track = S.track || [];
    if (S.state === 'rec') { S.state = 'paused'; }   // al volver a abrir nunca está grabando
    var type = store('ftth-mapeo-type') || 'poste';
    var fix = null, follow = true, poll = null, watchId = null, tick = null;
    function save() { store(KEY, { state: S.state, items: S.items, track: S.track, started: S.started, elapsed: S.elapsed || 0, finished: S.finished, saved: S.saved || null, name: S.name, notes: S.notes }); }
    function elapsed() { return (S.elapsed || 0) + (S.state === 'rec' && S.resumed ? Date.now() - S.resumed : 0); }
    function clock(ms) { var s = Math.floor(ms / 1000), m = Math.floor(s / 60), h = Math.floor(m / 60); return (h ? h + ':' : '') + ('0' + (m % 60)).slice(-2) + ':' + ('0' + (s % 60)).slice(-2); }
    function dist(a, b) {
        var R = 6371000, k = Math.PI / 180, dLat = (b[0] - a[0]) * k, dLng = (b[1] - a[1]) * k;
        var h = Math.sin(dLat / 2) * Math.sin(dLat / 2) + Math.cos(a[0] * k) * Math.cos(b[0] * k) * Math.sin(dLng / 2) * Math.sin(dLng / 2);
        return 2 * R * Math.asin(Math.min(1, Math.sqrt(h)));
    }
    function length(pts) { var m = 0; for (var i = 1; i < pts.length; i++) { m += dist(pts[i - 1], pts[i]); } return m; }

    /* ---------------- numeración ---------------- */
    var nums = store('ftth-mapeo-num') || {};
    function conf(t) { if (!nums[t]) { nums[t] = { on: true, prefix: (ABBR[t] || 'E') + '-', next: 1, step: 1, pad: 3 }; } return nums[t]; }
    function fmt(n, c) { var s = String(n); while (s.length < c.pad) { s = '0' + s; } return c.prefix + s; }
    function taken(code) { var c = code.toUpperCase(); if (codes[c]) { return true; } return S.items.some(function (i) { return String(i.code || '').toUpperCase() === c; }); }
    function peek(t) { var c = conf(t); if (!c.on) { return null; } var n = Number(c.next) || 1, g = 0; while (taken(fmt(n, c)) && g++ < 10000) { n += Number(c.step) || 1; } c.next = n; return fmt(n, c); }
    function use(t) { var code = peek(t); if (code) { var c = conf(t); c.next = Number(c.next) + (Number(c.step) || 1); store('ftth-mapeo-num', nums); } return code; }
    function numForm() {
        var c = conf(type);
        sheet('<div class="h"><span class="ico" style="background:' + color(type) + '">' + ABBR[type] + '</span><b>Numeración · ' + esc(SHORT[type]) + '</b><button class="x" id="n-x">×</button></div>' +
            '<label style="display:flex;gap:8px;align-items:center"><input type="checkbox" id="n-on"' + (c.on ? ' checked' : '') + '> Poner código automático</label><div class="f">' +
            '<label>Prefijo</label><input id="n-p" value="' + esc(c.prefix) + '" maxlength="30" style="text-transform:uppercase">' +
            '<label>Próximo número</label><input id="n-n" type="number" min="0" value="' + c.next + '">' +
            '<label>Incremento</label><input id="n-s" type="number" min="1" value="' + c.step + '">' +
            '<label>Dígitos</label><input id="n-d" type="number" min="1" max="8" value="' + c.pad + '"></div><p class="big" id="n-v"></p>' +
            '<div class="row"><button class="btn" id="n-ok">Listo</button></div>');
        function read() {
            c.on = $('n-on').checked; c.prefix = $('n-p').value.trim().toUpperCase(); c.next = Math.max(0, Number($('n-n').value) || 0);
            c.step = Math.max(1, Number($('n-s').value) || 1); c.pad = Math.min(8, Math.max(1, Number($('n-d').value) || 1));
            $('n-v').textContent = c.on ? 'Próximo: ' + peek(type) : 'Sin código';
        }
        ['n-on', 'n-p', 'n-n', 'n-s', 'n-d'].forEach(function (id) { if ($(id)) { $(id).oninput = read; $(id).onchange = read; } });
        read();
        $('n-ok').onclick = $('n-x').onclick = function () { read(); store('ftth-mapeo-num', nums); closeSheet(); render(); };
    }

    /* ---------------- GPS ---------------- */
    var seq = 0, wait = {};
    window.kamsysGpsResult = function (id, lat, lng, acc, err) {
        var cb = wait[id]; delete wait[id];
        if (cb) { cb(err ? null : { lat: Number(lat), lng: Number(lng), acc: acc === null || acc === undefined ? null : Math.round(Number(acc)) }, err); }
    };
    function gps(cb) {
        if (hasBridge) { var id = String(++seq); wait[id] = cb; window.KamsysAgent.requestGps(id); return; }
        if (!window.isSecureContext || !navigator.geolocation) { cb(null, 'Aquí no hay GPS: use la app Kamsys Agents.'); return; }
        navigator.geolocation.getCurrentPosition(function (p) { cb({ lat: p.coords.latitude, lng: p.coords.longitude, acc: Math.round(p.coords.accuracy) }); },
            function () { cb(null, 'El GPS no respondió.'); }, { enableHighAccuracy: true, timeout: 20000, maximumAge: 0 });
    }
    function onFix(g) {
        fix = { lat: g.lat, lng: g.lng, acc: g.acc, t: Date.now() };
        if (S.state === 'rec') {
            var last = S.track[S.track.length - 1];
            if ((g.acc === null || g.acc <= 40) && (!last || dist([last[0], last[1]], [g.lat, g.lng]) >= 3)) { S.track.push([g.lat, g.lng, g.acc, Date.now()]); save(); }
        }
        draw();
        if (follow) { map.setView([g.lat, g.lng], Math.max(map.getZoom(), 18), { animate: false }); }
        stat();
    }
    function startGps() {
        stopGps();
        if (hasBridge) { var loop = function () { gps(function (g) { if (g) { onFix(g); } if (S.state === 'rec') { poll = setTimeout(loop, 3000); } }); }; loop(); }
        else if (window.isSecureContext && navigator.geolocation) {
            watchId = navigator.geolocation.watchPosition(function (p) { onFix({ lat: p.coords.latitude, lng: p.coords.longitude, acc: Math.round(p.coords.accuracy) }); },
                function () { toast('El GPS no responde.', true); }, { enableHighAccuracy: true, maximumAge: 2000, timeout: 30000 });
        } else { toast('Aquí no hay GPS: abra el mapeo desde la app Kamsys Agents.', true, 8000); }
    }
    function stopGps() { if (watchId !== null && navigator.geolocation) { navigator.geolocation.clearWatch(watchId); } watchId = null; clearTimeout(poll); poll = null; }

    /* ---------------- dibujo ---------------- */
    function draw() {
        recLayer.clearLayers();
        if (S.track.length > 1) { L.polyline(S.track.map(function (p) { return [p[0], p[1]]; }), { color: '#ff1744', weight: 4, opacity: 0.9, interactive: false }).addTo(recLayer); }
        S.items.forEach(function (it) {
            L.marker([it.lat, it.lng], { interactive: false, icon: L.divIcon({ className: '', iconSize: [28, 28], iconAnchor: [14, 14], html: '<div class="pin" style="background:' + color(it.type) + '">' + ABBR[it.type] + '</div>' }) })
                .bindTooltip(esc(it.code || SHORT[it.type]), { permanent: true, direction: 'right', offset: [12, 0], className: 'lbl' }).addTo(recLayer);
        });
        if (fix) {
            L.circle([fix.lat, fix.lng], { radius: fix.acc || 0, color: '#1e88e5', weight: 1, fillOpacity: 0.08, interactive: false }).addTo(recLayer);
            L.marker([fix.lat, fix.lng], { interactive: false, icon: L.divIcon({ className: '', iconSize: [16, 16], iconAnchor: [8, 8], html: '<div class="me"></div>' }) }).addTo(recLayer);
        }
    }
    function stat() {
        var t = S.state === 'idle' ? 'Toque «Grabar recorrido» para empezar.' :
            (S.state === 'paused' ? '⏸ En pausa · ' : (S.state === 'done' ? '■ Finalizado · ' : '')) + clock(elapsed()) + ' · ' + Math.round(length(S.track)) + ' m · <b>' + S.items.length + '</b> elemento(s)' +
            (S.state === 'rec' ? (fix ? ' · GPS ±' + (fix.acc === null ? '?' : fix.acc) + ' m' : ' · esperando GPS…') : '');
        $('st').innerHTML = t;
        $('next').textContent = peek(type) || 'sin código';
        $('b-go-t').textContent = S.state === 'rec' ? 'Grabando ' + clock(elapsed()) : (S.state === 'paused' ? 'Reanudar recorrido' : 'Grabar recorrido');
    }
    function render() {
        var rec = S.state === 'rec', paused = S.state === 'paused';
        $('b-go').className = 'rb go' + (rec ? ' on' : '');
        $('b-go').disabled = S.state === 'done';
        $('b-pause').disabled = !rec;
        $('b-end').disabled = !(rec || paused || S.state === 'done');
        $('b-place').disabled = !(rec || paused);
        $('types').innerHTML = cfg.types.map(function (t) {
            return '<div class="ty' + (t.key === type ? ' on' : '') + '" data-t="' + t.key + '"><div class="ico" style="background:' + t.color + '">' + ABBR[t.key] + '</div>' + esc(SHORT[t.key] || t.label) + '</div>';
        }).join('');
        $('types').querySelectorAll('.ty').forEach(function (el) {
            el.onclick = function () { type = el.getAttribute('data-t'); store('ftth-mapeo-type', type); render(); };
        });
        var on = $('types').querySelector('.ty.on');
        if (on && on.scrollIntoView) { on.scrollIntoView({ inline: 'center', block: 'nearest' }); }
        $('tl').textContent = label(type);
        stat();
    }

    /* ---------------- botones ---------------- */
    $('follow').onchange = function () { follow = this.checked; };
    $('b-num').onclick = numForm;
    $('b-go').onclick = function () {
        if (S.state === 'rec') { return; }
        if (!hasBridge && !(window.isSecureContext && navigator.geolocation)) { toast('El mapeo necesita el GPS de la app Kamsys Agents.', true, 8000); return; }
        if (S.state === 'idle') { S.started = Date.now(); S.elapsed = 0; S.items = []; S.track = []; S.saved = null; }
        S.state = 'rec'; S.resumed = Date.now(); save();
        startGps();
        clearInterval(tick); tick = setInterval(stat, 1000);
        render();
        toast('⏺ Grabando el recorrido. Elija el elemento y toque «Colocar aquí» en cada uno.', false, 4000);
    };
    $('b-pause').onclick = function () {
        if (S.state !== 'rec') { return; }
        S.elapsed = elapsed(); S.state = 'paused'; S.resumed = null; save();
        stopGps(); clearInterval(tick);
        render();
    };
    $('b-end').onclick = function () {
        if (S.state === 'done') { finish(); return; }
        if (S.state === 'rec') { S.elapsed = elapsed(); }
        if (!S.items.length && S.track.length < 2) {
            if (confirm('El recorrido está vacío (sin elementos ni ruta). ¿Descartarlo?')) { reset(); }
            return;
        }
        S.state = 'done'; S.resumed = null; S.finished = Date.now(); save();
        stopGps(); clearInterval(tick);
        render();
        finish();
    };
    $('b-place').onclick = function () {
        var b = this;
        function put(g) {
            var code = use(type);
            S.items.push({ type: type, code: code, lat: g.lat, lng: g.lng, acc: g.acc, t: Date.now() });
            save(); draw(); stat();
            toast(esc(code || SHORT[type]) + ' colocado' + (g.acc ? ' (±' + g.acc + ' m)' : '') + '.', false, 1800);
        }
        if (fix && Date.now() - fix.t < 10000) { put(fix); return; }
        b.disabled = true; b.textContent = 'Buscando GPS…';
        gps(function (g, err) {
            b.disabled = false; b.textContent = '📍 Colocar aquí';
            if (!g) { toast(esc(err || 'Sin GPS.'), true); return; }
            onFix(g); put(fix);
        });
    };
    $('b-undo').onclick = function () {
        var it = S.items[S.items.length - 1];
        if (!it || S.state === 'done' || !confirm('¿Quitar ' + (it.code || SHORT[it.type]) + '?')) { return; }
        S.items.pop();
        if (it.code) { var c = conf(it.type); c.next = Number(c.next) - (Number(c.step) || 1); store('ftth-mapeo-num', nums); }
        save(); draw(); stat();
    };

    /* ---------------- finalizar: guardar en el servidor y exportar ---------------- */
    function sheet(h) { $('sheet').innerHTML = h; $('sheet').className = 'open'; $('shade').className = 'open'; }
    function closeSheet() { $('sheet').className = ''; $('shade').className = ''; }
    function stamp(t) { var d = new Date(t || Date.now()); function p(n) { return ('0' + n).slice(-2); } return p(d.getDate()) + '/' + p(d.getMonth() + 1) + '/' + d.getFullYear() + ' ' + p(d.getHours()) + ':' + p(d.getMinutes()); }
    function defName() { return 'Recorrido ' + stamp(S.started) + ' · ' + cfg.user; }
    function finish() {
        var h = '<div class="h"><b>Recorrido finalizado</b><button class="x" id="f-x" title="Cerrar">×</button></div>';
        h += '<p class="big">' + S.items.length + ' elemento(s) · ' + Math.round(length(S.track)) + ' m · ' + clock(elapsed()) + '</p><p class="note">' + esc(summary()) + '</p>';
        if (S.saved) {
            h += '<div class="ok">✔ Guardado en <b>Elementos y Recorridos FTTH</b>.</div><p class="note">Exportar (desde el servidor):</p>' +
                '<div class="row">' + ['kmz', 'kml', 'csv', 'pdf'].map(function (f) { return '<button class="btn ghost" data-f="' + f + '">' + f.toUpperCase() + '</button>'; }).join('') + '</div>' +
                '<div class="row"><a class="btn" href="' + esc(S.saved.folder) + '">📁 Ver la carpeta</a><button class="btn red" id="f-new">⏺ Nuevo recorrido</button></div>';
        } else {
            h += '<div class="f"><label>Nombre del recorrido</label><input id="f-name" maxlength="190" value="' + esc(S.name || defName()) + '">' +
                '<label>Notas (opcional)</label><textarea id="f-notes" rows="2" maxlength="5000">' + esc(S.notes || '') + '</textarea></div>' +
                '<p class="note">Se guarda en el servidor con sus archivos KMZ, KML, CSV y PDF, en la carpeta «Elementos y Recorridos FTTH» de Mapa FTTH.</p>' +
                '<div class="row"><button class="btn green" id="f-save">💾 Guardar recorrido</button></div>' +
                '<div class="row"><button class="btn ghost" id="f-more">▶ Seguir grabando</button><button class="btn ghost" id="f-drop" style="color:#b71c1c">Descartar</button></div>';
        }
        sheet(h);
        $('f-x').onclick = closeSheet;
        if (S.saved) {
            $('sheet').querySelectorAll('[data-f]').forEach(function (b) { b.onclick = function () { fromServer(b.getAttribute('data-f')); }; });
            $('f-new').onclick = function () { if (confirm('¿Empezar un recorrido nuevo?')) { reset(); closeSheet(); } };
            return;
        }
        $('f-more').onclick = function () { closeSheet(); S.state = 'paused'; save(); render(); $('b-go').onclick(); };
        $('f-drop').onclick = function () { if (confirm('¿Descartar el recorrido sin guardarlo? Se pierden los ' + S.items.length + ' elemento(s).')) { reset(); closeSheet(); } };
        $('f-save').onclick = upload;
    }
    function summary() {
        var c = {};
        S.items.forEach(function (i) { c[i.type] = (c[i.type] || 0) + 1; });
        var PL = { poste: 'postes', nap: 'cajas NAP', mufa: 'mangas', distribucion: 'cajas de distribución', splitter: 'splitters', reserva: 'reservas', registro: 'registros',
            odf: 'ODF', cliente: 'clientes', otro: 'otros' };
        return Object.keys(c).map(function (t) { return c[t] + ' ' + (c[t] === 1 ? (t === 'nap' ? 'caja NAP' : t === 'odf' ? 'ODF' : SHORT[t].toLowerCase()) : PL[t]); }).join(' · ') || 'Sin elementos marcados';
    }
    function reset() { S = { state: 'idle', items: [], track: [] }; save(); stopGps(); clearInterval(tick); fix = null; draw(); render(); }

    function doc(name) {
        return {
            title: name,
            points: S.items.map(function (it) { return { name: it.code || SHORT[it.type], type: it.type, label: label(it.type), lat: it.lat, lng: it.lng, acc: it.acc, t: it.t, color: color(it.type) }; }),
            lines: S.track.length > 1 ? [{ name: 'Recorrido GPS', coords: S.track.map(function (p) { return [p[0], p[1]]; }), color: '#ff1744' }] : []
        };
    }
    function files(name) {
        var d = doc(name), out = {};
        var kdoc = { name: name, points: d.points.map(function (p) {
            return { name: p.name, desc: p.label + (p.acc ? ' · GPS ±' + p.acc + ' m' : '') + (p.t ? ' · ' + stamp(p.t) : ''), lat: p.lat, lng: p.lng, color: p.color, folder: p.label, data: { tipo: p.type, precision_m: p.acc } };
        }), lines: d.lines.map(function (l) { return { name: l.name, desc: Math.round(length(l.coords)) + ' m', coords: l.coords, color: l.color, width: 3 }; }) };
        out.kml = FtthExport.kml(kdoc);
        out.kmz = FtthExport.kmz(kdoc);
        var rows = [['codigo', 'tipo', 'latitud', 'longitud', 'precision_m', 'fecha']];
        d.points.forEach(function (p) { rows.push([p.name, p.label, p.lat.toFixed(7), p.lng.toFixed(7), p.acc === null || p.acc === undefined ? '' : p.acc, p.t ? stamp(p.t) : '']); });
        out.csv = FtthExport.csv(rows);
        var pdf = FtthExport.pdf({ footer: 'Kamsys Network · Elementos y Recorridos FTTH · ' + name });
        pdf.rect(0, 0, pdf.W, 64, { fill: '#0b2545' });
        pdf.text(pdf.M, 16, name, { size: 15, bold: true, color: '#ffffff', max: pdf.W - 2 * pdf.M });
        pdf.text(pdf.M, 42, 'Mapeo de elementos FTTH · ' + cfg.user, { size: 9, color: '#9ecbff' });
        var info = [['Inicio', stamp(S.started)], ['Duración', clock(elapsed())], ['Distancia', Math.round(length(S.track)) + ' m'], ['Elementos', String(S.items.length)]];
        info.forEach(function (r, i) { var x = pdf.M + i * 130; pdf.text(x, 76, r[0], { size: 7.5, color: '#6b7280' }); pdf.text(x, 86, r[1], { size: 11, bold: true }); });
        pdf.text(pdf.M, 102, summary(), { size: 8.5, color: '#374151', max: pdf.W - 2 * pdf.M });
        FtthExport.sketch(pdf, { x: pdf.M, y: 118, w: pdf.W - 2 * pdf.M, h: 330 }, d.lines, d.points);
        pdf.y = 462;
        pdf.text(pdf.M, pdf.y, 'Elementos', { size: 12, bold: true, color: '#0b2545' });
        pdf.y += 18;
        pdf.table([{ t: '#', w: 26, align: 'right' }, { t: 'Código', w: 96 }, { t: 'Tipo', w: 130 }, { t: 'Latitud', w: 70, align: 'right' }, { t: 'Longitud', w: 72, align: 'right' },
            { t: '± m', w: 34, align: 'right' }, { t: 'Fecha', w: 95 }],
        d.points.map(function (p, i) { return [String(i + 1), p.name, p.label, p.lat.toFixed(6), p.lng.toFixed(6), p.acc === null || p.acc === undefined ? '' : String(p.acc), p.t ? stamp(p.t) : '']; }));
        out.pdf = pdf.bytes();
        return out;
    }
    function upload() {
        var name = $('f-name').value.trim() || defName(), b = $('f-save');
        S.name = name; S.notes = $('f-notes').value.trim(); save();
        b.disabled = true; b.textContent = 'Guardando…';
        var fd = new FormData(), fl;
        try { fl = files(name); } catch (e) { b.disabled = false; b.textContent = '💾 Guardar recorrido'; toast('No se pudieron armar los archivos: ' + esc(e.message), true); return; }
        fd.append('name', name);
        fd.append('notes', S.notes);
        fd.append('started_at', String(S.started || ''));
        fd.append('finished_at', String(S.finished || Date.now()));
        fd.append('duration_s', String(Math.round(elapsed() / 1000)));
        fd.append('items', JSON.stringify(S.items));
        fd.append('track', JSON.stringify(S.track));
        var base = name.normalize ? name.normalize('NFD').replace(/[̀-ͯ]/g, '') : name;
        base = base.replace(/[^A-Za-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 60) || 'recorrido';
        Object.keys(FtthExport.MIME).forEach(function (f) { fd.append(f, new Blob([typeof fl[f] === 'string' ? new TextEncoder().encode(fl[f]) : fl[f]], { type: FtthExport.MIME[f] }), base + '.' + f); });
        fetch(cfg.store, { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': cfg.csrf } })
            .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) {
                if (!r.ok) { throw new Error(r.status === 419 ? 'La sesión venció: vuelva a abrir Mapa FTTH desde la app.' : (j.message || 'No se pudo guardar (' + r.status + ').')); }
                return j;
            }); })
            .then(function (j) { S.saved = { id: j.id, folder: j.folder, files: j.files }; save(); toast('✔ ' + esc(j.message)); finish(); })
            .catch(function (e) { b.disabled = false; b.textContent = '💾 Guardar recorrido'; toast(esc(e.message) + ' El recorrido sigue guardado en el teléfono: intente de nuevo.', true, 9000); });
    }
    function fromServer(f) {
        var url = S.saved && S.saved.files && S.saved.files[f];
        if (!url) { return; }
        var nm = S.name || 'recorrido';
        var name = (nm.normalize ? nm.normalize('NFD').replace(/[\u0300-\u036f]/g, '') : nm).replace(/[^A-Za-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 60) + '.' + f;
        if (!window.KamsysAgent) { location.href = url; return; }
        toast('Descargando ' + f.toUpperCase() + '…');
        fetch(url, { credentials: 'same-origin' }).then(function (r) { if (!r.ok) { throw new Error(); } return r.arrayBuffer(); })
            .then(function (buf) { var err = FtthExport.download(name, FtthExport.MIME[f], new Uint8Array(buf)); if (err) { toast(esc(err), true); } })
            .catch(function () { toast('No se pudo descargar.', true); });
    }

    /* ---------------- inicio ---------------- */
    render();
    draw();
    if (S.track.length || S.items.length) {
        var all = S.track.map(function (p) { return [p[0], p[1]]; }).concat(S.items.map(function (i) { return [i.lat, i.lng]; }));
        map.fitBounds(L.latLngBounds(all).pad(0.2), { maxZoom: 18 });
    }
    if (S.state === 'done') { finish(); }
    else if (S.state === 'paused' && (S.items.length || S.track.length)) { toast('Recorrido en pausa (' + S.items.length + ' elementos). Toque «Reanudar recorrido» o «Finalizar recorrido».', false, 6000); }
    window.__mapeo = { state: function () { return S; } };
})();
