/* Portal KN 2.26 · Registrar en la red (web y app Kamsys Agents).
 * Caja de herramientas sobre el mapa: Colocar (icono → clic en el mapa, uno tras otro), Seleccionar, Editar (popup con los datos),
 * Cambiar (arrastrar; en la fibra, sus puntos) y Eliminar. La fibra se marca punto a punto y se engancha al poste más cercano (2–5 m).
 * Modo grabar: el GPS traza el recorrido; «Colocar aquí» marca el elemento elegido con autonumeración; al detener se guarda en el portal
 * y/o se exporta a KMZ, KML o CSV. */
(function () {
    'use strict';
    var cfg = JSON.parse(document.getElementById('ed-config').textContent);
    var $ = function (id) { return document.getElementById(id); };
    var projectSel = $('ed-project');
    var ABBR = { central: 'CE', olt: 'OLT', odf: 'ODF', nap: 'NAP', distribucion: 'CD', mufa: 'M', splitter: 'SP', poste: 'P', reserva: 'R',
        registro: 'RG', cliente: 'C', otro: '?', cable: 'F' };
    var hasBridge = !!(window.KamsysAgent && window.KamsysAgent.requestGps);
    function store(k, v) { try { if (v === undefined) { return JSON.parse(localStorage.getItem(k) || 'null'); } localStorage.setItem(k, JSON.stringify(v)); } catch (e) { return null; } return v; }

    projectSel.value = store('ed-project') || '';
    projectSel.addEventListener('change', function () { store('ed-project', projectSel.value); });
    function project() { return projectSel.value || null; }

    /* ---------------- conexión segura (la PC por http no da la ubicación) ---------------- */
    if (!hasBridge && !window.isSecureContext) {
        var sb = $('ed-secure');
        sb.innerHTML = '📍 Esta página se abrió por <b>http</b>: el navegador no da la ubicación (GPS) aquí. ' +
            (cfg.secureUrl ? '<a href="' + cfg.secureUrl + '">Abrir la versión segura (https)</a> — la PC debe estar conectada a Tailscale. ' : '') +
            'También puede marcar con clics en el mapa.';
        sb.style.display = 'block';
    }

    /* ---------------- mapa ---------------- */
    var tileOpts = { maxZoom: 21, maxNativeZoom: 19, referrerPolicy: 'strict-origin-when-cross-origin' };
    var streets = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}', L.extend({ attribution: '© Esri' }, tileOpts));
    var sat = L.layerGroup([
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', L.extend({ attribution: '© Esri' }, tileOpts)),
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}', tileOpts)
    ]);
    var map = L.map('ed-map', { center: cfg.center, zoom: cfg.zoom, layers: [sat], zoomControl: false, doubleClickZoom: false });
    L.control.zoom({ position: 'bottomright' }).addTo(map);
    L.control.layers({ 'Satélite': sat, 'Calles': streets }, null, { position: 'topright' }).addTo(map);
    L.control.scale({ imperial: false, position: 'bottomleft' }).addTo(map);
    var netLayer = L.featureGroup().addTo(map);
    var draft = L.featureGroup().addTo(map);
    var recLayer = L.featureGroup().addTo(map);
    function place() {   // la caja y la hoja empiezan debajo de la barra (y del aviso de http)
        var top = $('ed-map').offsetTop + 10;
        if (window.innerWidth > 640) { $('tb').style.top = top + 'px'; $('sheet').style.top = top + 'px'; $('sheet').style.maxHeight = 'calc(100% - ' + (top + 12) + 'px)'; }
        $('toast').style.top = top + 'px';
    }
    window.addEventListener('resize', place);

    var elems = {};    // id → elemento compacto {id,t,n,cd,g,c,k,cb,…}
    var layers = {};   // id → capa de Leaflet

    function esc(s) {
        return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function colorOf(t) { return (cfg.colors && cfg.colors[t]) || '#5d4037'; }
    function typeOf(key) { for (var i = 0; i < cfg.types.length; i++) { if (cfg.types[i].key === key) { return cfg.types[i]; } } return { key: key, label: key === 'cable' ? 'Fibra' : key, color: colorOf(key) }; }
    function pinHtml(t, pending) {
        if (t === 'poste' && !pending) { return '<div class="ed-pole"></div>'; }
        return '<div class="ed-pin' + (pending ? ' pending' : '') + '" style="background:' + colorOf(t) + '">' + (ABBR[t] || '?') + '</div>';
    }
    function pinIcon(t, pending) {
        var small = t === 'poste' && !pending;
        return L.divIcon({ className: '', html: pinHtml(t, pending), iconSize: small ? [12, 12] : [28, 28], iconAnchor: small ? [6, 6] : [14, 14] });
    }
    function canEdit(e) { return !!(cfg.manage || (e.cb && Number(e.cb) === Number(cfg.me))); }

    function addToMap(e) {
        removeFromMap(e.id);
        var layer;
        if (e.g === 'Point') {
            layer = L.marker(e.c, { icon: pinIcon(e.t), draggable: false, autoPan: true });
            layer.on('dragend', function () { movedPoint(e, layer); });
        } else if (e.g === 'LineString') {
            layer = L.polyline(e.c, { color: e.k || colorOf(e.t), weight: 4, opacity: 0.85, bubblingMouseEvents: false });
        } else if (e.g === 'Polygon') {
            layer = L.polygon(e.c, { color: e.k || colorOf(e.t), weight: 1, fillOpacity: 0.06, bubblingMouseEvents: false, interactive: false });
        }
        if (!layer) { return; }
        elems[e.id] = e;
        layers[e.id] = layer;
        layer.on('click', function (ev) { L.DomEvent.stop(ev); onElementClick(e, ev.latlng); });
        if (e.n) { layer.bindTooltip(esc(e.n), { direction: 'top', offset: [0, -10], className: 'ed-lbl' }); }
        netLayer.addLayer(layer);
        if (mode === 'move' && e.g === 'Point' && canEdit(e) && layer.dragging) { layer.dragging.enable(); }
    }
    function removeFromMap(id) {
        if (layers[id]) { netLayer.removeLayer(layers[id]); }
        delete layers[id];
        delete elems[id];
    }
    function polesList() {
        var out = [];
        Object.keys(elems).forEach(function (id) { var e = elems[id]; if (e.t === 'poste' && e.g === 'Point') { out.push(e); } });
        return out;
    }
    function codeTaken(code) {
        if (!code) { return false; }
        var c = code.toUpperCase();
        for (var id in elems) { if (elems[id].cd && String(elems[id].cd).toUpperCase() === c) { return true; } }
        for (var i = 0; rec && rec.items && i < rec.items.length; i++) { if (String(rec.items[i].code || '').toUpperCase() === c) { return true; } }
        return false;
    }
    function loadNet() {
        return fetch(cfg.data, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then(function (r) { return r.json(); })
            .then(function (d) {
                netLayer.clearLayers(); elems = {}; layers = {};
                (d.elements || []).forEach(addToMap);
            });
    }

    /* ---------------- GPS (nativo en la app, o el del navegador) ---------------- */
    var gpsSeq = 0;
    var gpsWait = {};
    window.kamsysGpsResult = function (id, lat, lng, acc, err) {
        var cb = gpsWait[id];
        delete gpsWait[id];
        if (cb) { cb(err ? null : { lat: Number(lat), lng: Number(lng), acc: acc === null || acc === undefined ? null : Math.round(Number(acc)) }, err); }
    };
    var NO_HTTPS = 'Esta página se abrió por http y el navegador no da la ubicación. Ábrala por https (vea el aviso arriba) o marque en el mapa.';
    function getGps(cb) {
        if (hasBridge) {
            var id = String(++gpsSeq);
            gpsWait[id] = cb;
            window.KamsysAgent.requestGps(id);
            return;
        }
        if (!window.isSecureContext) { cb(null, NO_HTTPS); return; }
        if (!navigator.geolocation) { cb(null, 'Este navegador no da la ubicación: marque en el mapa.'); return; }
        navigator.geolocation.getCurrentPosition(function (p) {
            cb({ lat: p.coords.latitude, lng: p.coords.longitude, acc: Math.round(p.coords.accuracy) });
        }, function (e) {
            cb(null, e.code === 1 ? 'El navegador no tiene permiso de ubicación: permítalo en el candado de la barra de direcciones, o marque en el mapa.'
                : 'El GPS no respondió: intente de nuevo o marque en el mapa.');
        }, { enableHighAccuracy: true, timeout: 20000, maximumAge: 0 });
    }

    /* ---------------- utilidades ---------------- */
    function dist(a, b) {
        var R = 6371000, toR = Math.PI / 180;
        var dLat = (b[0] - a[0]) * toR, dLng = (b[1] - a[1]) * toR;
        var h = Math.sin(dLat / 2) * Math.sin(dLat / 2) + Math.cos(a[0] * toR) * Math.cos(b[0] * toR) * Math.sin(dLng / 2) * Math.sin(dLng / 2);
        return 2 * R * Math.asin(Math.min(1, Math.sqrt(h)));
    }
    function lengthOf(pts) { var m = 0; for (var i = 1; i < pts.length; i++) { m += dist(pts[i - 1], pts[i]); } return m; }
    function nearestPole(lat, lng, maxM) {
        var best = null, bestD = maxM;
        polesList().forEach(function (p) {
            var d = dist([lat, lng], p.c);
            if (d <= bestD) { best = p; bestD = d; }
        });
        return best;
    }
    function req(method, url, body) {
        return fetch(url, {
            method: method, credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': cfg.csrf },
            body: body === undefined ? undefined : JSON.stringify(body)
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (j) {
                if (!r.ok) {
                    var msg = j.message || 'No se pudo guardar.';
                    if (j.errors) { msg = Object.keys(j.errors).map(function (k) { return j.errors[k][0]; }).join(' '); }
                    if (r.status === 403) { msg = 'No tiene permiso para esto.'; }
                    throw new Error(r.status === 419 ? 'La sesión venció: vuelva a entrar.' : msg);
                }
                return j;
            });
        });
    }
    function elUrl(id, suffix) { return cfg.element.replace(/\/0$/, '/' + id) + (suffix || ''); }
    function uploadPhoto(id, file, pos) {
        var fd = new FormData();
        fd.append('photo', file);
        if (pos) { fd.append('latitude', pos[0]); fd.append('longitude', pos[1]); }
        return fetch(cfg.photo.replace(/\/0\/fotos$/, '/' + id + '/fotos'), {
            method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': cfg.csrf }, body: fd
        }).then(function (r) { if (!r.ok) { throw new Error('La foto no se pudo subir (máx. 15 MB).'); } });
    }
    function val(id) { var el = $(id); return el ? el.value.trim() : ''; }
    function num(id) { var v = val(id); return v === '' ? null : Number(v); }
    function opts(obj, sel) {
        return Object.keys(obj).map(function (k) { return '<option value="' + k + '"' + (String(k) === String(sel) ? ' selected' : '') + '>' + esc(obj[k]) + '</option>'; }).join('');
    }
    var toastTimer = null;
    function toast(html, err, ms) {
        var t = $('toast');
        t.innerHTML = html;
        t.className = err ? 'err' : '';
        t.style.display = 'block';
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { t.style.display = 'none'; }, ms || (err ? 6000 : 3500));
        return t;
    }
    function sheet(html) { var s = $('sheet'); s.innerHTML = html; s.className = 'open'; s.scrollTop = 0; return s; }
    function closeSheet() { $('sheet').className = ''; $('sheet').innerHTML = ''; }

    /* ---------------- autonumeración ---------------- */
    var numbering = store('ed-num') || {};
    function numConf(type) {
        if (!numbering[type]) { numbering[type] = { on: true, prefix: (ABBR[type] || 'E') + '-', next: 1, step: 1, pad: 3 }; }
        return numbering[type];
    }
    function fmtCode(n, c) { var s = String(n); while (s.length < c.pad) { s = '0' + s; } return c.prefix + s; }
    function peekCode(type) {   // el próximo código libre, sin gastarlo
        var c = numConf(type);
        if (!c.on) { return null; }
        var n = Number(c.next) || 1, guard = 0;
        while (codeTaken(fmtCode(n, c)) && guard++ < 10000) { n += Number(c.step) || 1; }
        c.next = n;
        return fmtCode(n, c);
    }
    function useCode(type) {
        var code = peekCode(type);
        if (code) { var c = numConf(type); c.next = Number(c.next) + (Number(c.step) || 1); store('ed-num', numbering); }
        return code;
    }
    function numberingForm(type, done) {
        var c = numConf(type), t = typeOf(type);
        var h = '<div class="ed-h"><span class="ed-ico" style="background:' + t.color + '">' + (ABBR[type] || '?') + '</span><b>Autonumeración · ' + esc(t.label) + '</b><button class="x" id="n-x">×</button></div>';
        h += '<label class="ed-sw"><input type="checkbox" id="n-on"' + (c.on ? ' checked' : '') + '> Poner código automático a cada ' + esc(t.label.toLowerCase()) + '</label>';
        h += '<div class="ed-f"><div><label>Prefijo</label><input id="n-prefix" maxlength="30" value="' + esc(c.prefix) + '" style="text-transform:uppercase"></div>';
        h += '<div><label>Próximo número</label><input id="n-next" type="number" min="0" value="' + esc(c.next) + '"></div>';
        h += '<div><label>Incremento</label><input id="n-step" type="number" min="1" max="1000" value="' + esc(c.step) + '"></div>';
        h += '<div><label>Dígitos (ceros a la izquierda)</label><input id="n-pad" type="number" min="1" max="8" value="' + esc(c.pad) + '"></div></div>';
        h += '<p class="ed-stat" id="n-prev"></p><p class="ed-note">Si un código ya existe en la red, se salta al siguiente libre.</p>';
        h += '<div class="ed-row"><button class="ed-btn" id="n-ok">Listo</button></div>';
        sheet(h);
        function read() {
            c.on = $('n-on').checked; c.prefix = val('n-prefix').toUpperCase(); c.next = Math.max(0, num('n-next') || 0);
            c.step = Math.max(1, num('n-step') || 1); c.pad = Math.min(8, Math.max(1, num('n-pad') || 1));
            $('n-prev').textContent = c.on ? 'Próximo: ' + peekCode(type) : 'Sin código automático';
        }
        ['n-on', 'n-prefix', 'n-next', 'n-step', 'n-pad'].forEach(function (id) { $(id).oninput = read; $(id).onchange = read; });
        read();
        $('n-x').onclick = $('n-ok').onclick = function () { read(); store('ed-num', numbering); closeSheet(); if (done) { done(); } };
    }

    /* ================= caja de herramientas ================= */
    var mode = 'place';      // place | select | edit | move | delete
    var tool = null;         // tipo a colocar ('poste', 'nap', … o 'cable')
    var MODES = [['place', '➕', 'Colocar'], ['select', '👆', 'Selecc.'], ['edit', '✏️', 'Editar'], ['move', '✥', 'Cambiar'], ['delete', '🗑', 'Eliminar']];
    var tbMin = !!store('ed-tb-min');

    function renderToolbox() {
        var h = '<div class="tb-head"><span>Herramientas</span><button id="tb-min" title="Ocultar / mostrar">' + (tbMin ? '▸' : '▾') + '</button></div><div class="tb-body"><div class="tb-modes">';
        MODES.forEach(function (m) { h += '<button class="tb-mode' + (m[0] === 'delete' ? ' del' : '') + (mode === m[0] ? ' on' : '') + '" data-m="' + m[0] + '"><i>' + m[1] + '</i>' + m[2] + '</button>'; });
        h += '</div><div class="tb-icons">';
        h += '<div class="tb-ico fiber' + (tool === 'cable' && mode === 'place' ? ' on' : '') + '" data-t="cable" title="Fibra" style="background:' + colorOf('cable') + '">〰</div>';
        cfg.types.forEach(function (t) {
            h += '<div class="tb-ico' + (tool === t.key && mode === 'place' ? ' on' : '') + '" data-t="' + t.key + '" title="' + esc(t.label) + '" style="background:' + t.color + '">' + (ABBR[t.key] || '?') + '</div>';
        });
        h += '</div><div class="tb-hint" id="tb-hint">' + hint() + '</div>';
        if (mode === 'place' && tool && tool !== 'cable') {
            var code = peekCode(tool);
            h += '<div class="tb-num">№ <b>' + (code ? esc(code) : 'sin código') + '</b><button id="tb-num">Numeración</button></div>';
            h += '<button class="tb-gps" id="tb-gps">📍 Colocar en mi ubicación</button>';
        }
        h += '</div>';
        var tb = $('tb');
        tb.className = tbMin ? 'min' : '';
        tb.innerHTML = h;
        $('tb-min').onclick = function () { tbMin = !tbMin; store('ed-tb-min', tbMin); renderToolbox(); };
        tb.querySelectorAll('.tb-mode').forEach(function (b) { b.onclick = function () { setMode(b.getAttribute('data-m')); }; });
        tb.querySelectorAll('.tb-ico').forEach(function (b) { b.onclick = function () { pickTool(b.getAttribute('data-t')); }; });
        if ($('tb-num')) { $('tb-num').onclick = function () { numberingForm(tool, renderToolbox); }; }
        if ($('tb-gps')) {
            $('tb-gps').onclick = function () {
                var b = this; b.disabled = true; b.textContent = 'Buscando GPS…';
                getGps(function (g, err) {
                    b.disabled = false; b.textContent = '📍 Colocar en mi ubicación';
                    if (!g) { toast(esc(err), true, 8000); return; }
                    map.setView([g.lat, g.lng], Math.max(map.getZoom(), 18));
                    placeUnit(tool, g.lat, g.lng, g.acc, 'gps');
                });
            };
        }
        place();
    }
    function hint() {
        switch (mode) {
            case 'place':
                if (!tool) { return 'Elija un icono y haga clic en el mapa para colocarlo. Cada clic coloca otro.'; }
                if (tool === 'cable') { return 'Fibra: haga clic en cada poste o cambio de dirección; luego «Terminar».'; }
                return 'Clic en el mapa = un(a) <b>' + esc(typeOf(tool).label) + '</b>. Siga haciendo clic para colocar más.';
            case 'select': return 'Haga clic en un elemento para ver sus datos y acciones.';
            case 'edit': return 'Haga clic en un elemento para cambiar sus datos y propiedades.';
            case 'move': return 'Arrastre los elementos a su lugar. En una fibra: haga clic en ella y mueva sus puntos.';
            case 'delete': return 'Haga clic en el elemento que desea eliminar (se pide confirmación).';
        }
        return '';
    }
    function setMode(m) {
        if (fiber && fiber.pts.length && !confirm('¿Descartar la fibra que está marcando?')) { return; }
        stopFiber();
        stopRouteEdit(false);
        closeSheet();
        mode = m;
        if (m !== 'place') { tool = null; }
        map.closePopup();
        Object.keys(layers).forEach(function (id) {
            var l = layers[id], e = elems[id];
            if (e && e.g === 'Point' && l.dragging) { if (m === 'move' && canEdit(e)) { l.dragging.enable(); } else { l.dragging.disable(); } }
        });
        var mc = $('ed-map');
        mc.className = m === 'place' && tool ? 'cross' : (m === 'place' ? '' : 'hand');
        renderToolbox();
    }
    function pickTool(t) {
        if (mode !== 'place') { setMode('place'); }
        if (fiber && fiber.pts.length && t !== 'cable' && !confirm('¿Descartar la fibra que está marcando?')) { return; }
        stopFiber();
        closeSheet();
        tool = tool === t ? null : t;
        $('ed-map').className = tool ? 'cross' : '';
        renderToolbox();
        if (tool === 'cable') { fiberSetup(); }
    }

    /* ---------------- clics ---------------- */
    map.on('click', function (ev) {
        if (recOpen) { return; }
        if (routeEdit) { return; }
        if (mode === 'place' && tool === 'cable' && fiber) { addVertex(ev.latlng.lat, ev.latlng.lng, false); return; }
        if (mode === 'place' && tool && tool !== 'cable') { placeUnit(tool, ev.latlng.lat, ev.latlng.lng, null, 'mapa'); }
    });
    function onElementClick(e, latlng) {
        if (recOpen) { return; }
        if (routeEdit) { return; }
        if (mode === 'place') {
            if (tool === 'cable' && fiber) {
                if (e.g === 'Point') { addVertex(e.c[0], e.c[1], e.t === 'poste'); } else { addVertex(latlng.lat, latlng.lng, false); }
            } else if (tool) {
                placeUnit(tool, latlng.lat, latlng.lng, null, 'mapa');
            } else { showInfo(e, latlng); }
            return;
        }
        if (mode === 'select') { showInfo(e, latlng); return; }
        if (mode === 'edit') { openEdit(e); return; }
        if (mode === 'move') {
            if (!canEdit(e)) { toast('Solo puede cambiar lo que usted registró.', true); return; }
            if (e.g === 'LineString') { startRouteEdit(e); } else { toast('Arrastre el icono a su nuevo lugar.'); }
            return;
        }
        if (mode === 'delete') { askDelete(e); }
    }

    /* ---------------- colocar una unidad ---------------- */
    function placeUnit(type, lat, lng, acc, how) {
        var code = useCode(type);
        var ghost = L.marker([lat, lng], { icon: pinIcon(type, true), interactive: false }).addTo(draft);
        var body = { type: type, project_id: project(), latitude: lat, longitude: lng, accuracy: acc, captured_with: how, status: 'active', code: code };
        if (type === 'nap') { body.mounting = 'poste'; }
        renderToolbox();
        req('POST', cfg.register, body).then(function (j) {
            draft.removeLayer(ghost);
            addToMap(j.element);
            var t = toast(esc(j.message) + ' <button data-a="edit">Editar</button><button data-a="undo">Deshacer</button>');
            t.querySelector('[data-a=edit]').onclick = function () { t.style.display = 'none'; openEdit(elems[j.id]); };
            t.querySelector('[data-a=undo]').onclick = function () {
                t.style.display = 'none';
                req('DELETE', elUrl(j.id)).then(function () {
                    removeFromMap(j.id);
                    if (code) { var c = numConf(type); c.next = Number(c.next) - (Number(c.step) || 1); store('ed-num', numbering); renderToolbox(); }
                    toast('Se quitó ' + esc(j.label) + '.');
                }).catch(function (e) { toast(esc(e.message), true); });
            };
        }).catch(function (e) {
            draft.removeLayer(ghost);
            if (code) { var c = numConf(type); c.next = Number(c.next) - (Number(c.step) || 1); store('ed-num', numbering); renderToolbox(); }
            toast(esc(e.message), true);
        });
    }

    /* ---------------- seleccionar ---------------- */
    function showInfo(e, latlng) {
        var div = document.createElement('div');
        div.className = 'ed-pop';
        var mine = canEdit(e);
        div.innerHTML = '<b>' + esc(e.n || typeOf(e.t).label) + '</b><br><span class="ed-note">' + esc(typeOf(e.t).label) +
            (e.m ? ' · ' + Math.round(e.m) + ' m' : '') + (e.p ? ' · ' + e.p[1] + ' puertos' : '') + '</span>' +
            '<div class="ed-row"><button class="ed-btn" data-a="edit">' + (mine ? 'Editar' : 'Ver datos') + '</button>' +
            (mine ? '<button class="ed-btn ghost" data-a="move">Mover</button><button class="ed-btn red" data-a="del">Eliminar</button>' : '') + '</div>' +
            (cfg.canView ? '<div class="ed-row"><a href="' + cfg.show.replace(/\/0$/, '/' + e.id) + '">Ver ficha completa</a></div>' : '');
        var pop = L.popup({ maxWidth: 260 }).setLatLng(latlng).setContent(div).openOn(map);
        div.querySelector('[data-a=edit]').onclick = function () { map.closePopup(pop); openEdit(e); };
        if (mine) {
            div.querySelector('[data-a=del]').onclick = function () { map.closePopup(pop); askDelete(e); };
            div.querySelector('[data-a=move]').onclick = function () {
                map.closePopup(pop);
                setMode('move');
                if (e.g === 'LineString') { startRouteEdit(e); }
            };
        }
    }

    /* ---------------- editar (popup con datos y propiedades) ---------------- */
    function openEdit(e) {
        sheet('<p class="ed-note">Cargando…</p>');
        req('GET', elUrl(e.id)).then(function (d) { editForm(d); }).catch(function (er) { closeSheet(); toast(esc(er.message), true); });
    }
    function editForm(d) {
        var f = d.fields || {}, type = d.type, ro = !d.can_edit, t = typeOf(type);
        var dis = ro ? ' disabled' : '';
        var h = '<div class="ed-h"><span class="ed-ico" style="background:' + colorOf(type) + '">' + (ABBR[type] || '?') + '</span><b>' + esc(d.label) + '</b><button class="x" id="e-x">×</button></div>';
        h += '<p class="ed-note">' + esc(d.type_label) + (d.length_m ? ' · ' + d.length_m + ' m' : '') + (d.created_by ? ' · registró ' + esc(d.created_by) : '') +
            (d.created_at ? ' el ' + esc(d.created_at) : '') + (d.photos ? ' · ' + d.photos + ' foto(s)' : '') + '</p>';
        if (ro) { h += '<div class="ed-err">Solo puede cambiar lo que usted registró. Aquí ve los datos.</div>'; }
        h += '<div class="ed-f">';
        h += '<div><label>Código</label><input id="e-code" maxlength="80" value="' + esc(f.code) + '" style="text-transform:uppercase"' + dis + '></div>';
        h += '<div><label>Nombre / referencia</label><input id="e-name" maxlength="190" value="' + esc(f.name) + '"' + dis + '></div>';
        h += '<div><label>Estado</label><select id="e-status"' + dis + '>' + opts(cfg.statuses, f.status || 'active') + '</select></div>';
        h += '<div><label>Despliegue</label><select id="e-project"' + dis + '><option value="">—</option>' +
            cfg.projects.map(function (p) { return '<option value="' + p.id + '"' + (Number(f.ftth_project_id) === Number(p.id) ? ' selected' : '') + '>' + esc(p.label) + '</option>'; }).join('') + '</select></div>';
        if (type === 'cable') {
            h += '<div><label>Tipo de cable</label><select id="e-cable_type"' + dis + '><option value="">—</option>' + opts(cfg.cableTypes, f.cable_type) + '</select></div>';
            h += '<div><label>Hilos</label><input id="e-fiber_count" type="number" min="1" max="864" value="' + esc(f.fiber_count) + '"' + dis + '></div>';
            h += '<div><label>Nivel de la red</label><select id="e-network_level"' + dis + '><option value="">—</option>' + opts(cfg.levels, f.network_level) + '</select></div>';
            // 2.40 · troncal (feeder): fija los hilos del tramo
            h += '<div><label>Troncal (feeder)</label><select id="e-feeder_no"' + dis + '><option value="">—</option>' + (cfg.feeders || []).map(function (x) {
                return '<option value="' + x.no + '"' + (Number(f.feeder_no) === Number(x.no) ? ' selected' : '') + '>' + esc(x.name + ' · ' + x.strands + ' hilos') + '</option>'; }).join('') + '</select></div>';
            h += '<div><label>Reserva / cocas (m)</label><input id="e-slack_m" type="number" min="0" max="5000" value="' + esc(f.slack_m) + '"' + dis + '></div>';
        } else {
            h += '<div><label>Montaje</label><select id="e-mounting"' + dis + '><option value="">—</option>' + opts(cfg.mountings, f.mounting) + '</select></div>';
            if (t.ports || f.total_ports) {
                h += '<div><label>Puertos</label><input id="e-total_ports" type="number" min="0" max="4096" value="' + esc(f.total_ports) + '"' + dis + '></div>';
                h += '<div><label>Puertos de reserva</label><input id="e-reserved_ports" type="number" min="0" max="256" value="' + esc(f.reserved_ports) + '"' + dis + '></div>';
                h += '<div><label>Splitter</label><input id="e-splitter" maxlength="40" placeholder="1x16" value="' + esc(f.splitter) + '"' + dis + '></div>';
            }
            if (type === 'nap' || type === 'splitter') {   // 2.41 · hilo (color) que la alimenta
                h += '<div><label>Hilo que la alimenta</label><select id="e-strand_no"' + dis + '><option value="">Automático</option>' +
                    (cfg.fiberColors || []).map(function (c, i) { return '<option value="' + (i + 1) + '"' + (Number(f.strand_no) === i + 1 ? ' selected' : '') + '>' + (i + 1) + ' · ' + esc(c[0]) + '</option>'; }).join('') + '</select></div>';
            }
            if (t.splices || f.splice_capacity) {
                h += '<div><label>Capacidad de empalmes</label><input id="e-splice_capacity" type="number" min="0" max="1000" value="' + esc(f.splice_capacity) + '"' + dis + '></div>';
            }
            if (type === 'reserva' || f.slack_m) {
                h += '<div><label>Metros de reserva</label><input id="e-slack_m" type="number" min="0" max="5000" value="' + esc(f.slack_m) + '"' + dis + '></div>';
            }
            h += '<div><label>Nivel de la red</label><select id="e-network_level"' + dis + '><option value="">—</option>' + opts(cfg.levels, f.network_level) + '</select></div>';
        }
        h += '<div><label>Marca</label><input id="e-brand" maxlength="80" value="' + esc(f.brand) + '"' + dis + '></div>';
        h += '<div><label>Modelo</label><input id="e-model" maxlength="80" value="' + esc(f.model) + '"' + dis + '></div>';
        h += '<div class="full"><label>Dirección / referencia</label><input id="e-address" maxlength="500" value="' + esc(f.address) + '"' + dis + '></div>';
        h += '<div class="full"><label>Calle</label><input id="e-street" maxlength="160" value="' + esc(f.street) + '" placeholder="si se deja vacía, sale de la dirección"' + dis + '></div>';
        h += '<div class="full"><label>Notas</label><textarea id="e-notes" rows="2" maxlength="5000"' + dis + '>' + esc(f.notes) + '</textarea></div>';
        if (!ro) { h += '<div class="full"><label>Agregar foto</label><input id="e-photo" type="file" accept="image/*" capture="environment"></div>'; }
        h += '</div>';
        h += '<div class="ed-row">' + (ro ? '' : '<button class="ed-btn" id="e-save">Guardar</button>') + '<button class="ed-btn ghost" id="e-close">Cerrar</button></div>';
        if (!ro) { h += '<div class="ed-row"><button class="ed-btn ghost" id="e-move">✥ Mover</button><button class="ed-btn red" id="e-del">🗑 Eliminar</button></div>'; }
        if (d.url) { h += '<p class="ed-note"><a href="' + d.url + '">Ver ficha completa (hilos, empalmes, fotos)</a></p>'; }
        sheet(h);
        var e = elems[d.id] || { id: d.id, t: type, n: d.label, g: d.geometry };
        $('e-x').onclick = $('e-close').onclick = closeSheet;
        if (ro) { return; }
        $('e-move').onclick = function () { closeSheet(); setMode('move'); if (d.geometry === 'LineString') { startRouteEdit(e); } else { toast('Arrastre el icono a su nuevo lugar.'); } };
        $('e-del').onclick = function () { askDelete(e); };
        $('e-save').onclick = function () {
            var b = this; b.disabled = true; b.textContent = 'Guardando…';
            var body = {};
            ['code', 'name', 'status', 'cable_type', 'network_level', 'mounting', 'splitter', 'brand', 'model', 'address', 'street', 'notes'].forEach(function (k) {
                if ($('e-' + k)) { body[k] = val('e-' + k) || null; }
            });
            ['fiber_count', 'feeder_no', 'strand_no', 'slack_m', 'total_ports', 'reserved_ports', 'splice_capacity'].forEach(function (k) { if ($('e-' + k)) { body[k] = num('e-' + k); } });
            body.ftth_project_id = val('e-project') || null;
            var photo = $('e-photo') && $('e-photo').files[0];
            req('PUT', elUrl(d.id), body).then(function (j) {
                addToMap(j.element);
                return (photo ? uploadPhoto(d.id, photo, j.element.g === 'Point' ? j.element.c : null) : Promise.resolve()).then(function () {
                    closeSheet(); toast(esc(j.message) + (photo ? ' Foto subida.' : ''));
                }, function (er) { closeSheet(); toast(esc(j.message) + ' ' + esc(er.message), true); });
            }).catch(function (er) { b.disabled = false; b.textContent = 'Guardar'; toast(esc(er.message), true); });
        };
    }

    /* ---------------- cambiar (mover) ---------------- */
    function movedPoint(e, layer) {
        var p = layer.getLatLng(), old = e.c.slice();
        req('PUT', elUrl(e.id, '/mover'), { latitude: p.lat, longitude: p.lng }).then(function (j) {
            addToMap(j.element);
            if (e.t === 'poste') { loadNet(); }   // las fibras que pasan por el poste se mueven con él
            var t = toast(esc(j.message) + ' <button data-a="undo">Deshacer</button>');
            t.querySelector('[data-a=undo]').onclick = function () {
                t.style.display = 'none';
                req('PUT', elUrl(e.id, '/mover'), { latitude: old[0], longitude: old[1] }).then(function (k) {
                    addToMap(k.element); if (e.t === 'poste') { loadNet(); } toast('Se devolvió a su lugar.');
                }).catch(function (er) { toast(esc(er.message), true); });
            };
        }).catch(function (er) { layer.setLatLng(old); toast(esc(er.message), true); });
    }
    var routeEdit = null;   // {e, pts, line}
    function startRouteEdit(e) {
        stopRouteEdit(false);
        routeEdit = { e: e, pts: e.c.map(function (p) { return [p[0], p[1]]; }) };
        if (layers[e.id]) { layers[e.id].setStyle({ opacity: 0.25 }); }
        routeEdit.line = L.polyline(routeEdit.pts, { color: '#1e88e5', weight: 5, dashArray: '8 6', interactive: false }).addTo(draft);
        routeEdit.pts.forEach(function (p, i) {
            var m = L.marker(p, { draggable: true, icon: L.divIcon({ className: '', html: '<div class="ed-vtx drag"></div>', iconSize: [16, 16], iconAnchor: [8, 8] }) }).addTo(draft);
            m.on('drag', function () { var q = m.getLatLng(); routeEdit.pts[i] = [q.lat, q.lng]; routeEdit.line.setLatLngs(routeEdit.pts); stat(); });
            m.on('dragend', function () {   // se engancha al poste si queda cerca
                var q = m.getLatLng(), pole = nearestPole(q.lat, q.lng, fiberSnap());
                if (pole) { routeEdit.pts[i] = [pole.c[0], pole.c[1]]; m.setLatLng(pole.c); routeEdit.line.setLatLngs(routeEdit.pts); stat(); }
            });
        });
        var h = '<div class="ed-h"><span class="ed-ico" style="background:' + colorOf('cable') + '">〰</span><b>Mover la ruta · ' + esc(e.n) + '</b></div>';
        h += '<p class="ed-note">Arrastre los puntos azules. Si un punto queda a menos de ' + fiberSnap() + ' m de un poste, se engancha a él.</p><p class="ed-stat" id="re-stat"></p>';
        h += '<div class="ed-row"><button class="ed-btn ghost" id="re-cancel">Cancelar</button><button class="ed-btn" id="re-save">Guardar ruta</button></div>';
        sheet(h);
        function stat() { var s = $('re-stat'); if (s) { s.textContent = routeEdit.pts.length + ' puntos · ' + Math.round(lengthOf(routeEdit.pts)) + ' m'; } }
        stat();
        $('re-cancel').onclick = function () { stopRouteEdit(false); };
        $('re-save').onclick = function () {
            var b = this; b.disabled = true; b.textContent = 'Guardando…';
            req('PUT', elUrl(e.id, '/mover'), { points: routeEdit.pts }).then(function (j) {
                stopRouteEdit(true); addToMap(j.element); toast(esc(j.message));
            }).catch(function (er) { b.disabled = false; b.textContent = 'Guardar ruta'; toast(esc(er.message), true); });
        };
    }
    function stopRouteEdit(saved) {
        if (!routeEdit) { return; }
        if (!saved && layers[routeEdit.e.id]) { layers[routeEdit.e.id].setStyle({ opacity: 0.85 }); }
        draft.clearLayers();
        routeEdit = null;
        closeSheet();
    }

    /* ---------------- eliminar ---------------- */
    function askDelete(e) {
        if (!canEdit(e)) { toast('Solo puede eliminar lo que usted registró.', true); return; }
        if (!confirm('¿Eliminar ' + typeOf(e.t).label.toLowerCase() + ' ' + (e.n || '') + '?' + (e.t === 'cable' ? '\nSe borran también sus hilos y empalmes.' : '') + '\nNo se puede deshacer.')) { return; }
        req('DELETE', elUrl(e.id)).then(function (j) { removeFromMap(e.id); closeSheet(); map.closePopup(); toast(esc(j.message)); })
            .catch(function (er) { toast(esc(er.message), true); });
    }

    /* ================= fibra ================= */
    var fiber = null;   // {conf, pts, snapped}
    function fiberConf() {
        var c = store('ed-cable') || {};
        if (c.snapM === undefined) { c.snapM = 5; }
        if (c.snap === undefined) { c.snap = true; }
        return c;
    }
    function fiberSnap() { var c = fiberConf(); return c.snap ? Number(c.snapM) || 5 : 0; }
    function fiberSetup() {
        var last = fiberConf();
        var h = '<div class="ed-h"><span class="ed-ico" style="background:' + colorOf('cable') + '">〰</span><b>Colocar fibra</b><button class="x" id="c-x">×</button></div>';
        h += '<div class="ed-f"><div class="full"><label>Tipo de cable</label><select id="c-type">' + opts(cfg.cableTypes, last.type || 'adss') + '</select></div></div>';
        h += '<p class="ed-note">Hilos</p><div class="ed-chips" id="c-fibers">';
        cfg.fiberCounts.forEach(function (n) { h += '<button class="ed-chip' + (Number(last.fibers || 12) === n ? ' on' : '') + '" data-n="' + n + '">' + n + '</button>'; });
        h += '</div><div class="ed-f" style="margin-top:8px"><div><label>Otro (hilos)</label><input id="c-other" type="number" min="1" max="864"></div>';
        h += '<div><label>Nivel de la red</label><select id="c-level"><option value="">—</option>' + opts(cfg.levels, last.level || '') + '</select></div></div>';
        h += '<label class="ed-sw"><input type="checkbox" id="c-snap"' + (last.snap ? ' checked' : '') + '> Colocar en el poste más cercano</label>';
        h += '<div class="ed-f"><div class="full"><label>Distancia para engancharse al poste: <b id="c-snapv">' + last.snapM + '</b> m</label>' +
            '<input id="c-snapm" type="range" min="2" max="5" step="0.5" value="' + last.snapM + '"></div></div>';
        h += '<label class="ed-sw"><input type="checkbox" id="c-poles"' + (last.poles ? ' checked' : '') + '> Crear un poste en cada punto que no tenga</label>';
        h += '<div class="ed-row"><button class="ed-btn red" id="c-go">Empezar a marcar</button></div>';
        sheet(h);
        $('c-x').onclick = function () { closeSheet(); pickTool('cable'); };
        $('c-snapm').oninput = function () { $('c-snapv').textContent = this.value; };
        $('sheet').querySelectorAll('#c-fibers .ed-chip').forEach(function (c) {
            c.onclick = function () { $('sheet').querySelectorAll('#c-fibers .ed-chip').forEach(function (x) { x.classList.remove('on'); }); c.classList.add('on'); $('c-other').value = ''; };
        });
        $('c-go').onclick = function () {
            var on = $('sheet').querySelector('#c-fibers .ed-chip.on');
            var fibers = num('c-other') || (on ? Number(on.getAttribute('data-n')) : 0);
            if (!fibers) { toast('Elija cuántos hilos tiene la fibra.', true); return; }
            var conf = { type: val('c-type'), fibers: fibers, level: val('c-level'), snap: $('c-snap').checked, snapM: Number($('c-snapm').value), poles: $('c-poles').checked };
            store('ed-cable', conf);
            fiber = { conf: conf, pts: [], snapped: [] };
            fiberBar();
        };
    }
    function addVertex(lat, lng, isPole) {
        if (!fiber) { return; }
        var pole = isPole ? { c: [lat, lng] } : (fiber.conf.snap ? nearestPole(lat, lng, fiber.conf.snapM) : null);
        fiber.pts.push(pole ? [pole.c[0], pole.c[1]] : [lat, lng]);
        fiber.snapped.push(!!pole);
        fiberDraw();
    }
    function fiberDraw() {
        draft.clearLayers();
        L.polyline(fiber.pts, { color: colorOf('cable'), weight: 5, dashArray: '8 6', interactive: false }).addTo(draft);
        fiber.pts.forEach(function (p, i) {
            L.marker(p, { icon: L.divIcon({ className: '', html: '<div class="ed-vtx' + (fiber.snapped[i] ? ' snap' : '') + '"></div>', iconSize: [14, 14], iconAnchor: [7, 7] }), interactive: false }).addTo(draft);
        });
        var s = $('r-stat');
        if (s) {
            s.textContent = fiber.pts.length + ' punto(s) · ' + Math.round(lengthOf(fiber.pts)) + ' m' + (fiber.conf.snap ? ' · ' + fiber.snapped.filter(Boolean).length + ' en postes' : '');
            $('r-end').disabled = fiber.pts.length < 2;
            $('r-undo').disabled = !fiber.pts.length;
        }
    }
    function fiberBar() {
        var c = fiber.conf;
        var h = '<div class="ed-h"><span class="ed-ico" style="background:' + colorOf('cable') + '">〰</span><b>' + c.fibers + ' hilos · ' + esc(cfg.cableTypes[c.type] || '') + '</b>' +
            '<button class="ed-btn ghost" id="r-conf" style="padding:5px 9px;font-size:12px">Cambiar</button></div>';
        h += '<p class="ed-note">Haga clic en el mapa en cada poste o cambio de dirección, del inicio al final.' +
            (c.snap ? ' A menos de ' + c.snapM + ' m de un poste, el punto se coloca en el poste (verde).' : '') + '</p><p class="ed-stat" id="r-stat"></p>';
        h += '<div class="ed-row"><button class="ed-btn" id="r-gps">📍 Punto GPS</button><button class="ed-btn ghost" id="r-undo">↶ Deshacer</button></div>';
        h += '<div class="ed-row"><button class="ed-btn ghost" id="r-cancel">Cancelar</button><button class="ed-btn red" id="r-end">Terminar</button></div>';
        sheet(h);
        fiberDraw();
        $('r-conf').onclick = function () { if (!fiber.pts.length || confirm('¿Descartar los puntos marcados?')) { stopFiber(); fiberSetup(); } };
        $('r-undo').onclick = function () { fiber.pts.pop(); fiber.snapped.pop(); fiberDraw(); };
        $('r-cancel').onclick = function () { if (!fiber.pts.length || confirm('¿Descartar la ruta marcada?')) { fiber.pts = []; fiber.snapped = []; fiberDraw(); } };
        $('r-gps').onclick = function () {
            var b = this; b.disabled = true; b.textContent = 'Buscando GPS…';
            getGps(function (g, err) {
                b.disabled = false; b.textContent = '📍 Punto GPS';
                if (!g) { toast(esc(err), true, 8000); return; }
                addVertex(g.lat, g.lng, false);
                map.setView([g.lat, g.lng], Math.max(map.getZoom(), 18));
            });
        };
        $('r-end').onclick = fiberForm;
    }
    function fiberForm() {
        var c = fiber.conf;
        var code = peekCode('cable');
        var h = '<div class="ed-h"><span class="ed-ico" style="background:' + colorOf('cable') + '">〰</span><b>Fibra de ' + c.fibers + ' hilos · ' + Math.round(lengthOf(fiber.pts)) + ' m</b></div>';
        h += '<div class="ed-f">';
        h += '<div><label>Código</label><input id="f-code" maxlength="80" value="' + esc(code || '') + '" style="text-transform:uppercase"></div>';
        h += '<div><label>Nombre / tramo</label><input id="f-name" maxlength="190" placeholder="ODF → Mufa 1"></div>';
        h += '<div><label>Reserva / cocas (m)</label><input id="f-slack" type="number" min="0" max="5000"></div>';
        h += '<div><label>Estado</label><select id="f-status">' + opts(cfg.statuses, 'active') + '</select></div>';
        h += '<div><label>Marca</label><input id="f-brand" maxlength="80"></div><div><label>Modelo</label><input id="f-model" maxlength="80"></div>';
        h += '<div class="full"><label>Notas</label><textarea id="f-notes" rows="2" maxlength="5000"></textarea></div></div>';
        h += '<p class="ed-note">El inicio y el final se unen solos a la caja, ODF o central que esté a menos de 25 m. Los hilos se crean con su código de colores.</p>';
        h += '<div class="ed-row"><button class="ed-btn ghost" id="f-back">Seguir marcando</button><button class="ed-btn red" id="f-save">Guardar fibra</button></div>';
        sheet(h);
        $('f-back').onclick = fiberBar;
        $('f-save').onclick = function () {
            var b = this; b.disabled = true; b.textContent = 'Guardando…';
            var typed = val('f-code').toUpperCase();
            req('POST', cfg.register, { type: 'cable', project_id: project(), points: fiber.pts, snap: c.snap, snap_m: c.snapM, create_poles: c.poles,
                cable_type: c.type, fiber_count: c.fibers, network_level: c.level || null, code: typed, name: val('f-name'),
                slack_m: num('f-slack'), status: val('f-status'), brand: val('f-brand'), model: val('f-model'), notes: val('f-notes'), captured_with: 'mapa' })
                .then(function (j) {
                    if (typed && typed === code) { useCode('cable'); }
                    addToMap(j.element);
                    if (c.poles) { loadNet(); }
                    toast(esc(j.message) + (j.from ? ' Desde ' + esc(j.from) : '') + (j.to ? ' hasta ' + esc(j.to) : '') + '.');
                    fiber = { conf: c, pts: [], snapped: [] };
                    fiberBar();
                }).catch(function (er) { b.disabled = false; b.textContent = 'Guardar fibra'; toast(esc(er.message), true); });
        };
    }
    function stopFiber() { fiber = null; if (!routeEdit) { draft.clearLayers(); } }

    /* ================= modo grabar (GPS) =================
     * «Grabar» (arriba) cambia a «Grabando»; debajo aparece la barra con los iconos de los elementos, «Colocar aquí»,
     * pausa y lo que lleva el recorrido. Tocar «Grabando» detiene y ofrece guardar y exportar. */
    var rec = store('ed-rec') || { on: false, items: [], track: [] };
    rec.on = false;   // al abrir la página nunca está grabando; se ofrece continuar
    var recType = store('ed-rec-type') || 'poste';
    var fix = null, follow = true, watchId = null, pollTimer = null, tickTimer = null, meMarker = null, meCircle = null, trackLine = null;
    var recOpen = false;

    function saveRec() { store('ed-rec', { items: rec.items, track: rec.track, started: rec.started, elapsed: rec.elapsed || 0, saved: rec.saved || false }); }
    function recDraw() {
        recLayer.clearLayers();
        meMarker = null; meCircle = null;
        trackLine = L.polyline(rec.track.map(function (p) { return [p[0], p[1]]; }), { color: '#ff1744', weight: 4, opacity: 0.9, interactive: false }).addTo(recLayer);
        rec.items.forEach(function (it) {
            L.marker([it.lat, it.lng], { icon: pinIcon(it.type, !rec.saved), interactive: false }).addTo(recLayer)
                .bindTooltip(esc(it.code || typeOf(it.type).label), { permanent: true, direction: 'right', offset: [10, 0], className: 'ed-lbl' });
        });
        if (fix) {
            meCircle = L.circle([fix.lat, fix.lng], { radius: fix.acc || 0, color: '#1e88e5', weight: 1, fillOpacity: 0.08, interactive: false }).addTo(recLayer);
            meMarker = L.marker([fix.lat, fix.lng], { icon: L.divIcon({ className: '', html: '<div class="ed-me"></div>', iconSize: [16, 16], iconAnchor: [8, 8] }), interactive: false }).addTo(recLayer);
        }
    }
    function onFix(g) {
        fix = { lat: g.lat, lng: g.lng, acc: g.acc, t: Date.now() };
        if (rec.on) {
            var last = rec.track[rec.track.length - 1];
            var good = g.acc === null || g.acc === undefined || g.acc <= 40;
            if (good && (!last || dist([last[0], last[1]], [g.lat, g.lng]) >= 3)) { rec.track.push([g.lat, g.lng, g.acc, Date.now()]); saveRec(); }
        }
        if (meMarker) { meMarker.setLatLng([g.lat, g.lng]); meCircle.setLatLng([g.lat, g.lng]).setRadius(g.acc || 0); }
        if (trackLine) { trackLine.setLatLngs(rec.track.map(function (p) { return [p[0], p[1]]; })); }
        if (!meMarker) { recDraw(); }
        if (follow) { map.setView([g.lat, g.lng], Math.max(map.getZoom(), 18), { animate: false }); }
        recStat();
    }
    function startGps() {
        stopGps();
        if (hasBridge) {
            var loop = function () { getGps(function (g) { if (g) { onFix(g); } if (rec.on) { pollTimer = setTimeout(loop, 3000); } }); };
            loop();
        } else if (window.isSecureContext && navigator.geolocation) {
            watchId = navigator.geolocation.watchPosition(function (p) { onFix({ lat: p.coords.latitude, lng: p.coords.longitude, acc: Math.round(p.coords.accuracy) }); },
                function (e) { toast(e.code === 1 ? 'El navegador no tiene permiso de ubicación: permítalo en el candado de la barra de direcciones.' : 'El GPS no responde.', true, 8000); },
                { enableHighAccuracy: true, maximumAge: 2000, timeout: 30000 });
        }
    }
    function stopGps() {
        if (watchId !== null && navigator.geolocation) { navigator.geolocation.clearWatch(watchId); }
        watchId = null;
        clearTimeout(pollTimer);
        pollTimer = null;
    }
    function elapsed() { return (rec.elapsed || 0) + (rec.on && rec.resumedAt ? Date.now() - rec.resumedAt : 0); }
    function clock(ms) { var s = Math.floor(ms / 1000), m = Math.floor(s / 60), hh = Math.floor(m / 60); return (hh ? hh + ':' : '') + ('0' + (m % 60)).slice(-2) + ':' + ('0' + (s % 60)).slice(-2); }
    function recStat() {
        var s = $('rb-stat');
        if (s) {
            s.innerHTML = (rec.on ? '' : '⏸ En pausa · ') + clock(elapsed()) + ' · ' + Math.round(lengthOf(rec.track)) + ' m · <b>' + rec.items.length + '</b> elemento(s)' +
                (fix ? ' · GPS ±' + (fix.acc === null || fix.acc === undefined ? '?' : fix.acc) + ' m' : (rec.on ? ' · esperando GPS…' : ''));
        }
        var n = $('rb-next');
        if (n) { n.textContent = peekCode(recType) || 'sin código'; }
        var b = $('ed-rec-btn');
        b.className = 'top-btn' + (recOpen ? ' on' + (rec.on ? '' : ' paused') : '');
        $('ed-rec-txt').textContent = recOpen ? (rec.on ? 'Grabando ' + clock(elapsed()) : 'En pausa') : 'Grabar';
        b.title = recOpen ? 'Tocar para detener la grabación' : 'Recorrer con el GPS y marcar elementos';
    }

    function noGpsHere() {
        var h = '<div class="ed-h"><b>El GPS no está disponible aquí</b><button class="x" id="ng-x">×</button></div>';
        h += '<p>Esta página se abrió por <b>http</b>, y los navegadores solo entregan la ubicación en páginas seguras (<b>https</b>).</p>';
        if (cfg.secureUrl) { h += '<div class="ed-row"><a class="ed-btn" href="' + cfg.secureUrl + '">Abrir la versión segura</a></div><p class="ed-note">El equipo debe estar conectado a Tailscale.</p>'; }
        h += '<p class="ed-note">En el teléfono, use la app <b>Kamsys Agents</b> → Registrar en la red: allí el GPS funciona siempre.</p>';
        sheet(h);
        $('ng-x').onclick = closeSheet;
    }

    $('ed-rec-btn').onclick = function () {
        if (recOpen) { recStop(); return; }
        if (!hasBridge && !window.isSecureContext) { noGpsHere(); return; }
        if (fiber && fiber.pts.length && !confirm('¿Descartar la fibra que está marcando?')) { return; }
        stopFiber(); stopRouteEdit(false); closeSheet(); closeExport();
        if (rec.items.length || rec.track.length) {
            if (rec.saved) { rec = { on: false, items: [], track: [] }; saveRec(); }
            else if (!confirm('Hay una grabación sin guardar (' + rec.items.length + ' elementos). ¿Continuarla?\n(Cancelar = verla para guardar o exportar)')) { recBar(); recStop(); return; }
        }
        recBar();
        recResume();
        toast('⏺ Grabando: camine el recorrido y toque «Colocar aquí» en cada elemento.', false, 4000);
    };
    function recBar() {
        recOpen = true;
        $('tb').style.display = 'none';
        var h = '<div class="rb-stat"><span class="s" id="rb-stat"></span>' +
            '<label><input type="checkbox" id="rb-follow"' + (follow ? ' checked' : '') + '> Seguirme</label>' +
            '<button id="rb-pause">⏸ Pausa</button></div>';
        h += '<div class="rb-types" id="rb-types">';
        cfg.types.forEach(function (t) {
            h += '<div class="rb-type' + (recType === t.key ? ' on' : '') + '" data-t="' + t.key + '"><div class="tb-ico" style="background:' + t.color + '">' + (ABBR[t.key] || '?') +
                '</div>' + esc(t.label.split(/[ (\/]/)[0]) + '</div>';
        });
        h += '</div><div class="rb-act"><span class="num"><span id="rb-tlabel"></span><br>№ <b id="rb-next"></b> <button id="rb-num" class="ed-chip" style="padding:2px 7px;font-size:11px">⚙</button></span>' +
            '<button class="ed-btn green place" id="rb-place">📍 Colocar aquí</button><button class="ed-btn ghost" id="rb-undo" title="Quitar el último">↶</button></div>';
        var r = $('recbar');
        r.innerHTML = h;
        r.className = 'open';
        function label() { $('rb-tlabel').textContent = typeOf(recType).label; }
        label();
        r.querySelectorAll('.rb-type').forEach(function (b) {
            b.onclick = function () {
                recType = b.getAttribute('data-t'); store('ed-rec-type', recType);
                r.querySelectorAll('.rb-type').forEach(function (x) { x.classList.toggle('on', x === b); });
                label(); recStat();
            };
        });
        var on = r.querySelector('.rb-type.on');
        if (on) { on.scrollIntoView({ inline: 'center', block: 'nearest' }); }
        $('rb-follow').onchange = function () { follow = this.checked; };
        $('rb-num').onclick = function () { numberingForm(recType, recStat); };
        $('rb-place').onclick = recPlace;
        $('rb-undo').onclick = function () {
            var it = rec.items[rec.items.length - 1];
            if (!it || !confirm('¿Quitar ' + (it.code || typeOf(it.type).label) + '?')) { return; }
            rec.items.pop();
            if (it.code) { var c = numConf(it.type); c.next = Number(c.next) - (Number(c.step) || 1); store('ed-num', numbering); }
            saveRec(); recDraw(); recStat();
        };
        $('rb-pause').onclick = function () { if (rec.on) { recPause(); } else { recResume(); } };
        place();
        map.invalidateSize();
        recStat();
    }
    function recResume() {
        rec.on = true;
        rec.started = rec.started || Date.now();
        rec.resumedAt = Date.now();
        if ($('rb-pause')) { $('rb-pause').textContent = '⏸ Pausa'; $('rb-place').disabled = false; }
        recDraw();
        startGps();
        clearInterval(tickTimer);
        tickTimer = setInterval(recStat, 1000);
        recStat();
    }
    function recPause() {
        rec.elapsed = elapsed();
        rec.on = false;
        rec.resumedAt = null;
        stopGps();
        clearInterval(tickTimer);
        saveRec();
        if ($('rb-pause')) { $('rb-pause').textContent = '▶ Seguir'; }
        recStat();
    }
    function recPlace() {
        var b = $('rb-place');
        function put(g) {
            var code = useCode(recType);
            rec.items.push({ type: recType, code: code, lat: g.lat, lng: g.lng, acc: g.acc, t: Date.now() });
            saveRec(); recDraw(); recStat();
            toast((code ? esc(code) : esc(typeOf(recType).label)) + ' colocado' + (g.acc ? ' (±' + g.acc + ' m)' : '') + '.', false, 1800);
        }
        if (fix && Date.now() - fix.t < 10000) { put(fix); return; }
        b.disabled = true; b.textContent = 'Buscando GPS…';
        getGps(function (g, err) {
            b.disabled = false; b.textContent = '📍 Colocar aquí';
            if (!g) { toast(esc(err), true, 8000); return; }
            onFix(g); put(fix);
        });
    }
    function recStop() {
        if (rec.on) { recPause(); }
        closeExport();
        var c = fiberConf();
        var h = '<div class="ed-h"><b>Grabación detenida</b><button class="x" id="s-x" title="Seguir grabando">×</button></div>';
        h += '<p class="ed-stat">' + rec.items.length + ' elemento(s) · recorrido de ' + Math.round(lengthOf(rec.track)) + ' m · ' + clock(elapsed()) + '</p>';
        if (rec.saved) { h += '<p class="ed-note">✔ Ya se guardó en el portal. Puede exportarla o terminar.</p>'; }
        if (!rec.saved) {
            h += '<label class="ed-sw"><input type="checkbox" id="s-elems"' + (rec.items.length ? ' checked' : ' disabled') + '> Guardar los elementos en el portal</label>';
            h += '<label class="ed-sw"><input type="checkbox" id="s-fiber"> Guardar también una fibra</label><div id="s-fbox" style="display:none">';
            h += '<div class="ed-f"><div><label>Ruta de la fibra</label><select id="s-route"><option value="items">Por los elementos colocados</option><option value="track">Por el recorrido GPS</option></select></div>';
            h += '<div><label>Tipo de cable</label><select id="s-ctype">' + opts(cfg.cableTypes, c.type || 'adss') + '</select></div>';
            h += '<div><label>Hilos</label><select id="s-cfib">' + cfg.fiberCounts.map(function (n) { return '<option' + (Number(c.fibers || 12) === n ? ' selected' : '') + '>' + n + '</option>'; }).join('') + '</select></div>';
            h += '<div><label>Código</label><input id="s-ccode" maxlength="80" style="text-transform:uppercase" value="' + esc(peekCode('cable') || '') + '"></div></div>';
            h += '<p class="ed-note">La fibra se engancha a los postes a menos de ' + (Number(c.snapM) || 5) + ' m.</p></div>';
            h += '<div class="ed-row"><button class="ed-btn green" id="s-save">Guardar en el portal</button></div>';
        }
        h += '<p class="ed-note">Exportar el recorrido (elementos y ruta GPS):</p><div class="ed-row"><button class="ed-btn ghost" data-x="kmz">KMZ</button>' +
            '<button class="ed-btn ghost" data-x="kml">KML</button><button class="ed-btn ghost" data-x="csv">CSV</button><button class="ed-btn ghost" data-x="pdf">PDF</button></div>';
        h += '<div class="ed-row"><button class="ed-btn ghost" id="s-more">⏺ Seguir grabando</button><button class="ed-btn red" id="s-end">' + (rec.saved ? 'Terminar' : 'Descartar') + '</button></div>';
        sheet(h);
        $('sheet').querySelectorAll('[data-x]').forEach(function (b) { b.onclick = function () { exportRec(b.getAttribute('data-x')); }; });
        $('s-x').onclick = $('s-more').onclick = function () { closeSheet(); if (rec.saved) { rec = { on: false, items: [], track: [] }; saveRec(); recDraw(); } recResume(); };
        $('s-end').onclick = function () {
            if (!rec.saved && rec.items.length && !confirm('¿Descartar la grabación sin guardarla?')) { return; }
            recClose();
        };
        if (rec.saved) { return; }
        $('s-fiber').onchange = function () { $('s-fbox').style.display = this.checked ? 'block' : 'none'; };
        $('s-save').onclick = function () {
            var items = [];
            if ($('s-elems').checked) {
                rec.items.forEach(function (it) {
                    var o = { type: it.type, code: it.code, latitude: it.lat, longitude: it.lng, accuracy: it.acc, captured_with: 'gps', status: 'active', project_id: project() };
                    if (it.type === 'nap') { o.mounting = 'poste'; }
                    items.push(o);
                });
            }
            var cableCode = null;
            if ($('s-fiber').checked) {
                var pts = val('s-route') === 'track' ? simplify(rec.track.map(function (p) { return [p[0], p[1]]; }), 2)
                    : rec.items.map(function (it) { return [it.lat, it.lng]; });
                if (pts.length < 2) { toast('Para la fibra hacen falta al menos dos puntos.', true); return; }
                cableCode = val('s-ccode').toUpperCase() || null;
                items.push({ type: 'cable', code: cableCode, points: pts, snap: true, snap_m: Number(c.snapM) || 5, create_poles: false, cable_type: val('s-ctype'),
                    fiber_count: Number(val('s-cfib')), captured_with: 'gps', status: 'active', project_id: project() });
            }
            if (!items.length) { toast('Marque qué desea guardar.', true); return; }
            var b = this; b.disabled = true; b.textContent = 'Guardando…';
            req('POST', cfg.batch, { items: items }).then(function (j) {
                (j.elements || []).forEach(addToMap);
                if (cableCode && cableCode === peekCode('cable')) { useCode('cable'); }
                rec.saved = true; saveRec(); recDraw();
                toast(esc(j.message));
                recStop();
            }).catch(function (er) { b.disabled = false; b.textContent = 'Guardar en el portal'; toast(esc(er.message), true, 9000); });
        };
    }
    function recClose() {
        stopGps(); clearInterval(tickTimer);
        rec = { on: false, items: [], track: [] }; saveRec();
        fix = null; meMarker = null; meCircle = null; trackLine = null;
        recOpen = false;
        recLayer.clearLayers();
        closeSheet();
        $('recbar').className = ''; $('recbar').innerHTML = '';
        $('tb').style.display = '';
        map.invalidateSize();
        renderToolbox();
        recStat();
    }
    /** Douglas-Peucker sencillo (metros aproximados) para que la fibra no lleve cientos de puntos del GPS. */
    function simplify(pts, tol) {
        if (pts.length < 3) { return pts; }
        var lat0 = pts[0][0] * Math.PI / 180, kx = 111320 * Math.cos(lat0), ky = 110540;
        function segD(p, a, b) {
            var x = (p[1] - a[1]) * kx, y = (p[0] - a[0]) * ky, dx = (b[1] - a[1]) * kx, dy = (b[0] - a[0]) * ky, l = dx * dx + dy * dy;
            var t = l ? Math.max(0, Math.min(1, (x * dx + y * dy) / l)) : 0;
            return Math.sqrt(Math.pow(x - t * dx, 2) + Math.pow(y - t * dy, 2));
        }
        function rec2(a, b, out) {
            var maxD = 0, idx = -1;
            for (var i = a + 1; i < b; i++) { var d = segD(pts[i], pts[a], pts[b]); if (d > maxD) { maxD = d; idx = i; } }
            if (maxD > tol && idx > 0) { rec2(a, idx, out); out.push(pts[idx]); rec2(idx, b, out); }
        }
        var out = [pts[0]];
        rec2(0, pts.length - 1, out);
        out.push(pts[pts.length - 1]);
        return out;
    }

    /* ================= exportar: KMZ, KML, CSV, PDF (botón de arriba y al detener) ================= */
    function stamp(t) { var d = new Date(t || Date.now()); function p(n) { return ('0' + n).slice(-2); } return p(d.getDate()) + '/' + p(d.getMonth() + 1) + '/' + d.getFullYear() + ' ' + p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds()); }
    /** Lo que se exporta, en un formato común: puntos y líneas con lat/lng. */
    function recDoc() {
        return {
            title: 'Recorrido GPS', name: 'recorrido-' + FtthExport.stamp(new Date(rec.started || Date.now())),
            points: rec.items.map(function (it) {
                return { name: it.code || typeOf(it.type).label, type: it.type, label: typeOf(it.type).label, lat: it.lat, lng: it.lng, acc: it.acc, t: it.t, color: colorOf(it.type) };
            }),
            lines: rec.track.length > 1 ? [{ name: 'Recorrido GPS', coords: rec.track.map(function (p) { return [p[0], p[1]]; }), color: '#ff1744', m: Math.round(lengthOf(rec.track)) }] : [],
            info: [['Fecha', stamp(rec.started)], ['Duración', clock(elapsed())], ['Distancia', Math.round(lengthOf(rec.track)) + ' m'], ['Elementos', String(rec.items.length)]]
        };
    }
    function netDoc() {
        var b = map.getBounds(), pts = [], lines = [];
        Object.keys(elems).forEach(function (id) {
            var e = elems[id];
            if (e.g === 'Point' && b.contains(e.c)) {
                pts.push({ name: e.cd || e.n || typeOf(e.t).label, type: e.t, label: typeOf(e.t).label, lat: e.c[0], lng: e.c[1], acc: null, t: null, color: colorOf(e.t) });
            } else if (e.g === 'LineString' && e.c.some(function (c) { return b.contains(c); })) {
                lines.push({ name: e.n || 'Fibra', coords: e.c, color: e.k || colorOf('cable'), m: e.m });
            }
        });
        return { title: 'Red FTTH (vista del mapa)', name: 'red-ftth-' + FtthExport.stamp(), points: pts, lines: lines,
            info: [['Fecha', stamp()], ['Elementos', String(pts.length)], ['Fibras', lines.length + ' (' + Math.round(lines.reduce(function (s, l) { return s + (l.m || lengthOf(l.coords)); }, 0)) + ' m)']] };
    }
    function exportDoc(d, kind) {
        var kdoc = { name: d.title, points: d.points.map(function (p) {
            return { name: p.name, desc: p.label + (p.acc ? ' · GPS ±' + p.acc + ' m' : '') + (p.t ? ' · ' + stamp(p.t) : ''), lat: p.lat, lng: p.lng, color: p.color,
                folder: p.label, data: { tipo: p.type, precision_m: p.acc } };
        }), lines: d.lines.map(function (l) { return { name: l.name, desc: (l.m || Math.round(lengthOf(l.coords))) + ' m', coords: l.coords, color: l.color, width: 3 }; }) };
        var bytes;
        if (kind === 'kml') { bytes = FtthExport.kml(kdoc); }
        if (kind === 'kmz') { bytes = FtthExport.kmz(kdoc); }
        if (kind === 'csv') {
            var rows = [['codigo', 'tipo', 'latitud', 'longitud', 'precision_m', 'fecha']];
            d.points.forEach(function (p) { rows.push([p.name, p.label, p.lat.toFixed(7), p.lng.toFixed(7), p.acc === null || p.acc === undefined ? '' : p.acc, p.t ? stamp(p.t) : '']); });
            bytes = FtthExport.csv(rows);
        }
        if (kind === 'pdf') {
            var pdf = FtthExport.pdf({ footer: 'Kamsys Network · Portal KN · ' + d.title });
            pdf.rect(0, 0, pdf.W, 64, { fill: '#0b2545' });
            pdf.text(pdf.M, 18, d.title, { size: 18, bold: true, color: '#ffffff' });
            pdf.text(pdf.M, 42, 'Kamsys Network · Documentación de la red FTTH', { size: 9, color: '#9ecbff' });
            var y = 78;
            d.info.forEach(function (r, i) {
                var x = pdf.M + (i % 4) * 130;
                pdf.text(x, y, r[0], { size: 7.5, color: '#6b7280' });
                pdf.text(x, y + 10, r[1], { size: 11, bold: true });
            });
            FtthExport.sketch(pdf, { x: pdf.M, y: 112, w: pdf.W - 2 * pdf.M, h: 330 }, d.lines, d.points);
            pdf.y = 456;
            pdf.text(pdf.M, pdf.y, 'Elementos', { size: 12, bold: true, color: '#0b2545' });
            pdf.y += 18;
            pdf.table([{ t: '#', w: 26, align: 'right' }, { t: 'Código', w: 100 }, { t: 'Tipo', w: 120 }, { t: 'Latitud', w: 72, align: 'right' }, { t: 'Longitud', w: 72, align: 'right' },
                { t: '± m', w: 34, align: 'right' }, { t: 'Fecha', w: 99 }],
            d.points.map(function (p, i) { return [String(i + 1), p.name, p.label, p.lat.toFixed(6), p.lng.toFixed(6), p.acc === null || p.acc === undefined ? '' : String(p.acc), p.t ? stamp(p.t) : '']; }));
            bytes = pdf.bytes();
        }
        var err = FtthExport.download(d.name + '.' + kind, FtthExport.MIME[kind], bytes);
        toast(err ? esc(err) : (kind.toUpperCase() + ' listo: ' + esc(d.name) + '.' + kind), !!err, err ? 8000 : 3000);
    }
    function exportRec(kind) {
        if (!rec.items.length && rec.track.length < 2) { toast('No hay nada que exportar.', true); return; }
        exportDoc(recDoc(), kind);
    }
    function closeExport() { $('exp-menu').className = ''; }
    $('ed-exp-btn').onclick = function (ev) {
        ev.stopPropagation();
        var m = $('exp-menu');
        if (m.className === 'open') { closeExport(); return; }
        var hasRec = rec.items.length > 0 || rec.track.length > 1;
        var h = '<p>¿Qué desea exportar?</p>';
        h += '<label><input type="radio" name="exp-what" value="rec"' + (hasRec ? ' checked' : ' disabled') + '> Recorrido GPS' + (hasRec ? ' (' + rec.items.length + ' elem.)' : ' (no hay)') + '</label>';
        h += '<label><input type="radio" name="exp-what" value="net"' + (hasRec ? '' : ' checked') + '> La red que se ve en el mapa</label>';
        h += '<div class="exp-grid"><button data-x="kmz">KMZ<small>Google Earth</small></button><button data-x="kml">KML<small>Google Earth / QGIS</small></button>' +
            '<button data-x="csv">CSV<small>Excel</small></button><button data-x="pdf">PDF<small>Para imprimir</small></button></div>';
        m.innerHTML = h;
        m.style.top = ($('ed-top').offsetHeight + 4) + 'px';
        m.className = 'open';
        m.querySelectorAll('[data-x]').forEach(function (b) {
            b.onclick = function () {
                var what = (m.querySelector('input[name=exp-what]:checked') || {}).value;
                closeExport();
                if (what === 'rec') { exportRec(b.getAttribute('data-x')); return; }
                var d = netDoc();
                if (!d.points.length && !d.lines.length) { toast('No hay elementos en esta parte del mapa: acerque o mueva el mapa.', true); return; }
                exportDoc(d, b.getAttribute('data-x'));
            };
        });
    };
    document.addEventListener('click', function (ev) { var m = $('exp-menu'); if (m.className === 'open' && !m.contains(ev.target)) { closeExport(); } });

    // para las pruebas automáticas
    window.__ftthEditor = { map: map, rec: function () { return rec; }, simplify: simplify, recDoc: recDoc, netDoc: netDoc };

    /* ---------------- inicio ---------------- */
    renderToolbox();
    recStat();
    loadNet().catch(function () { toast('No se pudo cargar la red. Revise la conexión.', true); }).then(function () {
        var saved = store('ed-rec');
        if (saved && !saved.saved && saved.items && saved.items.length) {
            var t = toast('Hay una grabación sin guardar (' + saved.items.length + ' elementos). <button data-a="open">Abrirla</button>', false, 12000);
            t.querySelector('[data-a=open]').onclick = function () { t.style.display = 'none'; $('ed-rec-btn').onclick(); };
        }
    });
})();
