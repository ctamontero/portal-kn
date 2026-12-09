/* Portal KN 2.10 · Mapa FTTH (Leaflet, servido desde el propio portal). */
(function () {
    'use strict';
    var cfgEl = document.getElementById('ftth-config');
    if (!cfgEl || !window.L) { return; }
    var cfg = JSON.parse(cfgEl.textContent);
    var TYPE_COLORS = {};
    var PORT_COLORS = { ok: '#2e7d32', few: '#f9a825', full: '#c62828', none: '#90a4ae' };
    var STATUS = { active: 'En servicio', planned: 'Proyectado', retired: 'Retirado' };

    // 2.11 · El portal envía «Referrer-Policy: same-origin»; OpenStreetMap exige saber de qué sitio viene la
    // petición, así que las capas piden el mosaico con el origen. Si OSM aún los rechaza, se pasa solo a Esri.
    var tileOpts = { maxZoom: 20, maxNativeZoom: 19, referrerPolicy: 'strict-origin-when-cross-origin', crossOrigin: false };
    var osm = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', L.extend({ attribution: '© OpenStreetMap' }, tileOpts));
    var streets = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}',
        L.extend({ attribution: 'Calles © Esri' }, tileOpts));
    var satellite = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
        L.extend({ attribution: 'Imágenes © Esri' }, tileOpts));
    var labels = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}',
        L.extend({ attribution: '' }, tileOpts));
    var hybrid = L.layerGroup([satellite, labels]);
    var start = streets;
    try { start = ({ osm: osm, sat: hybrid })[localStorage.getItem('ftth-base')] || streets; } catch (e) { /* sin almacenamiento */ }
    var map = L.map('ftth-map', { preferCanvas: true, center: cfg.center, zoom: cfg.zoom, layers: [start] });
    L.control.layers({ 'Calles': streets, 'Satélite': hybrid, 'OpenStreetMap': osm }, null, { position: 'topright' }).addTo(map);
    map.on('baselayerchange', function (ev) {
        try { localStorage.setItem('ftth-base', ev.layer === osm ? 'osm' : (ev.layer === hybrid ? 'sat' : 'streets')); } catch (e) { /* nada */ }
    });
    var osmErrors = 0;
    osm.on('tileerror', function () {
        if (++osmErrors === 4 && map.hasLayer(osm)) { map.removeLayer(osm); streets.addTo(map); }
    });
    L.control.scale({ imperial: false }).addTo(map);

    var layerInfo = {};   // id → {name, color, visible}
    var typeInfo = {};    // key → {label, color}
    var shown = { layers: {}, types: {} };
    var items = [];       // {el, leaflet}
    var byId = {};
    var group = L.featureGroup().addTo(map);

    function esc(s) {
        return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function showUrl(id) { return cfg.show.replace(/\/0$/, '/' + id); }
    function colorOf(e) {
        if (e.k) { return e.k; }
        if (e.l && layerInfo[e.l] && e.g !== 'Point') { return layerInfo[e.l].color; }
        return (typeInfo[e.t] && typeInfo[e.t].color) || '#008dd4';
    }

    function popup(e) {
        var t = typeInfo[e.t] ? typeInfo[e.t].label : e.t;
        var h = '<b>' + esc(e.n) + '</b><br><span class="small">' + esc(t) + (e.s !== 'active' ? ' · ' + esc(STATUS[e.s] || e.s) : '') + '</span>';
        if (e.p) {
            var free = Math.max(0, e.p[1] - e.p[2] - e.p[0]);
            h += '<br>Puertos: ' + e.p[0] + ' ocupados de ' + e.p[1] + (e.p[2] ? ' (' + e.p[2] + ' reserva)' : '') + ' · <b>' + free + ' libres</b>';
        }
        if (e.sp) { h += '<br>Splitter ' + esc(e.sp); }
        if (e.m) { h += '<br>Largo: ' + (e.m >= 1000 ? (e.m / 1000).toFixed(2) + ' km' : e.m + ' m'); }
        h += '<br><a href="' + showUrl(e.id) + '">Ver detalle</a>';
        return h;
    }

    function build(e) {
        var c = colorOf(e);
        var dashed = e.s === 'planned' ? '6 6' : null;
        var lyr;
        if (e.g === 'Point') {
            var fill = e.t === 'nap' ? PORT_COLORS[e.p ? e.p[3] : 'none'] : c;
            lyr = L.circleMarker(e.c, {
                radius: e.t === 'olt' ? 9 : (e.t === 'nap' ? 7 : (e.t === 'poste' ? 4 : 6)),
                color: e.t === 'nap' ? '#0d47a1' : '#fff', weight: e.t === 'nap' ? 2 : 1.5, fillColor: fill,
                fillOpacity: e.s === 'retired' ? 0.35 : 0.95, dashArray: dashed
            });
        } else if (e.g === 'LineString') {
            lyr = L.polyline(e.c, { color: c, weight: 3, opacity: e.s === 'retired' ? 0.4 : 0.9, dashArray: dashed });
        } else {
            lyr = L.polygon(e.c, { color: c, weight: 1.5, fillColor: c, fillOpacity: 0.12, dashArray: dashed });
        }
        lyr.bindPopup(function () { return popup(e); });
        if (e.g === 'Point') { lyr.bindTooltip(esc(e.n), { direction: 'top', offset: [0, -6] }); }
        return lyr;
    }

    function visible(e) {
        return shown.types[e.t] !== false && (!e.l || shown.layers[e.l] !== false);
    }

    function refresh() {
        group.clearLayers();
        // zonas abajo, luego rutas, luego puntos
        ['Polygon', 'LineString', 'Point'].forEach(function (g) {
            items.forEach(function (it) {
                if (it.el.g === g && visible(it.el)) { group.addLayer(it.lyr); }
            });
        });
    }

    function checkbox(container, label, color, checked, onChange) {
        var row = document.createElement('label');
        row.className = 'ftth-row';
        var input = document.createElement('input');
        input.type = 'checkbox';
        input.checked = checked;
        input.addEventListener('change', function () { onChange(input.checked); });
        row.appendChild(input);
        var dot = document.createElement('span');
        dot.className = 'dot';
        dot.style.background = color;
        dot.style.marginLeft = '0';
        row.appendChild(dot);
        row.appendChild(document.createTextNode(label));
        container.appendChild(row);
    }

    function load() {
        fetch(cfg.data, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                data.types.forEach(function (t) { typeInfo[t.key] = t; });
                var lc = document.getElementById('ftth-layers');
                lc.innerHTML = '';
                if (!data.layers.length) { lc.textContent = 'Sin capas (importe un KML/KMZ o agregue elementos).'; }
                data.layers.forEach(function (l) {
                    layerInfo[l.id] = l;
                    shown.layers[l.id] = l.visible;
                    checkbox(lc, l.name, l.color, l.visible, function (on) { shown.layers[l.id] = on; refresh(); });
                });
                var counts = {};
                data.elements.forEach(function (e) { counts[e.t] = (counts[e.t] || 0) + 1; });
                var tc = document.getElementById('ftth-types');
                tc.innerHTML = '';
                data.types.forEach(function (t) {
                    if (!counts[t.key]) { return; }
                    shown.types[t.key] = t.key !== 'poste';
                    checkbox(tc, t.label + ' (' + counts[t.key] + ')', t.color, shown.types[t.key], function (on) { shown.types[t.key] = on; refresh(); });
                });
                items = data.elements.map(function (e) { var it = { el: e, lyr: build(e) }; byId[e.id] = it; return it; });
                refresh();
                if (cfg.focus && byId[cfg.focus]) {
                    var f = byId[cfg.focus];
                    shown.types[f.el.t] = true;
                    if (f.el.l) { shown.layers[f.el.l] = true; }
                    refresh();
                    if (f.el.g === 'Point') { map.setView(f.el.c, 18); } else { map.fitBounds(f.lyr.getBounds(), { maxZoom: 18 }); }
                    f.lyr.openPopup();
                } else if (cfg.near) {
                    nearby(cfg.near);
                } else if (items.length && !sessionStorage.getItem('ftth-view')) {
                    var b = group.getBounds();
                    if (b.isValid()) { map.fitBounds(b, { maxZoom: 16 }); }
                }
            })
            .catch(function () {
                document.getElementById('ftth-layers').textContent = 'No se pudieron cargar los datos del mapa.';
            });
    }

    // Recordar la vista durante la sesión
    try {
        var saved = JSON.parse(sessionStorage.getItem('ftth-view') || 'null');
        if (saved && !cfg.focus && !cfg.near) { map.setView(saved.c, saved.z); }
    } catch (e) { /* sin almacenamiento */ }
    map.on('moveend', function () {
        try { sessionStorage.setItem('ftth-view', JSON.stringify({ c: map.getCenter(), z: map.getZoom() })); } catch (e) { /* nada */ }
    });

    /* ---------------- factibilidad ---------------- */
    var feasMarker = null;
    var feasLines = L.layerGroup().addTo(map);
    var LABELS = { available: ['ok', 'Hay servicio'], coverage: ['warn', 'En zona de cobertura'], nearby: ['warn', 'Red cercana'], outside: ['bad', 'Sin red cerca'] };

    function feasibility(params) {
        var out = document.getElementById('ftth-feas-result');
        out.textContent = 'Consultando…';
        var qs = Object.keys(params).map(function (k) { return k + '=' + encodeURIComponent(params[k]); }).join('&');
        fetch(cfg.feasibility + '?' + qs, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
            .then(function (res) {
                var j = res.j;
                if (!res.ok) { out.innerHTML = '<span class="badge bad">' + esc(j.message || 'Error') + '</span>'; return; }
                var lab = LABELS[j.status] || ['off', j.status];
                var h = '<span class="badge ' + lab[0] + '">' + lab[1] + '</span><p style="margin:6px 0">' + esc(j.message) + '</p>';
                if (j.client) {
                    h += '<p style="margin:0 0 6px">Cliente ' + esc(j.client.nic) + (j.client.name ? ' · ' + esc(j.client.name) : '') +
                        (j.client.connection ? '<br>Ya conectado: <a href="' + showUrl(j.client.connection.nap_id) + '">' + esc(j.client.connection.nap) + '</a>, puerto ' + j.client.connection.port : '') + '</p>';
                }
                if (j.coverage.length) { h += '<div>Zona: ' + j.coverage.map(function (z) { return esc(z.name); }).join(', ') + '</div>'; }
                if (j.naps.length) {
                    h += '<table style="margin-top:6px"><tr><th>NAP</th><th>m</th><th>Libres</th></tr>';
                    j.naps.forEach(function (n) {
                        h += '<tr><td><a href="' + showUrl(n.id) + '">' + esc(n.label) + '</a></td><td>' + n.distance_m + (n.within_radius ? '' : ' ⚠') +
                            '</td><td><span class="badge ' + ({ ok: 'ok', few: 'warn', full: 'bad' }[n.state] || 'off') + '">' + n.free_ports + '/' + (n.total_ports || '—') + '</span></td></tr>';
                    });
                    h += '</table><p class="muted" style="margin:4px 0 0">⚠ = fuera del alcance de la NAP.</p>';
                }
                out.innerHTML = h;
                var ll = [j.latitude, j.longitude];
                if (feasMarker) { map.removeLayer(feasMarker); }
                feasLines.clearLayers();
                feasMarker = L.marker(ll).addTo(map).bindTooltip('Punto consultado');
                j.naps.slice(0, 3).forEach(function (n) {
                    L.polyline([ll, [n.latitude, n.longitude]], { color: '#173d91', weight: 2, dashArray: '4 6' })
                        .bindTooltip(esc(n.label) + ' · ' + n.distance_m + ' m').addTo(feasLines);
                });
                map.setView(ll, Math.max(map.getZoom(), 17));
            })
            .catch(function () { out.textContent = 'No se pudo consultar.'; });
    }
    /* ---------------- 2.31 · NAP cerca del técnico (?cerca=lat,lng) ---------------- */
    var nearLayer = L.layerGroup().addTo(map);
    function nearby(p) {
        var out = document.getElementById('ftth-near-result');
        var ll = [p.lat, p.lng];
        map.setView(ll, 17);
        L.circle(ll, { radius: p.radius, color: '#173d91', weight: 1, fillOpacity: 0.06 }).addTo(nearLayer);
        L.circleMarker(ll, { radius: 9, color: '#fff', weight: 3, fillColor: '#1f6feb', fillOpacity: 1 }).addTo(nearLayer).bindTooltip('Usted está aquí');
        fetch(cfg.nearUrl + '?lat=' + p.lat + '&lng=' + p.lng + '&radio=' + p.radius, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
            .then(function (res) {
                var j = res.j;
                if (!res.ok) { out.innerHTML = '<span class="badge bad">' + esc(j.message || 'Error') + '</span>'; return; }
                if (!j.naps.length) { out.textContent = 'No hay cajas NAP registradas a ' + j.radius_m + ' m de este punto.'; return; }
                var h = '<p style="margin:0 0 6px"><strong>' + j.naps.length + '</strong> caja(s) · <strong>' + j.free_total + '</strong> puerto(s) libre(s)</p>' +
                    '<table><tr><th>NAP</th><th>Distancia</th><th>Libres</th><th></th></tr>';
                var bounds = [ll];
                j.naps.forEach(function (n) {
                    var color = { ok: '#2e7d32', few: '#f9a825', full: '#c62828' }[n.state] || '#90a4ae';
                    var nl = [n.latitude, n.longitude];
                    bounds.push(nl);
                    L.polyline([ll, nl], { color: color, weight: 2, dashArray: '4 6' }).addTo(nearLayer)
                        .bindTooltip(esc(n.label) + ' · ' + n.distance_m + ' m · ' + n.free_ports + '/' + (n.total_ports || '—') + ' libres');
                    L.circleMarker(nl, { radius: 12, color: color, weight: 3, fill: false }).addTo(nearLayer);
                    h += '<tr><td><a href="' + showUrl(n.id) + '">' + esc(n.label) + '</a>' + (n.status !== 'active' ? ' <span class="badge off">fuera de servicio</span>' : '') +
                        (n.splitter ? '<div class="muted">' + esc(n.splitter) + '</div>' : '') + '</td><td>' + n.distance_m + ' m</td>' +
                        '<td><span class="badge ' + ({ ok: 'ok', few: 'warn', full: 'bad' }[n.state] || 'off') + '">' + n.free_ports + '/' + (n.total_ports || '—') + '</span></td>' +
                        '<td><a href="' + esc(n.directions_url) + '" target="_blank" rel="noopener">Cómo llegar</a></td></tr>';
                });
                out.innerHTML = h + '</table>';
                map.fitBounds(bounds, { padding: [30, 30], maxZoom: 18 });
            })
            .catch(function () { out.textContent = 'No se pudo consultar.'; });
    }

    var feasFound = document.getElementById('ftth-feas-found');
    document.getElementById('ftth-feas-form').addEventListener('submit', function (ev) {
        ev.preventDefault();
        var q = document.getElementById('ftth-feas-q').value.trim();
        if (!q) { return; }
        var out = document.getElementById('ftth-feas-result');
        out.textContent = 'Buscando…';
        if (feasFound) { feasFound.textContent = ''; }
        var c = map.getCenter();
        // 2.16 · coordenadas, código Plus (completo o corto) o dirección; si no, NIC o código de elemento en el portal
        (window.FtthLocate ? window.FtthLocate.resolve(q, { lat: c.lat, lng: c.lng }) : Promise.resolve(null))
            .then(function (r) {
                if (r) {
                    if (feasFound) { feasFound.textContent = r.label + ' → ' + round(r.lat) + ', ' + round(r.lng); }
                    feasibility({ lat: round(r.lat), lng: round(r.lng) });
                } else {
                    feasibility({ q: q });
                }
            })
            .catch(function () { feasibility({ q: q }); });
    });

    /* ---------------- herramientas ---------------- */
    var mode = 'view';
    var draft = [];
    var draftLayer = null;
    var drawBox = document.getElementById('ftth-draw');
    var pointBox = document.getElementById('ftth-point');

    function setMode(m) {
        mode = m;
        draft = [];
        if (draftLayer) { map.removeLayer(draftLayer); draftLayer = null; }
        document.querySelectorAll('[data-mode]').forEach(function (b) { b.classList.toggle('on', b.getAttribute('data-mode') === m); });
        document.getElementById('ftth-map').classList.toggle('picking', m !== 'view');
        drawBox.hidden = m !== 'line' && m !== 'polygon';
        pointBox.hidden = m !== 'point';
        map.doubleClickZoom[m === 'line' || m === 'polygon' ? 'disable' : 'enable']();
        info();
    }
    function info() {
        var el = document.getElementById('ftth-draw-info');
        if (!el) { return; }
        el.textContent = (mode === 'line' ? 'Ruta: ' : 'Zona: ') + draft.length + ' punto(s). Toque el mapa para agregar puntos.';
    }
    function redraw() {
        if (draftLayer) { map.removeLayer(draftLayer); }
        draftLayer = draft.length ? (mode === 'polygon' && draft.length > 2
            ? L.polygon(draft, { color: '#e53935', dashArray: '4 4' })
            : L.polyline(draft, { color: '#e53935', dashArray: '4 4' })).addTo(map) : null;
        info();
    }
    document.querySelectorAll('[data-mode]').forEach(function (b) {
        b.addEventListener('click', function () { setMode(b.getAttribute('data-mode')); });
    });
    function round(v) { return Math.round(v * 1e7) / 1e7; }
    map.on('click', function (ev) {
        var p = [round(ev.latlng.lat), round(ev.latlng.lng)];
        var onMap = ev.originalEvent && ev.originalEvent.target && /leaflet-(tile|container)/.test(String(ev.originalEvent.target.className || ''));
        if (mode === 'feasibility' || (mode === 'view' && onMap)) {
            // 2.16 · un clic en el mapa (fuera de los elementos) también consulta la factibilidad
            if (feasFound) { feasFound.textContent = 'Punto del mapa → ' + p[0] + ', ' + p[1]; }
            feasibility({ lat: p[0], lng: p[1] });
        } else if (mode === 'point' && cfg.create) {
            var t = document.getElementById('ftth-point-type').value;
            window.location = cfg.create + '?tipo=' + encodeURIComponent(t) + '&lat=' + p[0] + '&lng=' + p[1];
        } else if (mode === 'line' || mode === 'polygon') {
            draft.push(p);
            redraw();
        }
    });
    if (drawBox) {
        document.getElementById('ftth-draw-undo').addEventListener('click', function () { draft.pop(); redraw(); });
        document.getElementById('ftth-draw-cancel').addEventListener('click', function () { setMode('view'); });
        document.getElementById('ftth-draw-done').addEventListener('click', function () {
            var min = mode === 'polygon' ? 3 : 2;
            if (draft.length < min) { alert('Faltan puntos: mínimo ' + min + '.'); return; }
            var geom = mode === 'polygon' ? [draft] : draft;
            var type = mode === 'polygon' ? 'cobertura' : 'cable';
            window.location = cfg.create + '?tipo=' + type + '&geometria=' + encodeURIComponent(JSON.stringify(geom));
        });
    }

    load();
})();
