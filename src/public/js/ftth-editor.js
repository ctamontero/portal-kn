/* Portal KN 2.25 · Registrar en la red (web y app Kamsys Agents).
 * Unidad (NAP, mufa, poste…): elegir el icono → GPS o tocar el mapa → datos → guardar (y foto).
 * Fibra: tipo y hilos → tocar el mapa (se engancha a los postes cercanos) o «Punto GPS» → terminar → guardar. */
(function () {
    'use strict';
    var cfg = JSON.parse(document.getElementById('ed-config').textContent);
    var panel = document.getElementById('ed-panel');
    var projectSel = document.getElementById('ed-project');
    var ABBR = { central: 'CE', olt: 'OLT', odf: 'ODF', nap: 'NAP', distribucion: 'CD', mufa: 'M', splitter: 'SP', poste: 'P', reserva: 'R',
        registro: 'RG', cliente: 'C', otro: '?' };

    try { projectSel.value = localStorage.getItem('ed-project') || ''; } catch (e) { /* nada */ }
    projectSel.addEventListener('change', function () { try { localStorage.setItem('ed-project', projectSel.value); } catch (e) { /* nada */ } });

    /* ---------------- mapa ---------------- */
    var tileOpts = { maxZoom: 21, maxNativeZoom: 19, referrerPolicy: 'strict-origin-when-cross-origin' };
    var streets = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}', L.extend({ attribution: '© Esri' }, tileOpts));
    var sat = L.layerGroup([
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', L.extend({ attribution: '© Esri' }, tileOpts)),
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}', tileOpts)
    ]);
    var map = L.map('ed-map', { center: cfg.center, zoom: cfg.zoom, layers: [sat], zoomControl: true });
    L.control.layers({ 'Satélite': sat, 'Calles': streets }, null, { position: 'topright' }).addTo(map);
    L.control.scale({ imperial: false }).addTo(map);
    var netLayer = L.featureGroup().addTo(map);
    var draft = L.featureGroup().addTo(map);
    var poles = [];   // {id, lat, lng}

    function esc(s) {
        return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function colorOf(t) { return cfg.colors[t] || '#5d4037'; }
    function pinIcon(t) {
        if (t === 'poste') { return L.divIcon({ className: '', html: '<div class="ed-pole"></div>', iconSize: [12, 12], iconAnchor: [6, 6] }); }
        return L.divIcon({ className: '', html: '<div class="ed-pin" style="background:' + colorOf(t) + '">' + (ABBR[t] || '?') + '</div>',
            iconSize: [30, 30], iconAnchor: [15, 15] });
    }
    function addToMap(e) {
        var layer;
        if (e.g === 'Point') {
            layer = L.marker(e.c, { icon: pinIcon(e.t) });
            if (e.t === 'poste') { poles.push({ id: e.id, lat: e.c[0], lng: e.c[1] }); }
        } else if (e.g === 'LineString') {
            layer = L.polyline(e.c, { color: e.k || colorOf(e.t), weight: 4, opacity: 0.85 });
        } else if (e.g === 'Polygon') {
            layer = L.polygon(e.c, { color: e.k || colorOf(e.t), weight: 1, fillOpacity: 0.08 });
        }
        if (layer) {
            var html = '<b>' + esc(e.n) + '</b>' + (cfg.canView ? '<br><a href="' + cfg.show.replace(/\/0$/, '/' + e.id) + '">Ver ficha</a>' : '');
            // tocar un elemento mientras se marca: la ruta pasa por ese poste / la caja se pone ahí; si no, se ve su nombre
            layer.on('click', function (ev) {
                if (state.pick && e.g === 'Point') { state.pick(e.c[0], e.c[1]); return; }
                if (state.pick) { state.pick(ev.latlng.lat, ev.latlng.lng); return; }
                L.popup().setLatLng(ev.latlng).setContent(html).openOn(map);
            });
            netLayer.addLayer(layer);
        }
    }
    fetch(cfg.data, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then(function (r) { return r.json(); })
        .then(function (d) { (d.elements || []).forEach(addToMap); start(); })
        .catch(function () { start(); });

    /* ---------------- GPS (nativo en la app, o el del navegador) ---------------- */
    var gpsSeq = 0;
    var gpsWait = {};
    window.kamsysGpsResult = function (id, lat, lng, acc, err) {
        var cb = gpsWait[id];
        delete gpsWait[id];
        if (cb) { cb(err ? null : { lat: lat, lng: lng, acc: acc }, err); }
    };
    function getGps(cb) {
        if (window.KamsysAgent && window.KamsysAgent.requestGps) {
            var id = String(++gpsSeq);
            gpsWait[id] = cb;
            window.KamsysAgent.requestGps(id);
            return;
        }
        if (!navigator.geolocation) { cb(null, 'Este navegador no da la ubicación: toque el mapa.'); return; }
        navigator.geolocation.getCurrentPosition(function (p) {
            cb({ lat: p.coords.latitude, lng: p.coords.longitude, acc: Math.round(p.coords.accuracy) });
        }, function (e) {
            cb(null, e.code === 1 ? 'Sin permiso de ubicación: tóquelo en el mapa.' : 'El GPS no respondió: intente de nuevo o toque el mapa.');
        }, { enableHighAccuracy: true, timeout: 20000, maximumAge: 0 });
    }

    /* ---------------- utilidades ---------------- */
    function dist(a, b) {
        var R = 6371000, toR = Math.PI / 180;
        var dLat = (b[0] - a[0]) * toR, dLng = (b[1] - a[1]) * toR;
        var h = Math.sin(dLat / 2) * Math.sin(dLat / 2) + Math.cos(a[0] * toR) * Math.cos(b[0] * toR) * Math.sin(dLng / 2) * Math.sin(dLng / 2);
        return 2 * R * Math.asin(Math.min(1, Math.sqrt(h)));
    }
    function nearestPole(lat, lng) {
        var best = null, bestD = cfg.snap;
        poles.forEach(function (p) {
            var d = dist([lat, lng], [p.lat, p.lng]);
            if (d <= bestD) { best = p; bestD = d; }
        });
        return best;
    }
    function post(url, body) {
        return fetch(url, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': cfg.csrf },
            body: JSON.stringify(body)
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (j) {
                if (!r.ok) {
                    var msg = j.message || 'No se pudo guardar.';
                    if (j.errors) { msg = Object.keys(j.errors).map(function (k) { return j.errors[k][0]; }).join(' '); }
                    throw new Error(r.status === 419 ? 'La sesión venció: vuelva a entrar.' : msg);
                }
                return j;
            });
        });
    }
    function uploadPhoto(id, file, pos) {
        var fd = new FormData();
        fd.append('photo', file);
        if (pos) { fd.append('latitude', pos[0]); fd.append('longitude', pos[1]); }
        return fetch(cfg.photo.replace(/\/0\/fotos$/, '/' + id + '/fotos'), {
            method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': cfg.csrf }, body: fd
        }).then(function (r) { if (!r.ok) { throw new Error('La foto no se pudo subir (máx. 15 MB).'); } });
    }
    function val(id) { var el = document.getElementById(id); return el ? el.value.trim() : ''; }
    function num(id) { var v = val(id); return v === '' ? null : Number(v); }
    function typeOf(key) { for (var i = 0; i < cfg.types.length; i++) { if (cfg.types[i].key === key) { return cfg.types[i]; } } return null; }
    function opts(obj, sel) {
        return Object.keys(obj).map(function (k) { return '<option value="' + k + '"' + (k === sel ? ' selected' : '') + '>' + esc(obj[k]) + '</option>'; }).join('');
    }
    var flash = null;
    function flashHtml() {
        if (!flash) { return ''; }
        var h = '<div class="' + (flash.ok ? 'ed-ok' : 'ed-err') + '">' + esc(flash.text) + (flash.url && cfg.canView ? ' · <a href="' + flash.url + '">ver ficha</a>' : '') + '</div>';
        flash = null;
        return h;
    }

    /* ---------------- pasos ---------------- */
    var state = {};
    function reset() {
        draft.clearLayers();
        map.off('click');
        state = {};
    }

    function start() {
        reset();
        var h = flashHtml() + '<div class="ed-h"><b>¿Qué va a registrar?</b>' + (cfg.canView ? '<a class="ed-note" href="' + cfg.docs + '">Documentación</a>' : '') + '</div>';
        h += '<button class="ed-btn red" id="ed-cable" style="width:100%;margin-bottom:10px">〰 Fibra (cable y su ruta)</button><div class="ed-grid">';
        cfg.types.forEach(function (t) {
            h += '<button class="ed-type" data-t="' + t.key + '"><span class="ed-ico" style="background:' + t.color + '">' + (ABBR[t.key] || '?') + '</span><br>' + esc(t.label) + '</button>';
        });
        panel.innerHTML = h + '</div>';
        document.getElementById('ed-cable').onclick = cableSetup;
        panel.querySelectorAll('.ed-type').forEach(function (b) { b.onclick = function () { unit(b.getAttribute('data-t')); }; });
    }

    /* ---------- unidad: icono → ubicación → datos ---------- */
    function unit(key) {
        reset();
        var t = typeOf(key);
        state = { type: key, pos: null, acc: null, how: null };
        var marker = null;
        function place(lat, lng, acc, how) {
            state.pos = [lat, lng]; state.acc = acc; state.how = how;
            if (!marker) {
                marker = L.marker([lat, lng], { icon: pinIcon(key), draggable: true }).addTo(draft);
                marker.on('dragend', function () { var p = marker.getLatLng(); state.pos = [p.lat, p.lng]; state.how = 'mapa'; state.acc = null; where(); });
            } else { marker.setLatLng([lat, lng]); }
            map.setView([lat, lng], Math.max(map.getZoom(), 18));
            where();
        }
        function where() {
            var w = document.getElementById('ed-where');
            if (!w) { return; }
            w.innerHTML = state.pos
                ? '📍 ' + state.pos[0].toFixed(6) + ', ' + state.pos[1].toFixed(6) + (state.acc ? ' · GPS ±' + state.acc + ' m' : ' · marcado en el mapa') + ' <span class="ed-note">(puede arrastrar el icono)</span>'
                : 'Toque el mapa donde está, o use el GPS.';
            document.getElementById('ed-save').disabled = !state.pos;
        }
        state.pick = function (lat, lng) { place(lat, lng, null, 'mapa'); };
        map.on('click', function (ev) { state.pick(ev.latlng.lat, ev.latlng.lng); });
        var h = '<div class="ed-h"><span class="ed-ico" style="background:' + t.color + '">' + (ABBR[key] || '?') + '</span><b>' + esc(t.label) + '</b>' +
            '<button class="ed-btn ghost" id="ed-back">Cambiar</button></div>';
        h += '<div class="ed-row"><button class="ed-btn" id="ed-gps">📍 Usar mi GPS</button></div><p class="ed-stat" id="ed-where"></p>';
        h += '<div class="ed-f">';
        h += '<div><label>Código</label><input id="f-code" maxlength="80" placeholder="' + (ABBR[key] || '') + '-001" style="text-transform:uppercase"></div>';
        h += '<div><label>Nombre / referencia</label><input id="f-name" maxlength="190"></div>';
        h += '<div><label>Estado</label><select id="f-status">' + opts(cfg.statuses, 'active') + '</select></div>';
        h += '<div><label>Montaje</label><select id="f-mounting"><option value="">—</option>' + opts(cfg.mountings, key === 'poste' || key === 'nap' ? 'poste' : '') + '</select></div>';
        if (t.ports) {
            h += '<div><label>Puertos</label><input id="f-ports" type="number" min="1" max="256" value="' + (key === 'nap' ? 16 : '') + '"></div>';
            h += '<div><label>Splitter</label><input id="f-splitter" maxlength="40" placeholder="1x16"></div>';
        }
        if (key === 'mufa' || key === 'distribucion' || key === 'odf') {
            h += '<div><label>Capacidad de empalmes</label><input id="f-splices" type="number" min="0" max="1000" placeholder="' + (key === 'mufa' ? '48' : '') + '"></div>';
        }
        if (key === 'reserva') {
            h += '<div><label>Metros de reserva</label><input id="f-slack" type="number" min="0" max="5000" placeholder="30"></div>';
        }
        h += '<div><label>Marca</label><input id="f-brand" maxlength="80"></div><div><label>Modelo</label><input id="f-model" maxlength="80"></div>';
        h += '<div class="full"><label>Notas</label><textarea id="f-notes" rows="2" maxlength="5000"></textarea></div>';
        h += '<div class="full"><label>Foto (opcional)</label><input id="f-photo" type="file" accept="image/*" capture="environment"></div>';
        h += '</div><div class="ed-row"><button class="ed-btn" id="ed-save" disabled>Guardar</button></div>';
        panel.innerHTML = h;
        where();
        document.getElementById('ed-back').onclick = start;
        document.getElementById('ed-gps').onclick = function () {
            var b = this; b.disabled = true; b.textContent = 'Buscando GPS…';
            getGps(function (g, err) {
                b.disabled = false; b.textContent = '📍 Usar mi GPS';
                if (!g) { alert(err); return; }
                place(g.lat, g.lng, g.acc, 'gps');
            });
        };
        document.getElementById('ed-save').onclick = function () {
            var b = this; b.disabled = true; b.textContent = 'Guardando…';
            var body = { type: key, project_id: projectSel.value || null, latitude: state.pos[0], longitude: state.pos[1], accuracy: state.acc, captured_with: state.how,
                code: val('f-code'), name: val('f-name'), status: val('f-status'), mounting: val('f-mounting') || null, brand: val('f-brand'), model: val('f-model'),
                notes: val('f-notes'), total_ports: num('f-ports'), splitter: val('f-splitter'), splice_capacity: num('f-splices'), slack_m: num('f-slack') };
            var photo = document.getElementById('f-photo').files[0];
            post(cfg.register, body).then(function (j) {
                addToMap(j.element);
                return (photo ? uploadPhoto(j.id, photo, state.pos) : Promise.resolve()).then(function () {
                    flash = { ok: true, text: j.message + (photo ? ' Foto subida.' : ''), url: j.url };
                    unitAgain(key);
                }, function (e) { flash = { ok: false, text: j.message + ' ' + e.message, url: j.url }; unitAgain(key); });
            }).catch(function (e) { b.disabled = false; b.textContent = 'Guardar'; alert(e.message); });
        };
    }
    function unitAgain(key) {
        // para marcar varias del mismo tipo seguidas
        start();
        var again = document.createElement('button');
        again.className = 'ed-btn ghost';
        again.style.width = '100%';
        again.style.marginBottom = '8px';
        again.textContent = '+ Otro(a) ' + typeOf(key).label;
        again.onclick = function () { unit(key); };
        panel.insertBefore(again, panel.children[1] || null);
    }

    /* ---------- fibra: tipo y hilos → ruta → datos ---------- */
    function cableSetup() {
        reset();
        var last = {};
        try { last = JSON.parse(localStorage.getItem('ed-cable') || '{}'); } catch (e) { /* nada */ }
        var h = '<div class="ed-h"><span class="ed-ico" style="background:' + colorOf('cable') + '">〰</span><b>Fibra</b><button class="ed-btn ghost" id="ed-back">Cambiar</button></div>';
        h += '<div class="ed-f"><div class="full"><label>Tipo de cable</label><select id="c-type">' + opts(cfg.cableTypes, last.type || 'adss') + '</select></div></div>';
        h += '<p class="ed-note">Hilos</p><div class="ed-chips" id="c-fibers">';
        cfg.fiberCounts.forEach(function (n) { h += '<button class="ed-chip' + (Number(last.fibers || 12) === n ? ' on' : '') + '" data-n="' + n + '">' + n + '</button>'; });
        h += '</div><div class="ed-f" style="margin-top:8px"><div><label>Otro (hilos)</label><input id="c-other" type="number" min="1" max="864"></div>';
        h += '<div><label>Nivel de la red</label><select id="c-level"><option value="">—</option>' + opts(cfg.levels, last.level || '') + '</select></div></div>';
        h += '<label class="ed-sw"><input type="checkbox" id="c-snap" ' + (last.snap === false ? '' : 'checked') + '> Enganchar la ruta a los postes cercanos (a ' + cfg.snap + ' m)</label>';
        h += '<label class="ed-sw"><input type="checkbox" id="c-poles" ' + (last.poles ? 'checked' : '') + '> Crear un poste en cada punto que no tenga</label>';
        h += '<div class="ed-row"><button class="ed-btn red" id="c-go">Marcar la ruta</button></div>';
        panel.innerHTML = h;
        document.getElementById('ed-back').onclick = start;
        panel.querySelectorAll('#c-fibers .ed-chip').forEach(function (c) {
            c.onclick = function () { panel.querySelectorAll('#c-fibers .ed-chip').forEach(function (x) { x.classList.remove('on'); }); c.classList.add('on'); document.getElementById('c-other').value = ''; };
        });
        document.getElementById('c-go').onclick = function () {
            var on = panel.querySelector('#c-fibers .ed-chip.on');
            var fibers = num('c-other') || (on ? Number(on.getAttribute('data-n')) : 0);
            if (!fibers) { alert('Elija cuántos hilos tiene la fibra.'); return; }
            var conf = { type: val('c-type'), fibers: fibers, level: val('c-level'), snap: document.getElementById('c-snap').checked, poles: document.getElementById('c-poles').checked };
            try { localStorage.setItem('ed-cable', JSON.stringify(conf)); } catch (e) { /* nada */ }
            route(conf);
        };
    }

    function route(conf, initPts, initSnapped) {
        reset();
        state = { conf: conf, pts: initPts || [], snapped: initSnapped || [] };
        var line = L.polyline([], { color: colorOf('cable'), weight: 5, dashArray: '8 6' }).addTo(draft);
        function redraw() {
            line.setLatLngs(state.pts);
            draft.eachLayer(function (l) { if (l !== line) { draft.removeLayer(l); } });
            state.pts.forEach(function (p, i) {
                L.marker(p, { icon: L.divIcon({ className: '', html: '<div class="ed-vtx' + (state.snapped[i] ? ' snap' : '') + '"></div>', iconSize: [14, 14], iconAnchor: [7, 7] }),
                    interactive: false }).addTo(draft);
            });
            var m = 0;
            for (var i = 1; i < state.pts.length; i++) { m += dist(state.pts[i - 1], state.pts[i]); }
            var snaps = state.snapped.filter(Boolean).length;
            document.getElementById('r-stat').textContent = state.pts.length + ' punto(s) · ' + Math.round(m) + ' m' + (conf.snap ? ' · ' + snaps + ' en postes' : '');
            document.getElementById('r-end').disabled = state.pts.length < 2;
            document.getElementById('r-undo').disabled = !state.pts.length;
        }
        function add(lat, lng) {
            var pole = conf.snap ? nearestPole(lat, lng) : null;
            state.pts.push(pole ? [pole.lat, pole.lng] : [lat, lng]);
            state.snapped.push(!!pole);
            redraw();
        }
        state.pick = add;
        map.on('click', function (ev) { add(ev.latlng.lat, ev.latlng.lng); });
        var h = '<div class="ed-h"><span class="ed-ico" style="background:' + colorOf('cable') + '">〰</span><b>' + conf.fibers + ' hilos · ' + esc(cfg.cableTypes[conf.type] || '') + '</b></div>';
        h += '<p class="ed-note">Toque el mapa en cada poste o cambio de dirección, desde el inicio hasta el final. ' + (conf.snap ? 'Cerca de un poste, el punto se engancha a él (verde).' : '') + '</p>';
        h += '<p class="ed-stat" id="r-stat"></p>';
        h += '<div class="ed-row"><button class="ed-btn" id="r-gps">📍 Punto GPS aquí</button><button class="ed-btn ghost" id="r-undo">↶ Deshacer</button></div>';
        h += '<div class="ed-row"><button class="ed-btn ghost" id="r-cancel">Cancelar</button><button class="ed-btn red" id="r-end">Terminar ruta</button></div>';
        panel.innerHTML = h;
        redraw();
        document.getElementById('r-undo').onclick = function () { state.pts.pop(); state.snapped.pop(); redraw(); };
        document.getElementById('r-cancel').onclick = function () { if (!state.pts.length || confirm('¿Descartar la ruta marcada?')) { start(); } };
        document.getElementById('r-gps').onclick = function () {
            var b = this; b.disabled = true; b.textContent = 'Buscando GPS…';
            getGps(function (g, err) {
                b.disabled = false; b.textContent = '📍 Punto GPS aquí';
                if (!g) { alert(err); return; }
                add(g.lat, g.lng);
                map.setView([g.lat, g.lng], Math.max(map.getZoom(), 18));
            });
        };
        document.getElementById('r-end').onclick = function () { cableForm(conf); };
    }

    function cableForm(conf) {
        map.off('click');
        state.pick = null;
        var m = 0;
        for (var i = 1; i < state.pts.length; i++) { m += dist(state.pts[i - 1], state.pts[i]); }
        var h = '<div class="ed-h"><span class="ed-ico" style="background:' + colorOf('cable') + '">〰</span><b>Fibra de ' + conf.fibers + ' hilos · ' + Math.round(m) + ' m</b></div>';
        h += '<div class="ed-f">';
        h += '<div><label>Código</label><input id="f-code" maxlength="80" placeholder="F-001" style="text-transform:uppercase"></div>';
        h += '<div><label>Nombre / tramo</label><input id="f-name" maxlength="190" placeholder="ODF → Mufa 1"></div>';
        h += '<div><label>Reserva / cocas (m)</label><input id="f-slack" type="number" min="0" max="5000"></div>';
        h += '<div><label>Estado</label><select id="f-status">' + opts(cfg.statuses, 'active') + '</select></div>';
        h += '<div><label>Marca</label><input id="f-brand" maxlength="80"></div><div><label>Modelo</label><input id="f-model" maxlength="80"></div>';
        h += '<div class="full"><label>Notas</label><textarea id="f-notes" rows="2" maxlength="5000"></textarea></div></div>';
        h += '<p class="ed-note">El inicio y el final se unen solos a la caja, ODF o central que esté a menos de 25 m. Los hilos se crean con su código de colores.</p>';
        h += '<div class="ed-row"><button class="ed-btn ghost" id="f-back">Seguir marcando</button><button class="ed-btn red" id="ed-save">Guardar fibra</button></div>';
        panel.innerHTML = h;
        document.getElementById('f-back').onclick = function () { route(conf, state.pts, state.snapped); };
        document.getElementById('ed-save').onclick = function () {
            var b = this; b.disabled = true; b.textContent = 'Guardando…';
            post(cfg.register, { type: 'cable', project_id: projectSel.value || null, points: state.pts, snap: conf.snap, create_poles: conf.poles,
                cable_type: conf.type, fiber_count: conf.fibers, network_level: conf.level || null, code: val('f-code'), name: val('f-name'),
                slack_m: num('f-slack'), status: val('f-status'), brand: val('f-brand'), model: val('f-model'), notes: val('f-notes'), captured_with: 'mapa' })
                .then(function (j) {
                    addToMap(j.element);
                    if (conf.poles) {   // los postes nuevos: se recarga la red para verlos y engancharse a ellos
                        fetch(cfg.data, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then(function (r) { return r.json(); })
                            .then(function (d) { netLayer.clearLayers(); poles = []; (d.elements || []).forEach(addToMap); });
                    }
                    flash = { ok: true, text: j.message + (j.from ? ' Desde ' + j.from : '') + (j.to ? ' hasta ' + j.to : '') + '.', url: j.url };
                    start();
                }).catch(function (e) { b.disabled = false; b.textContent = 'Guardar fibra'; alert(e.message); });
        };
    }
})();
