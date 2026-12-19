/* Portal KN 2.10 · Mapa FTTH (Leaflet, servido desde el propio portal). 2.40 · hilos por color, iconos y vistas. */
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

    var SYM = window.FtthSymbols || null;
    var BUNDLE_ZOOM = 15;   // 2.40 · desde este zoom cada tramo se dibuja hilo por hilo con su color

    function build(e) {
        var c = colorOf(e);
        var dashed = e.s === 'planned' ? '6 6' : null;
        var lyr;
        if (e.g === 'Point') {
            // 2.40 · NAP, caja de empalme, splitter y caja de distribución con icono propio
            var ic = SYM ? SYM.icon(e.t, e.p ? e.p[3] : 'none', e.s === 'retired', e.hn) : null;
            if (ic) {
                lyr = L.marker(e.c, { icon: ic, riseOnHover: true });
            } else {
                var fill = e.t === 'nap' ? PORT_COLORS[e.p ? e.p[3] : 'none'] : c;
                lyr = L.circleMarker(e.c, {
                    radius: e.t === 'olt' ? 9 : (e.t === 'nap' ? 7 : (e.t === 'poste' ? 4 : 6)),
                    color: e.t === 'nap' ? '#0d47a1' : '#fff', weight: e.t === 'nap' ? 2 : 1.5, fillColor: fill,
                    fillOpacity: e.s === 'retired' ? 0.35 : 0.95, dashArray: dashed
                });
            }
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

    /* ---------------- 2.40 · vista: todo, por hilo, por calle, por segmento, por splitter o por fase ---------------- */
    var net = { feeders: [], projects: [], splices: [], strands: {} };
    var view = { mode: 'all', pick: '', strand: 1, colors: true };
    var focusSet = null;      // ids a mostrar (null = todo)
    var strandOf = null;      // cableId → hilo resaltado (modo hilo)

    function isFiber(e) { return e.t === 'cable' && e.g === 'LineString'; }
    function strandStatuses(id) {
        var out = {};
        (net.strands[id] || []).forEach(function (x) { out[x[0]] = [x[1], x[2]]; });
        return out;
    }
    function addEnds(set) {
        items.forEach(function (it) {
            if (set[it.el.id] && isFiber(it.el)) { if (it.el.a) { set[it.el.a] = true; } if (it.el.b) { set[it.el.b] = true; } }
        });
    }
    function computeView() {
        focusSet = null; strandOf = null;
        var m = view.mode, pick = view.pick, set = {};
        if (m === 'all' || !pick) { return; }
        if (m === 'hilo') {
            // la troncal y su hilo, siguiendo los empalmes hacia la red de distribución
            strandOf = {};
            var queue = [];
            items.forEach(function (it) {
                if (isFiber(it.el) && String(it.el.f) === String(pick)) { strandOf[it.el.id] = Number(view.strand); queue.push([it.el.id, Number(view.strand)]); }
            });
            var seen = {};
            while (queue.length) {
                var cur = queue.shift(), key = cur[0] + ':' + cur[1];
                if (seen[key]) { continue; }
                seen[key] = true;
                set[cur[0]] = true;
                net.splices.forEach(function (x) {
                    var next = null;
                    if (x[1] === cur[0] && Number(x[2]) === cur[1] && x[3]) { next = [x[3], Number(x[4])]; }
                    else if (x[3] === cur[0] && Number(x[4]) === cur[1] && x[1]) { next = [x[1], Number(x[2])]; }
                    if (next) {
                        set[x[0]] = true;
                        if (!strandOf[next[0]]) { strandOf[next[0]] = next[1]; }
                        queue.push(next);
                    }
                });
            }
            addEnds(set);
        } else if (m === 'calle') {
            items.forEach(function (it) { if (it.el.st === pick) { set[it.el.id] = true; } });
        } else if (m === 'segmento') {
            var id = Number(pick);
            set[id] = true;
            net.splices.forEach(function (x) { if (x[1] === id || x[3] === id) { set[x[0]] = true; } });
            addEnds(set);
        } else if (m === 'splitter') {
            var root = Number(pick);
            set[root] = true;
            var p = byId[root] && byId[root].el.pa;
            while (p && !set[p]) { set[p] = true; p = byId[p] && byId[p].el.pa; }   // de dónde cuelga
            var grew = true;
            while (grew) {   // lo que cuelga de él, y los tramos que lo conectan
                grew = false;
                items.forEach(function (it) {
                    var e = it.el;
                    if (set[e.id]) { return; }
                    if ((e.pa && set[e.pa]) || (isFiber(e) && ((e.a && set[e.a]) || (e.b && set[e.b])))) { set[e.id] = true; grew = true; }
                });
            }
        } else if (m === 'fase') {
            items.forEach(function (it) { if (String(it.el.pj) === String(pick)) { set[it.el.id] = true; } });
        }
        focusSet = set;
    }

    /** 2.41 · Hilo del splitter o NAP al que llega el tramo (la NAP manda sobre el splitter; si no, el extremo final). */
    function feedStrand(e) {
        var ends = [byId[e.b], byId[e.a]].filter(function (x) { return x && x.el.hn && (x.el.t === 'nap' || x.el.t === 'splitter'); });
        var nap = ends.filter(function (x) { return x.el.t === 'nap'; })[0];
        return (nap || ends[0] || { el: {} }).el.hn || null;
    }

    function fiberLayer(it) {
        var e = it.el;
        var only = strandOf ? strandOf[e.id] : null;
        var count = Number(e.fb) || 0;
        if (!SYM || !view.colors) { return it.lyr; }
        var g = L.featureGroup(), label = e.n + (e.f ? ' · troncal ' + e.f : '') + (count ? ' · ' + count + ' hilos' : '');
        if (!only && e.lv === 'feeder') {
            SYM.feeder(g, e.c, label);   // troncal: negra con línea blanca
        } else if (!only && feedStrand(e)) {
            SYM.strandLine(g, e.c, feedStrand(e), label);   // alimenta un splitter o una NAP: color de su hilo
        } else if (!count || (!only && map.getZoom() < BUNDLE_ZOOM)) {
            return it.lyr;
        } else {
            SYM.bundle(map, g, e.c, { count: count, only: only, statuses: strandStatuses(e.id), label: label });
        }
        g.bindPopup(function () { return popup(e); });
        return g;
    }

    function refresh() {
        group.clearLayers();
        // zonas abajo, luego rutas, luego puntos
        ['Polygon', 'LineString', 'Point'].forEach(function (g) {
            items.forEach(function (it) {
                if (it.el.g !== g) { return; }
                if (focusSet ? !focusSet[it.el.id] : !visible(it.el)) { return; }
                group.addLayer(g === 'LineString' && isFiber(it.el) ? fiberLayer(it) : it.lyr);
            });
        });
    }
    map.on('zoomend', function () { if (items.length) { refresh(); } });

    function opt(v, t, sel) { return '<option value="' + esc(v) + '"' + (String(v) === String(sel) ? ' selected' : '') + '>' + esc(t) + '</option>'; }
    function viewPanel() {
        var modeSel = document.getElementById('ftth-view-mode');
        if (!modeSel) { return; }
        var pickSel = document.getElementById('ftth-view-pick');
        var strandSel = document.getElementById('ftth-view-strand');
        var note = document.getElementById('ftth-view-note');
        function fillPick() {
            var m = view.mode, h = '', list = [];
            pickSel.hidden = m === 'all';
            strandSel.hidden = m !== 'hilo';
            if (m === 'hilo') {
                if (!net.feeders.length) { h = opt('', 'Configure las troncales en Ajustes'); }
                net.feeders.forEach(function (f) { h += opt(f.no, f.name + ' · ' + f.strands + ' hilos', view.pick); });
            } else if (m === 'calle') {
                var streets = {};
                items.forEach(function (it) { if (it.el.st) { streets[it.el.st] = (streets[it.el.st] || 0) + 1; } });
                list = Object.keys(streets).sort();
                h = opt('', list.length ? '— elija la calle —' : 'Sin calles registradas');
                list.forEach(function (k) { h += opt(k, k + ' (' + streets[k] + ')', view.pick); });
            } else if (m === 'segmento') {
                h = opt('', '— elija el tramo —');
                items.filter(function (it) { return isFiber(it.el); }).sort(function (a, b) { return String(a.el.n).localeCompare(String(b.el.n)); })
                    .forEach(function (it) { h += opt(it.el.id, it.el.n + (it.el.fb ? ' · ' + it.el.fb + 'h' : ''), view.pick); });
            } else if (m === 'splitter') {
                h = opt('', '— elija el splitter —');
                items.filter(function (it) { return it.el.t === 'splitter' || (it.el.sp && it.el.g === 'Point'); })
                    .sort(function (a, b) { return String(a.el.n).localeCompare(String(b.el.n)); })
                    .forEach(function (it) { h += opt(it.el.id, it.el.n + (it.el.sp ? ' · ' + it.el.sp : ''), view.pick); });
            } else if (m === 'fase') {
                h = opt('', net.projects.length ? '— elija la fase —' : 'Sin despliegues registrados');
                net.projects.forEach(function (p) { h += opt(p.id, p.n, view.pick); });
            }
            pickSel.innerHTML = h;
            if (m === 'hilo' && !view.pick && net.feeders.length) { view.pick = String(net.feeders[0].no); pickSel.value = view.pick; }
            fillStrands();
        }
        function fillStrands() {
            if (view.mode !== 'hilo') { return; }
            var f = net.feeders.filter(function (x) { return String(x.no) === String(view.pick); })[0];
            var n = f ? f.strands : 12, h = '';
            for (var i = 1; i <= n; i++) {
                var c = SYM ? SYM.color(((i - 1) % SYM.perTube(n)) + 1) : ['', ''];
                h += opt(i, 'Hilo ' + i + (c[0] ? ' · ' + c[0] : ''), view.strand);
            }
            strandSel.innerHTML = h;
            if (Number(view.strand) > n) { view.strand = 1; strandSel.value = '1'; }
        }
        function apply(fit) {
            computeView();
            refresh();
            var count = focusSet ? Object.keys(focusSet).filter(function (k) { return byId[k]; }).length : null;
            note.textContent = focusSet ? (count ? count + ' elemento(s) en esta vista.' : 'Nada que mostrar con esta selección.') : '';
            if (fit && focusSet && count) {
                var b = group.getBounds();
                if (b.isValid()) { map.fitBounds(b, { padding: [30, 30], maxZoom: 18 }); }
            }
        }
        modeSel.addEventListener('change', function () { view.mode = modeSel.value; view.pick = ''; fillPick(); apply(true); });
        pickSel.addEventListener('change', function () { view.pick = pickSel.value; fillStrands(); apply(true); });
        strandSel.addEventListener('change', function () { view.strand = Number(strandSel.value); apply(true); });
        var colors = document.getElementById('ftth-view-colors');
        if (colors) { colors.addEventListener('change', function () { view.colors = colors.checked; refresh(); }); }
        fillPick();
    }

    function legend() {
        var box = document.getElementById('ftth-fiber-legend');
        if (!box || !SYM) { return; }
        box.innerHTML = '<span class="ftth-hilo"><i style="background:linear-gradient(#111 35%,#fff 35%,#fff 65%,#111 65%);height:7px"></i>Troncal (feeder)</span><br>' +
            SYM.TIA.map(function (c, i) {
                return '<span class="ftth-hilo"><i style="background:' + c[1] + '"></i>' + (i + 1) + ' ' + c[0] + '</span>';
            }).join('') + '<div class="muted" style="margin-top:4px">El círculo de cada NAP o splitter es el color del hilo que la alimenta.</div>';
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
                net.feeders = data.feeders || []; net.projects = data.projects || [];
                net.splices = data.splices || []; net.strands = data.strands || {};
                viewPanel();
                legend();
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
