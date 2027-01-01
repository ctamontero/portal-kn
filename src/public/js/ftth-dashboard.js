/* Portal KN 2.27 · Dashboard FTTH: documentación de la red + registro (Mapa de red). */
(function () {
    'use strict';
    var cfg = JSON.parse(document.getElementById('db-config').textContent);
    var $ = function (id) { return document.getElementById(id); };
    function esc(s) { return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function fmt(n) { return Number(n || 0).toLocaleString('en-US'); }

    /* ---------------- iconos (línea, 24×24) ---------------- */
    var P = {
        home: '<path d="M3 11.5 12 4l9 7.5"/><path d="M5.5 10v10h5v-6h3v6h5V10"/>',
        building: '<path d="M3 21h18"/><path d="M5 21V8l7-4 7 4v13"/><path d="M9 10h1.5M13.5 10H15M9 13.5h1.5M13.5 13.5H15M9 17h1.5M13.5 17H15"/>',
        rack: '<rect x="3" y="3.5" width="18" height="4.5" rx="1"/><rect x="3" y="9.8" width="18" height="4.5" rx="1"/><rect x="3" y="16" width="18" height="4.5" rx="1"/><path d="M6 5.8h3M6 12h3M6 18.3h3M16 5.8h.01M16 12h.01M16 18.3h.01"/>',
        server: '<rect x="3" y="4" width="18" height="6" rx="1.2"/><rect x="3" y="14" width="18" height="6" rx="1.2"/><path d="M6.5 7h4M6.5 17h4M16.5 7h.01M16.5 17h.01"/>',
        servers: '<ellipse cx="12" cy="5.5" rx="8" ry="2.8"/><path d="M4 5.5v13c0 1.6 3.6 2.8 8 2.8s8-1.2 8-2.8v-13"/><path d="M4 12c0 1.6 3.6 2.8 8 2.8s8-1.2 8-2.8"/>',
        odf: '<rect x="3.5" y="3.5" width="17" height="17" rx="1.5"/><path d="M7 7.5h4v4H7z"/><path d="M13.5 8h3.5M13.5 10.8h3.5M7 14.5h10M7 17.3h10"/>',
        splice: '<circle cx="4.5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19.5" cy="6" r="2"/><circle cx="19.5" cy="18" r="2"/><path d="M6.5 12h3.5M13.7 10.9l4.2-3.6M13.7 13.1l4.2 3.6"/>',
        distbox: '<rect x="3" y="3.5" width="18" height="13" rx="1.6"/><path d="M9 20.5h6M12 16.5v4"/><circle cx="12" cy="7.6" r="1.5"/><path d="M12 9.1v2.4M8 13.5v-2h8v2"/>',
        wifi: '<path d="M2.5 9a14 14 0 0 1 19 0"/><path d="M5.8 12.4a9.3 9.3 0 0 1 12.4 0"/><path d="M9.2 15.8a4.6 4.6 0 0 1 5.6 0"/><circle cx="12" cy="19" r="1.2" fill="currentColor"/>',
        users: '<circle cx="9" cy="8" r="3.4"/><path d="M2.5 20c0-3.6 2.9-6.2 6.5-6.2s6.5 2.6 6.5 6.2"/><circle cx="17.2" cy="8.8" r="2.6"/><path d="M16.8 13.9c2.8.2 4.9 2.5 4.9 5.6"/>',
        pin: '<path d="M12 21.5s6.8-6.9 6.8-12.2a6.8 6.8 0 0 0-13.6 0C5.2 14.6 12 21.5 12 21.5z"/><circle cx="12" cy="9.4" r="2.4"/>',
        doc: '<path d="M6 2.8h8.5L19 7.3V21H6z"/><path d="M14 2.8v4.9h5M9 11.5h7M9 14.8h7M9 18h5"/>',
        chart: '<path d="M4 20V11M9.3 20V5M14.7 20v-8M20 20V8"/>',
        bell: '<path d="M6 16.5V11a6 6 0 1 1 12 0v5.5l1.5 2h-15z"/><path d="M10 20.5a2 2 0 0 0 4 0"/>',
        user: '<circle cx="12" cy="12" r="9.5"/><circle cx="12" cy="10" r="3.4"/><path d="M5.8 18.6c1.2-2.6 3.5-4 6.2-4s5 1.4 6.2 4"/>',
        search: '<circle cx="10.5" cy="10.5" r="6.5"/><path d="m15.5 15.5 5 5"/>',
        info: '<circle cx="12" cy="12" r="9.5"/><path d="M12 11v6M12 7.5h.01"/>',
        layers: '<path d="m12 3 9.5 5-9.5 5-9.5-5z"/><path d="m2.5 12.5 9.5 5 9.5-5"/><path d="m2.5 16.5 9.5 5 9.5-5"/>',
        topo: '<rect x="9" y="2.5" width="6" height="5" rx="1"/><rect x="2.5" y="16.5" width="6" height="5" rx="1"/><rect x="9" y="16.5" width="6" height="5" rx="1"/><rect x="15.5" y="16.5" width="6" height="5" rx="1"/><path d="M12 7.5v4.5M5.5 16.5V12h13v4.5M12 12v4.5"/>',
        plus: '<path d="M12 5v14M5 12h14"/>',
        edit: '<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="m13.5 6.5 4 4"/>',
        download: '<path d="M12 4v11M7 10.5l5 5 5-5M4.5 20h15"/>',
        route: '<circle cx="6" cy="18" r="2.4"/><circle cx="18" cy="6" r="2.4"/><path d="M8.4 18H15a3.5 3.5 0 0 0 0-7H9a3.5 3.5 0 0 1 0-7h6.6"/>',
        map: '<path d="m3 6.5 6-2.5 6 2.5 6-2.5v13.5l-6 2.5-6-2.5-6 2.5z"/><path d="M9 4v13.5M15 6.5V20"/>',
        dot: '<circle cx="12" cy="12" r="4"/>'
    };
    function ic(n) { return '<svg class="i" viewBox="0 0 24 24" aria-hidden="true">' + (P[n] || P.dot) + '</svg>'; }
    var TICON = { central: 'building', rack: 'rack', olt: 'server', equipo: 'server', odf: 'odf', mufa: 'splice', distribucion: 'distbox', splitter: 'distbox',
        nap: 'wifi', cliente: 'users', poste: 'pin', reserva: 'dot', registro: 'dot', otro: 'dot' };
    var TSHORT = { central: 'Oficina / NOC', rack: 'Rack', olt: 'OLT', equipo: 'Servidor / core', odf: 'ODF/FDP', mufa: 'Caja de empalme', distribucion: 'Caja de distribución',
        splitter: 'Splitter', nap: 'NAP', cliente: 'Cliente final', otro: 'Otro' };
    var TLONG = { central: 'Oficina / NOC (central)', rack: 'Rack principal', olt: 'OLT (terminal de línea óptica)', equipo: 'Servidor / equipo core', odf: 'ODF/FDP (distribuidor de fibra)',
        mufa: 'Caja de empalme (mufa)', distribucion: 'Caja de distribución', splitter: 'Splitter', nap: 'NAP (Punto de Acceso a la Red)', cliente: 'Cliente final', otro: 'Otro' };
    var RANK = { central: 0, rack: 1, olt: 2, equipo: 2, odf: 3, mufa: 4, splitter: 5, distribucion: 5, nap: 6, cliente: 7 };
    var STL = { activo: 'Activo', uso: 'En uso', disponible: 'Disponible', pendiente: 'Pendiente', retirado: 'Retirado' };
    var STC = { activo: '#2e9e4f', uso: '#1e6fd9', disponible: '#17b5d4', pendiente: '#f5a623', retirado: '#8a96a8' };

    /* ---------------- secciones ---------------- */
    var SECTIONS = [
        ['resumen', 'home', 'Resumen'], ['oficina', 'building', 'Oficina', ['central']], ['rack', 'rack', 'Rack principal', ['rack']],
        ['servidores', 'servers', 'Servidores', ['olt', 'equipo']], ['odf', 'odf', 'ODF / FDP', ['odf']], ['empalme', 'splice', 'Cajas de empalme', ['mufa']],
        ['distribucion', 'distbox', 'Cajas de distribución', ['distribucion', 'splitter']], ['naps', 'wifi', 'NAPs', ['nap']], ['clientes', 'users', 'Clientes finales', ['cliente']],
        ['mapa', 'pin', 'Mapa de red'], ['documentos', 'doc', 'Documentos'], ['reportes', 'chart', 'Reportes']
    ];
    var section = 'resumen';
    var data = null, items = [], byEid = {}, byId = {}, selected = null, routeIds = null;
    var filters = { zone: '', node: '', st: '', type: '', q: '' };
    var sort = { col: 'rank', dir: 1 }, page = 1, collapsed = {};

    function secDef(k) { for (var i = 0; i < SECTIONS.length; i++) { if (SECTIONS[i][0] === k) { return SECTIONS[i]; } } return SECTIONS[0]; }

    /* ---------------- marco: menú, cabecera, filtros ---------------- */
    function frame() {
        $('nav').innerHTML = SECTIONS.map(function (s) {
            var dis = (s[0] === 'mapa' && !cfg.urls.editor) || (s[0] === 'documentos' && !cfg.view);
            return '<a href="#' + s[0] + '" data-s="' + s[0] + '"' + (dis ? ' class="dis"' : '') + '>' + ic(s[1]) + esc(s[2]) + '</a>';
        }).join('');
        $('hico').innerHTML = ic('topo');
        $('bell').innerHTML = ic('bell');
        $('user').innerHTML = ic('user') + '<span class="nm">' + esc(cfg.user) + '</span> <span>▾</span><div class="menu">' +
            '<a href="' + cfg.urls.portal + '">Volver al portal</a>' + (cfg.urls.map ? '<a href="' + cfg.urls.map + '">Mapa FTTH (factibilidad)</a>' : '') +
            '<button type="button" id="logout-btn">Cerrar sesión</button></div>';
        $('user').onclick = function (ev) { if (ev.target.id === 'logout-btn') { $('logout').submit(); return; } this.classList.toggle('open'); };
        document.addEventListener('click', function (ev) { if (!$('user').contains(ev.target)) { $('user').classList.remove('open'); } });
        $('burger').onclick = function () { document.body.classList.toggle('nav-open'); };
        $('bell').onclick = function () { filters.st = 'pendiente'; $('f-st').value = 'pendiente'; go('resumen'); };
        $('filters').innerHTML =
            '<label>Zona: <select id="f-zone"><option value="">Todas las zonas</option></select></label>' +
            '<label>Nodo: <select id="f-node"><option value="">Todos los nodos</option></select></label>' +
            '<label>Estado: <select id="f-st"><option value="">Todos</option>' + Object.keys(STL).map(function (k) { return '<option value="' + k + '">' + STL[k] + '</option>'; }).join('') + '</select></label>' +
            '<label>Tipo de elemento: <select id="f-type"><option value="">Todos</option>' + Object.keys(TSHORT).map(function (k) { return '<option value="' + k + '">' + esc(TSHORT[k]) + '</option>'; }).join('') + '</select></label>' +
            '<div class="search"><span>' + ic('search') + '</span><input id="f-q" placeholder="Buscar por código, nombre o ubicación..."><button id="f-go" aria-label="Buscar">' + ic('search') + '</button></div>';
        ['zone', 'node', 'st', 'type'].forEach(function (k) { $('f-' + k).onchange = function () { filters[k] = this.value; page = 1; refresh(); }; });
        var qt = null;
        $('f-q').oninput = function () { clearTimeout(qt); var v = this.value; qt = setTimeout(function () { filters.q = v.trim().toLowerCase(); page = 1; refresh(); }, 250); };
        $('f-go').onclick = function () { filters.q = $('f-q').value.trim().toLowerCase(); page = 1; refresh(); };
        drawFiber();
        window.addEventListener('hashchange', function () { go((location.hash || '#resumen').slice(1), true); });
    }
    function drawFiber() {
        var s = '<defs><linearGradient id="fg" x1="0" y1="1" x2="1" y2="0"><stop offset="0" stop-color="#0a3a8c" stop-opacity=".2"/><stop offset=".6" stop-color="#1e88e5" stop-opacity=".7"/><stop offset="1" stop-color="#7fe7ff"/></linearGradient>' +
            '<radialGradient id="fd"><stop offset="0" stop-color="#e8fbff"/><stop offset=".4" stop-color="#5fd8ff"/><stop offset="1" stop-color="#1e88e5" stop-opacity="0"/></radialGradient></defs>';
        var seed = 7;
        function rnd() { seed = (seed * 9301 + 49297) % 233280; return seed / 233280; }
        for (var i = 0; i < 46; i++) {
            var a = 0.35 + rnd() * 0.75, len = 150 + rnd() * 95, ex = 25 + Math.cos(a) * len, ey = 245 - Math.sin(a) * len;
            var cx = 30 + rnd() * 60, cy = 205 - rnd() * 40;
            s += '<path d="M -10 250 Q ' + cx.toFixed(1) + ' ' + cy.toFixed(1) + ' ' + ex.toFixed(1) + ' ' + ey.toFixed(1) + '" stroke="url(#fg)" stroke-width="' + (0.6 + rnd() * 1.1).toFixed(2) + '" fill="none"/>';
            s += '<circle cx="' + ex.toFixed(1) + '" cy="' + ey.toFixed(1) + '" r="' + (3 + rnd() * 4).toFixed(1) + '" fill="url(#fd)"/>';
        }
        $('fiber').innerHTML = s;
    }

    function go(k, fromHash) {
        if (!secDef(k) || secDef(k)[0] !== k) { k = 'resumen'; }
        section = k;
        if (!fromHash && location.hash !== '#' + k) { history.replaceState(null, '', '#' + k); }
        document.body.classList.remove('nav-open');
        document.querySelectorAll('#nav a').forEach(function (a) { a.classList.toggle('on', a.getAttribute('data-s') === k); });
        $('crumb').innerHTML = '<a href="' + cfg.urls.home + '">' + ic('home') + 'Inicio</a><span class="sep">›</span><a href="#resumen">Documentación de la Red</a><span class="sep">›</span><span>' + esc(secDef(k)[2]) + '</span>';
        var types = secDef(k)[3];
        if (types) { filters.type = types.length === 1 ? types[0] : ''; } else if (k === 'resumen') { filters.type = ''; }
        if ($('f-type')) { $('f-type').value = filters.type; }
        page = 1;
        layout();
    }

    /* ---------------- datos ---------------- */
    function load() {
        return fetch(cfg.urls.data, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { if (!r.ok) { throw new Error(r.status === 419 || r.status === 401 ? 'La sesión venció: vuelva a entrar.' : 'No se pudo cargar la red (' + r.status + ').'); } return r.json(); })
            .then(function (d) {
                data = d; items = d.items || []; byEid = {}; byId = {};
                items.forEach(function (it) { it.rank = RANK[it.t] !== undefined ? RANK[it.t] : 8; byId[it.id] = it; if (it.k === 'e') { byEid[it.eid] = it; } });
                // clientes conectados (ports + elementos cliente) por NAP, y acumulado por rama
                items.forEach(function (it) { it.kids = []; });
                items.forEach(function (it) { if (it.pa && byEid[it.pa]) { byEid[it.pa].kids.push(it); } });
                var seen = {};
                function tally(it) { if (seen[it.id]) { return 0; } seen[it.id] = true; var n = it.t === 'cliente' ? 1 : 0; it.kids.forEach(function (c) { n += tally(c); }); it.sub = n; return n; }
                items.filter(function (it) { return !it.pa || !byEid[it.pa]; }).forEach(tally);
                var zs = {};
                items.forEach(function (it) { if (it.zone) { zs[it.zone] = true; } });
                (d.zones || []).forEach(function (z) { zs[z.name] = true; });
                $('f-zone').innerHTML = '<option value="">Todas las zonas</option>' + Object.keys(zs).sort().map(function (z) { return '<option>' + esc(z) + '</option>'; }).join('');
                $('f-zone').value = filters.zone;
                var nodes = items.filter(function (it) { return it.k === 'e' && (it.t === 'odf' || it.t === 'central' || it.t === 'mufa'); })
                    .sort(function (a, b) { return a.rank - b.rank || String(a.label).localeCompare(String(b.label)); });
                $('f-node').innerHTML = '<option value="">Todos los nodos</option>' + nodes.map(function (n) { return '<option value="' + n.eid + '">' + esc(TSHORT[n.t] + ' · ' + n.label) + '</option>'; }).join('');
                $('f-node').value = filters.node;
                if (!selected || !byId[selected.id]) {
                    selected = items.filter(function (it) { return it.t === 'nap'; }).sort(function (a, b) { return (b.clients || 0) - (a.clients || 0); })[0] || items[0] || null;
                } else { selected = byId[selected.id]; }
            });
    }

    function ancestors(it) {
        var out = [], guard = 0, cur = it;
        while (cur && cur.pa && byEid[cur.pa] && guard++ < 40) { cur = byEid[cur.pa]; out.push(cur); }
        return out;
    }
    function inNode(it) {
        if (!filters.node) { return true; }
        var id = Number(filters.node);
        if (it.k === 'e' && it.eid === id) { return true; }
        return ancestors(it).some(function (a) { return a.eid === id; });
    }
    function match(it, ignoreType) {
        if (filters.zone && it.zone !== filters.zone) { return false; }
        if (!inNode(it)) { return false; }
        if (filters.st && it.st !== filters.st) { return false; }
        var secTypes = secDef(section)[3];
        if (!ignoreType) {
            if (filters.type) { if (it.t !== filters.type) { return false; } }
            else if (secTypes && secTypes.indexOf(it.t) < 0) { return false; }
        }
        if (filters.q) {
            var h = [it.id, it.code, it.name, it.label, it.loc, it.to, it.zone, it.brand].join(' ').toLowerCase();
            if (h.indexOf(filters.q) < 0) { return false; }
        }
        return true;
    }
    function filtered(ignoreType) { return items.filter(function (it) { return match(it, ignoreType); }); }

    /* ---------------- KPIs ---------------- */
    function kpis() {
        var list = filtered(true), c = { central: 0, rack: 0, equipo: 0, odf: 0, mufa: 0, distribucion: 0, nap: 0, clientes: 0 };
        var anyFilter = filters.zone || filters.node || filters.st || filters.q;
        list.forEach(function (it) {
            if (it.t === 'olt' || it.t === 'equipo') { c.equipo++; } else if (it.t === 'splitter' || it.t === 'distribucion') { c.distribucion++; } else if (it.t === 'cliente') { c.clientes++; } else if (c[it.t] !== undefined) { c[it.t]++; }
        });
        if (!anyFilter && data) { c = data.kpis; }
        var K = [['central', 'building', 'Oficina', 'oficina'], ['rack', 'rack', 'Rack principal', 'rack'], ['equipo', 'servers', 'Servidores /<br>Equipos core', 'servidores'],
            ['odf', 'odf', 'ODF/FDP', 'odf'], ['mufa', 'topo', 'Cajas de<br>empalme', 'empalme'], ['distribucion', 'distbox', 'Cajas de<br>distribución', 'distribucion'],
            ['nap', 'wifi', 'NAPs', 'naps'], ['clientes', 'users', 'Clientes', 'clientes']];
        $('kpis').innerHTML = K.map(function (k) {
            return '<div class="kpi' + (section === k[3] ? ' on' : '') + '" data-s="' + k[3] + '">' + ic(k[1]) + '<div><b>' + fmt(c[k[0]]) + '</b><span>' + k[2] + '</span></div></div>';
        }).join('');
        $('kpis').querySelectorAll('.kpi').forEach(function (el) { el.onclick = function () { go(el.getAttribute('data-s')); }; });
        var pend = items.filter(function (it) { return it.st === 'pendiente'; }).length;
        $('bell').innerHTML = ic('bell') + (pend ? '<span class="dot" title="' + pend + ' pendiente(s)"></span>' : '');
        $('bell').title = pend ? pend + ' elemento(s) pendiente(s)' : 'Sin pendientes';
    }

    /* ---------------- paneles ---------------- */
    function panel(id, icon, title, sub, extra) {
        return '<section class="panel" id="' + id + '"><div class="ph">' + ic(icon) + '<h2>' + title + '</h2>' + (sub ? '<small>' + sub + '</small>' : '') +
            '<span class="sp"></span>' + (extra || '') + '</div>';
    }
    function layout() {
        if (!data) { return; }
        kpis();
        var rows = $('rows');
        if (map) { map.remove(); map = null; layerSel = null; }
        $('kpis').style.display = section === 'mapa' ? 'none' : '';
        if (section === 'mapa') {
            rows.innerHTML = panel('p-frame', 'pin', 'Mapa de red', 'Colocar, seleccionar, editar, cambiar y eliminar elementos · modo grabar con GPS',
                '<button class="pbtn" id="frame-reload">Recargar</button>') + '<iframe id="frame" allow="geolocation" src="' + cfg.urls.editor + '"></iframe></section>';
            $('frame').style.height = Math.max(560, window.innerHeight - $('frame').getBoundingClientRect().top - 24) + 'px';
            $('frame-reload').onclick = function () { $('frame').src = cfg.urls.editor; };
            return;
        }
        if (section === 'documentos') { rows.innerHTML = docsPanel(); bindDocs(); return; }
        if (section === 'reportes') { rows.innerHTML = reportsPanel(); bindReports(); return; }
        var canAdd = !!cfg.urls.editor;
        var schemeP = panel('p-scheme', 'topo', 'Esquema de la Red FTTH', '(Topología y jerarquía de la infraestructura)',
            '<button class="pbtn add" id="b-add"' + (canAdd ? '' : ' disabled title="Sin permiso para registrar"') + '>' + ic('plus') + ' Agregar</button>' +
            '<button class="pbtn" id="b-edit">' + ic('edit') + ' Editar</button><button class="pbtn" id="b-exp">' + ic('download') + ' Exportar</button>' +
            '<button class="pbtn" id="b-route">' + ic('route') + ' Ver ruta</button>') + '<div id="scheme-wrap"><div id="scheme"></div></div></section>';
        var detailP = panel('p-detail', 'info', 'Detalle del activo') + '<div id="detail"></div></section>';
        var invP = panel('p-inv', 'layers', 'Inventario de la Red', '(Elementos registrados)',
            '<div class="legend">' + ['activo', 'uso', 'disponible', 'pendiente'].map(function (k) { return '<span><i style="background:' + STC[k] + '"></i>' + STL[k] + '</span>'; }).join('') + '</div>' +
            (section !== 'resumen' ? '<button class="pbtn" id="b-exp2" style="margin-left:12px">' + ic('download') + ' Exportar</button>' : '')) +
            '<div id="inv-wrap"><table id="inv"></table></div><div class="pager" id="pager"></div></section>';
        var mapP = panel('p-map', 'pin', 'Cobertura / ubicación') + '<div class="cov"><div id="covmap"></div><div class="refs" id="refs"></div></div></section>';
        if (section === 'resumen') {
            rows.innerHTML = '<div class="row r1">' + schemeP + detailP + '</div><div class="row r2">' + invP + mapP + '</div>';
        } else {
            rows.innerHTML = '<div class="row r1">' + invP + detailP + '</div><div class="row one">' + mapP + '</div>';
            $('covmap').style.minHeight = '380px';
        }
        if ($('b-add')) {
            $('b-add').onclick = function () { if (canAdd) { go('mapa'); } };
            $('b-edit').onclick = function () { openEdit(selected); };
            $('b-exp').onclick = function (ev) { ev.stopPropagation(); expMenu(this); };
            $('b-route').onclick = function () { showRoute(); };
        }
        if ($('b-exp2')) { $('b-exp2').onclick = function (ev) { ev.stopPropagation(); expMenu(this); }; }
        refresh(true);
    }
    function refresh(full) {
        if (!data) { return; }
        if (!full) { kpis(); }
        if (section === 'mapa' || section === 'documentos' || section === 'reportes') { return; }
        if ($('scheme')) { scheme(); }
        inventory();
        detail();
        coverage();
    }

    /* ================= esquema ================= */
    var COL = { of: { x: 12, w: 126 }, rk: { x: 168, w: 182 }, odf: { x: 384, w: 118 }, ce: { x: 530, w: 108 }, cd: { x: 666, w: 116 }, nap: { x: 814, w: 100 }, cli: { x: 940, w: 98 } };
    var RH = 36;
    function colOf(t) { return t === 'odf' ? 'odf' : t === 'mufa' ? 'ce' : (t === 'distribucion' || t === 'splitter') ? 'cd' : t === 'nap' ? 'nap' : null; }
    function schemeKids(it, depth) {   // una caja que alimenta a otra de su mismo nivel (mufa → mufa) se aplana: sus ramas cuelgan de la primera
        var out = [];
        if ((depth || 0) > 20) { return out; }
        it.kids.forEach(function (c) {
            if (!colOf(c.t) || !keep(c)) { return; }
            if (colOf(c.t) === colOf(it.t) || RANK[c.t] < it.rank) { out = out.concat(schemeKids(c, (depth || 0) + 1)); return; }
            out.push(c);
        });
        return out.sort(function (a, b) { return a.rank - b.rank || String(a.label).localeCompare(String(b.label), 'es', { numeric: true }); });
    }
    function keep(it) {   // zona y nodo podan el esquema (se conserva la rama si algo de ella coincide)
        if (!filters.zone && !filters.node) { return true; }
        if ((!filters.zone || it.zone === filters.zone) && inNode(it)) { return true; }
        return it.kids.some(keep);
    }
    function scheme() {
        var host = $('scheme');
        var odfs = items.filter(function (it) { return it.t === 'odf' && keep(it); });
        var racks = items.filter(function (it) { return it.t === 'rack'; });
        var centrals = items.filter(function (it) { return it.t === 'central'; });
        var equip = items.filter(function (it) { return it.t === 'olt' || it.t === 'equipo'; });
        // ramas que salen del rack, de un equipo o de la oficina sin pasar por un ODF
        var direct = items.filter(function (it) { return colOf(it.t) && it.t !== 'odf' && it.pa && byEid[it.pa] && byEid[it.pa].rank <= 2 && keep(it); });
        var loose = items.filter(function (it) { return colOf(it.t) && it.t !== 'odf' && (!it.pa || !byEid[it.pa]) && it.k === 'e'; })
            .filter(function (it) { return !filters.zone || it.zone === filters.zone; });
        if (filters.node) { loose = []; }
        var roots = odfs.map(function (o) { return { it: o }; });
        if (direct.length) { roots.push({ virt: 'direct', kids: direct }); }
        if (loose.length) { roots.push({ virt: 'loose', kids: loose }); }
        if (!items.length) { host.innerHTML = '<div class="empty">Todavía no hay elementos registrados. Use <b>Agregar</b> o la app Kamsys Agents para registrar la red.</div>'; host.style.height = 'auto'; return; }

        // filas: cada NAP (o rama cerrada) ocupa una fila
        var boxes = [], links = [], row = 0;
        function place(it, parentBox) {
            var kids = collapsed[it.id] ? [] : schemeKids(it);
            var start = row, box;
            if (!kids.length) { row++; } else { kids.forEach(function (k) { place(k, null); }); }
            var y = (start + row) / 2 * RH;
            box = { it: it, col: colOf(it.t), y: y, kids: kids, canToggle: schemeKids(it).length > 0 };
            boxes.push(box);
            kids.forEach(function (k) { links.push({ from: box, to: boxById[k.id], route: false }); });
            boxById[it.id] = box;
            return box;
        }
        var boxById = {};
        var rootBoxes = [];
        roots.forEach(function (r) {
            var start = row;
            if (r.it) { rootBoxes.push(place(r.it)); return; }
            if (r.virt === 'loose' && !collapsed.__loose) {
                r.kids.sort(function (a, b) { return a.rank - b.rank; }).forEach(function (k) { place(k); });
            } else if (r.virt === 'direct') {
                r.kids.forEach(function (k) { place(k); });
            } else { row++; }
            var vb = { virt: r.virt, col: 'odf', y: (start + row) / 2 * RH, kids: r.virt === 'loose' && collapsed.__loose ? [] : r.kids, count: r.kids.length };
            boxes.push(vb);
            vb.kids.forEach(function (k) { if (boxById[k.id]) { links.push({ from: vb, to: boxById[k.id] }); } });
            rootBoxes.push(vb);
        });
        var rows = Math.max(row, 7), H = rows * RH + 20;
        var mid = H / 2 - 10;
        // rack: equipos de la oficina (los que cuelgan del rack, o todos si no hay rack registrado)
        var rack = racks[0] || null;
        var rackEq = equip.filter(function (e) { return !rack || e.pa === rack.eid || !byEid[e.pa] || byEid[e.pa].t === 'central'; });
        var rackH = 46 + Math.max(1, rackEq.length) * 33.5;
        var rackY = Math.max(4, mid - rackH / 2 + 10);
        var central = centrals[0] || null;
        var h = '';
        // oficina
        var ofH = 118, ofY = mid - ofH / 2 + 10;
        h += '<div class="nd of" data-id="' + (central ? central.id : '') + '" style="left:' + COL.of.x + 'px;top:' + ofY + 'px;width:' + COL.of.w + 'px;height:' + ofH + 'px">' + ic('building') +
            '<div>Oficina /<br>NOC<small>(' + esc(central ? (central.name || central.code || 'Kamsys Network') : 'Kamsys Network') + ')</small></div></div>';
        // rack
        h += '<div class="rk" data-id="' + (rack ? rack.id : '') + '" style="left:' + COL.rk.x + 'px;top:' + rackY + 'px;width:' + COL.rk.w + 'px">' +
            '<div class="rh" data-id="' + (rack ? rack.id : '') + '">' + ic('rack') + esc(rack ? (rack.name || rack.code || 'Rack principal') : 'Rack principal') + '</div>' +
            (rackEq.length ? rackEq.map(function (e) { return '<div class="eq" data-id="' + e.id + '">' + ic('server') + esc(e.name || e.code || e.label) + '</div>'; }).join('')
                : '<div class="none">Sin equipos registrados</div>') + '</div>';
        var svg = '';
        function arrow(x1, y1, x2, y2, hot) {
            var mx = x1 + Math.max(10, (x2 - x1) / 2);
            var c = hot ? '#ff6d00' : '#1d3557', w = hot ? 2.6 : 1.5;
            return '<path d="M' + x1 + ' ' + y1 + ' H' + mx + ' V' + y2 + ' H' + (x2 - 1) + '" fill="none" stroke="' + c + '" stroke-width="' + w + '"/>' +
                '<path d="M' + (x2 - 7) + ' ' + (y2 - 4.5) + ' L' + x2 + ' ' + y2 + ' L' + (x2 - 7) + ' ' + (y2 + 4.5) + '" fill="none" stroke="' + c + '" stroke-width="' + w + '"/>';
        }
        var onRoute = function (id) { return routeIds && routeIds[id]; };
        svg += arrow(COL.of.x + COL.of.w, mid + 10, COL.rk.x, mid + 10, central && rack && onRoute(central.id) && onRoute(rack.id));
        var rackRight = COL.rk.x + COL.rk.w, rackMid = rackY + rackH / 2;
        boxes.forEach(function (b) {
            var c = COL[b.col], hgt, cls, inner;
            if (b.virt) {
                hgt = 44;
                b.cy = b.y + 10;
                inner = b.virt === 'loose' ? ic('odf') + '<div>Sin enlazar<small>' + b.count + ' elemento(s)</small></div>' : ic('server') + '<div>Desde el rack<small>sin ODF</small></div>';
                h += '<div class="nd ' + (b.virt === 'loose' ? 'loose' : 'odf') + '" data-virt="' + b.virt + '" style="left:' + c.x + 'px;top:' + (b.cy - hgt / 2) + 'px;width:' + c.w + 'px;height:' + hgt + 'px">' + inner +
                    (b.virt === 'loose' ? '<span class="tg' + (collapsed.__loose ? ' on' : '') + '" data-tg="__loose">' + (collapsed.__loose ? '+' : '−') + '</span>' : '') + '</div>';
                if (b.virt === 'direct') { svg += arrow(rackRight, rackMid, c.x, b.cy, false); }
                return;
            }
            var it = b.it;
            cls = { odf: 'odf', ce: 'ce', cd: 'cd', nap: 'nap' }[b.col];
            hgt = b.col === 'nap' ? 30 : (b.col === 'odf' ? 46 : 44);
            if (b.col === 'odf') { inner = ic('odf') + '<div>' + esc(it.code || 'ODF/FDP') + '<small>' + esc(it.cap || (it.name || '')) + '</small></div>'; }
            else if (b.col === 'ce') { inner = ic('splice') + '<div>Caja de<br>empalme<br>' + esc(it.code || it.name || '') + '</div>'; }
            else if (b.col === 'cd') { inner = ic('distbox') + '<div>' + (it.t === 'splitter' ? 'Splitter' : 'Caja de<br>distribución') + '<br>' + esc(it.code || it.name || '') + '</div>'; }
            else { inner = ic('wifi') + '<span>' + esc(it.code || it.name || 'NAP') + '</span>'; }
            var cy = b.y + 10;
            b.cy = cy;
            var st = (selected && selected.id === it.id ? ' sel' : '') + (onRoute(it.id) ? ' route' : '') + (filters.q && !match(it, true) ? ' dim' : '');
            h += '<div class="nd ' + cls + st + '" data-id="' + it.id + '" style="left:' + c.x + 'px;top:' + (cy - hgt / 2) + 'px;width:' + c.w + 'px;height:' + hgt + 'px">' + inner +
                (b.canToggle ? '<span class="tg' + (collapsed[it.id] ? ' on' : '') + '" data-tg="' + it.id + '">' + (collapsed[it.id] ? '+' : '−') + '</span>' : '') + '</div>';
            if (b.col === 'nap') {
                var n = (it.clients || 0) + it.kids.filter(function (k) { return k.k === 'e' && k.t === 'cliente'; }).length;
                h += '<div class="nd cli" data-id="' + it.id + '" data-cli="1" style="left:' + COL.cli.x + 'px;top:' + (cy - 16) + 'px;width:' + COL.cli.w + 'px;height:32px">' + ic('users') + '<div>Clientes<br>(' + n + ')</div></div>';
                svg += arrow(c.x + c.w + 1, cy, COL.cli.x, cy, onRoute(it.id) && selected && selected.k === 'p');
            } else if (collapsed[it.id] && it.sub) {
                h += '<div style="position:absolute;left:' + (c.x + c.w + 14) + 'px;top:' + (cy - 8) + 'px;font-size:11px;color:#5b6b85;white-space:nowrap">' + schemeKids(it).length + ' rama(s) · ' + it.sub + ' cliente(s)</div>';
            }
            if (b.col === 'odf') { svg += arrow(rackRight, rackMid, c.x, cy, onRoute(it.id)); }
        });
        links.forEach(function (l) {
            if (!l.to || l.from.cy === undefined || l.to.cy === undefined) { return; }
            var fc = COL[l.from.col], tc = COL[l.to.col];
            svg += arrow(fc.x + fc.w + 1, l.from.cy, tc.x, l.to.cy, l.to.it && onRoute(l.to.it.id) && (!l.from.it || onRoute(l.from.it.id)));
        });
        var W = COL.cli.x + COL.cli.w + 14;
        host.style.width = W + 'px';
        host.style.height = H + 'px';
        host.innerHTML = '<svg class="lines" width="' + W + '" height="' + H + '">' + svg + '</svg>' + h;
        host.querySelectorAll('[data-id]').forEach(function (el) {
            el.onclick = function (ev) {
                if (ev.target.getAttribute('data-tg')) { return; }
                ev.stopPropagation();
                var id = el.getAttribute('data-id');
                if (!id) { toast('Registre ' + (el.classList.contains('of') ? 'la oficina (central)' : 'el rack') + ' en el Mapa de red para ver sus datos aquí.'); return; }
                var it = byId[id];
                if (el.getAttribute('data-cli')) { filters.node = ''; filters.type = 'cliente'; $('f-type').value = 'cliente'; filters.q = (it.code || '').toLowerCase(); }
                select(it);
            };
        });
        host.querySelectorAll('[data-tg]').forEach(function (el) {
            el.onclick = function (ev) { ev.stopPropagation(); var k = el.getAttribute('data-tg'); collapsed[k] = !collapsed[k]; scheme(); };
        });
        host.querySelectorAll('[data-virt="loose"]').forEach(function (el) {
            el.onclick = function (ev) { if (ev.target.getAttribute('data-tg')) { return; } collapsed.__loose = !collapsed.__loose; scheme(); };
        });
    }
    function autoCollapse() {   // redes grandes: se empieza con las cajas de distribución cerradas
        var naps = items.filter(function (it) { return it.t === 'nap' && it.pa; }).length;
        if (naps > 60) { items.forEach(function (it) { if (it.t === 'distribucion' || it.t === 'splitter') { collapsed[it.id] = true; } }); }
        if (naps > 400) { items.forEach(function (it) { if (it.t === 'mufa') { collapsed[it.id] = true; } }); }
        var loose = items.filter(function (it) { return colOf(it.t) && it.t !== 'odf' && !it.pa && it.k === 'e'; }).length;
        if (loose > 12) { collapsed.__loose = true; }
    }

    /* ================= inventario ================= */
    var COLS = [['id', 'ID'], ['t', 'Tipo'], ['name', 'Nombre'], ['loc', 'Ubicación'], ['to', 'Conectado a'], ['capn', 'Capacidad'], ['pct', 'Uso'], ['st', 'Estado']];
    function pct(it) { return it.capn ? Math.round((it.used || 0) * 100 / it.capn) : -1; }
    function inventory() {
        var list = filtered(false);
        list.sort(function (a, b) {
            var r;
            if (sort.col === 'rank') { r = a.rank - b.rank || String(a.code || a.label).localeCompare(String(b.code || b.label), 'es', { numeric: true }); }
            else if (sort.col === 'capn') { r = (a.capn || 0) - (b.capn || 0); }
            else if (sort.col === 'pct') { r = pct(a) - pct(b); }
            else if (sort.col === 't') { r = a.rank - b.rank; }
            else { r = String(a[sort.col] || '').localeCompare(String(b[sort.col] || ''), 'es', { numeric: true }); }
            return r * sort.dir;
        });
        var per = section === 'resumen' ? 6 : 15, pages = Math.max(1, Math.ceil(list.length / per));
        if (page > pages) { page = pages; }
        var rows = list.slice((page - 1) * per, page * per);
        var h = '<thead><tr>' + COLS.map(function (c) { return '<th data-c="' + c[0] + '"' + (sort.col === c[0] ? ' class="s' + (sort.dir < 0 ? ' d' : '') + '"' : '') + '>' + c[1] + '</th>'; }).join('') + '</tr></thead><tbody>';
        rows.forEach(function (it) {
            var p = pct(it);
            h += '<tr data-id="' + esc(it.id) + '"' + (selected && selected.id === it.id ? ' class="sel"' : '') + '><td>' + esc(it.id) + '</td><td class="t">' + ic(TICON[it.t]) + esc(TSHORT[it.t] || it.t) + '</td>' +
                '<td title="' + esc(it.label) + '">' + esc(it.k === 'p' ? it.id + ' - ' + it.name : (it.name || it.code || '—')) + '</td>' +
                '<td title="' + esc(it.loc) + '">' + esc(it.loc || (it.lat ? it.lat.toFixed(5) + ', ' + it.lng.toFixed(5) : '—')) + '</td><td>' + esc(it.to || '—') + '</td>' +
                '<td>' + esc(it.cap || '—') + '</td><td>' + (p >= 0 ? fmt(it.used) + ' (' + p + '%)' : '—') + '</td>' +
                '<td><span class="pill ' + it.st + '"><i></i>' + STL[it.st] + '</span></td></tr>';
        });
        if (!rows.length) { h += '<tr><td colspan="8" class="empty">No hay elementos con estos filtros.</td></tr>'; }
        $('inv').innerHTML = h + '</tbody>';
        $('inv').querySelectorAll('th').forEach(function (th) {
            th.onclick = function () { var c = th.getAttribute('data-c'); if (sort.col === c) { sort.dir = -sort.dir; } else { sort.col = c; sort.dir = 1; } inventory(); };
        });
        $('inv').querySelectorAll('tbody tr[data-id]').forEach(function (tr) { tr.onclick = function () { select(byId[tr.getAttribute('data-id')]); }; });
        var pg = '<span>Mostrando ' + (list.length ? (page - 1) * per + 1 : 0) + '–' + Math.min(page * per, list.length) + ' de ' + fmt(list.length) + '</span><span class="sp"></span>';
        if (pages > 1) {
            pg += '<button data-p="' + (page - 1) + '"' + (page === 1 ? ' disabled' : '') + '>‹</button>';
            var from = Math.max(1, page - 2), to = Math.min(pages, from + 4);
            for (var i = from; i <= to; i++) { pg += '<button data-p="' + i + '"' + (i === page ? ' class="on"' : '') + '>' + i + '</button>'; }
            pg += '<button data-p="' + (page + 1) + '"' + (page === pages ? ' disabled' : '') + '>›</button>';
        }
        $('pager').innerHTML = pg;
        $('pager').querySelectorAll('button[data-p]').forEach(function (b) { b.onclick = function () { page = Number(b.getAttribute('data-p')); inventory(); }; });
    }

    /* ================= detalle ================= */
    function detail() {
        var it = selected, d = $('detail');
        if (!it) { d.innerHTML = '<div class="empty">Seleccione un elemento del esquema o del inventario.</div>'; return; }
        var rows = [
            ['Código:', esc(it.code || it.id)], ['Tipo:', esc(TLONG[it.t] || it.t)], ['Ubicación:', esc(it.loc || '—')],
            ['Coordenadas:', it.lat ? it.lat.toFixed(6) + ', ' + it.lng.toFixed(6) + '<span class="pin" id="d-pin" title="Ver en el mapa">' + ic('pin') + '</span>' : '—'],
            ['Puerto/Posición:', esc(it.ports || '—')], ['Hilos disponibles:', it.free !== null && it.free !== undefined ? fmt(it.free) + ' hilos' : '—'],
            ['Estado:', '<span class="pill big ' + it.st + '"><i></i>' + STL[it.st] + '</span>'],
            ['Capacidad:', esc(it.t === 'nap' && it.capn ? it.capn + ' clientes' : (it.cap || '—'))],
            ['Cliente asociado:', it.t === 'nap' ? fmt(it.clients || 0) + ' clientes (asignados)' : (it.k === 'p' ? esc(it.name) : (it.sub ? fmt(it.sub) + ' clientes (en su rama)' : '—'))],
            ['Conectado a:', esc(it.to || '—')],
            ['Última actualización:', esc(it.upd || '—')],
            ['Observaciones:', esc(it.notes || (it.brand ? it.brand : '—'))]
        ];
        var h = '<table>' + rows.map(function (r) { return '<tr><th>' + r[0] + '</th><td>' + r[1] + '</td></tr>'; }).join('') + '</table><div class="acts">';
        if (it.k === 'e' && cfg.urls.show) { h += '<a class="btn" href="' + cfg.urls.show.replace(/\/0$/, '/' + it.eid) + '">Ficha completa</a>'; }
        if (it.k === 'p' && cfg.urls.show && it.pa) { h += '<a class="btn" href="' + cfg.urls.show.replace(/\/0$/, '/' + it.pa) + '">Ver la NAP</a>'; }
        if (it.k === 'e' && cfg.register) { h += '<button class="btn pri" id="d-edit">' + ic('edit') + ' Editar</button>'; }
        h += '<button class="btn" id="d-route">' + ic('route') + ' Ver ruta</button></div>';
        d.innerHTML = h;
        if ($('d-pin')) { $('d-pin').onclick = function () { focusMap(it); }; }
        if ($('d-edit')) { $('d-edit').onclick = function () { openEdit(it); }; }
        $('d-route').onclick = showRoute;
    }
    function select(it) {
        if (!it) { return; }
        selected = it;
        routeIds = null;
        if (section === 'resumen') { scheme(); }
        inventory();
        detail();
        markSelected();
    }

    /* ================= cobertura (mapa) ================= */
    var map = null, layerSel = null, routeLayer = null, netLayer = null;
    var ZPAL = ['#1e6fd9', '#2e9e4f', '#8e5bd6', '#f5a623', '#17b5d4', '#e53935', '#00897b'];
    /* 2.40 · los tramos: una línea azul de lejos; de cerca, un hilo por color (TIA-598) */
    var cableLayer = null, shownCables = [];
    function drawCables() {
        if (!cableLayer) { return; }
        cableLayer.clearLayers();
        var SYM = window.FtthSymbols, near = map.getZoom() >= 16;
        shownCables.forEach(function (c) {
            if (SYM && c.lv === 'feeder') {
                SYM.feeder(cableLayer, c.c, (c.code || ('Tramo ' + c.id)) + ' · troncal');
            } else if (SYM && near && Number(c.fibers)) {
                SYM.bundle(map, cableLayer, c.c, { count: Number(c.fibers), label: c.code || ('Tramo ' + c.id) });
            } else {
                L.polyline(c.c, { color: '#3d6fb6', weight: 2, opacity: 0.65, interactive: false }).addTo(cableLayer);
            }
            if (cfg.register) {   // 2.53 · franja invisible para el clic derecho sobre la fibra
                L.polyline(c.c, { color: '#000', weight: 12, opacity: 0, interactive: true }).bindTooltip(esc((c.code || ('Tramo ' + c.id)) + (c.fibers ? ' · ' + c.fibers + ' hilos' : '') + ' · clic derecho: propiedades'), { sticky: true })
                    .on('contextmenu', function (e) { L.DomEvent.stop(e); openEdit(cableItem(c)); }).addTo(cableLayer);
            }
        });
    }
    function napState(it) {
        var cap = Number(it.capn) || 0, used = Number(it.used) || 0;
        if (!cap) { return 'none'; }
        var free = cap - used;
        return free <= 0 ? 'full' : (free <= Math.max(1, Math.round(cap * 0.2)) ? 'few' : 'ok');
    }

    function coverage() {
        var host = $('covmap');
        if (!host) { return; }
        if (!map) {
            map = L.map(host, { zoomControl: true, attributionControl: true, preferCanvas: false, zoomAnimation: false, fadeAnimation: false });
            // 2.40 · base clara, calles o satélite (con nombres), recordada en este navegador
            var gray = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Light_Gray_Base/MapServer/tile/{z}/{y}/{x}',
                { maxZoom: 20, maxNativeZoom: 16, attribution: '© Esri' });
            var streetsB = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}',
                { maxZoom: 20, maxNativeZoom: 19, attribution: 'Calles © Esri' });
            var sat = L.layerGroup([
                L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { maxZoom: 20, maxNativeZoom: 19, attribution: 'Imágenes © Esri' }),
                L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}', { maxZoom: 20, maxNativeZoom: 19 })
            ]);
            var bases = { gray: gray, streets: streetsB, sat: sat };
            var first = gray;
            try { first = bases[localStorage.getItem('ftth-dash-base')] || gray; } catch (e) { /* sin almacenamiento */ }
            first.addTo(map);
            L.control.layers({ 'Mapa claro': gray, 'Calles': streetsB, 'Satélite': sat }, null, { position: 'topright' }).addTo(map);
            map.on('baselayerchange', function (ev) {
                try { localStorage.setItem('ftth-dash-base', ev.layer === sat ? 'sat' : (ev.layer === streetsB ? 'streets' : 'gray')); } catch (e) { /* nada */ }
            });
            cableLayer = L.featureGroup().addTo(map);
            map.on('zoomend', drawCables);
            netLayer = L.featureGroup().addTo(map);
            routeLayer = L.featureGroup().addTo(map);
            editTools();   // 2.53
        }
        netLayer.clearLayers();
        var bounds = [];
        (data.zones || []).forEach(function (z, i) {
            if (filters.zone && z.name !== filters.zone) { return; }
            var color = !z.color || z.color === '#43a047' ? ZPAL[i % ZPAL.length] : z.color;
            var poly = L.polygon(z.rings, { color: color, weight: 2, fillColor: color, fillOpacity: 0.22 }).addTo(netLayer);
            poly.on('click', function () { filters.zone = z.name; $('f-zone').value = z.name; page = 1; refresh(); });
            bounds.push(poly.getBounds());
            L.marker(poly.getBounds().getCenter(), { interactive: false, icon: L.divIcon({ className: 'zlbl', iconSize: [150, 40], iconAnchor: [75, 20],
                html: ic('wifi') + ' ' + esc(z.name) + '<small>(' + fmt(z.clients) + ' clientes)</small>' }) }).addTo(netLayer);
        });
        var list = filtered(true).filter(function (it) { return it.k === 'e' && it.lat; });
        var ids = {};
        list.forEach(function (it) { ids[it.eid] = true; });
        shownCables = (data.cables || []).filter(function (c) {
            if (!c.c || c.c.length < 2) { return false; }
            return !((filters.zone || filters.node || filters.q || filters.st) && !(ids[c.a] || ids[c.b]));
        });
        drawCables();
        var SYM = window.FtthSymbols;
        shownPoints = list;
        list.forEach(function (it) {
            var m, sym = SYM && (it.t === 'nap' || it.t === 'mufa' || it.t === 'splitter' || it.t === 'distribucion')
                ? SYM.icon(it.t, it.t === 'nap' ? napState(it) : null, false, it.hn) : null;
            if (sym) {
                m = L.marker([it.lat, it.lng], { icon: sym });   // 2.40 · iconos propios de NAP, caja de empalme y splitter
            } else if (it.t === 'central') {
                m = L.marker([it.lat, it.lng], { icon: L.divIcon({ className: '', iconSize: [120, 54], iconAnchor: [60, 27], html: '<div class="noc">' + ic('building') + esc('Oficina / NOC') + '<br>' + esc(it.name || 'Kamsys Network') + '</div>' }) });
            } else if (it.t === 'nap') {
                m = L.marker([it.lat, it.lng], { icon: L.divIcon({ className: 'mk-nap', iconSize: [16, 16], iconAnchor: [8, 8], html: ic('wifi') }) });
            } else if (it.t === 'odf' || it.t === 'mufa' || it.t === 'rack' || it.t === 'olt' || it.t === 'equipo') {
                m = L.circleMarker([it.lat, it.lng], { radius: 5.5, color: '#fff', weight: 1.5, fillColor: '#0d47a1', fillOpacity: 1 });
            } else if (it.t === 'distribucion' || it.t === 'splitter') {
                m = L.circleMarker([it.lat, it.lng], { radius: 5, color: '#fff', weight: 1.5, fillColor: '#64b5f6', fillOpacity: 1 });
            } else {
                m = L.circleMarker([it.lat, it.lng], { radius: 3.5, color: '#fff', weight: 1, fillColor: '#2e7d32', fillOpacity: 0.9 });
            }
            m.bindTooltip(esc((TSHORT[it.t] || '') + ' · ' + (it.code || it.name || it.id)));
            m.on('click', function () { select(it); });
            wireEdit(m, it);   // 2.53 · arrastrar, conectar y clic derecho
            m.addTo(netLayer);
            bounds.push(L.latLngBounds([[it.lat, it.lng], [it.lat, it.lng]]));
        });
        var all = null;
        bounds.forEach(function (b) { all = all ? all.extend(b) : L.latLngBounds(b.getSouthWest(), b.getNorthEast()); });
        var mm = map;
        setTimeout(function () {
            if (!map || map !== mm || !document.body.contains(mm.getContainer())) { return; }
            mm.invalidateSize();
            if (all && all.isValid()) { mm.fitBounds(all.pad(0.08), { maxZoom: 17, animate: false }); } else { mm.setView(data.center || cfg.center, cfg.zoom || 14, { animate: false }); }
            markSelected();
        }, 30);
        $('refs').innerHTML = '<h3>Referencias</h3>' +
            '<div>' + ic('building') + 'Oficina / NOC</div><div><span class="dt" style="background:#0d47a1"></span>Nodo principal</div>' +
            '<div><span class="dt" style="background:#64b5f6"></span>Nodo de distribución</div><div><span style="color:#2e9e4f">' + ic('wifi') + '</span>NAP</div>' +
            '<div><span class="sw" style="border-color:#3d6fb6;background:none;height:3px;border-width:0;background:#3d6fb6"></span>Fibra</div>' +
            (data.zones || []).slice(0, 6).map(function (z, i) {
                var color = !z.color || z.color === '#43a047' ? ZPAL[i % ZPAL.length] : z.color;
                return '<div><span class="sw" style="border-color:' + color + ';background:' + color + '33"></span>' + esc(z.name) + '</div>';
            }).join('');
    }
    function markSelected() {
        if (!map) { return; }
        if (layerSel) { map.removeLayer(layerSel); layerSel = null; }
        if (selected && selected.lat) {
            layerSel = L.marker([selected.lat, selected.lng], { interactive: false, icon: L.divIcon({ className: '', iconSize: [22, 22], iconAnchor: [11, 11], html: '<div class="mk-sel"></div>' }) }).addTo(map);
        }
    }
    function focusMap(it) {
        if (!map || !it || !it.lat) { return; }
        map.setView([it.lat, it.lng], 18, { animate: false });
        $('p-map').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    /* ================= ver ruta ================= */
    function showRoute() {
        if (!selected) { toast('Seleccione un elemento.'); return; }
        var chain = [selected].concat(ancestors(selected));
        if (chain.length < 2) { toast('Este elemento no está enlazado a la red: únalo con una fibra en el Mapa de red.', true); return; }
        routeIds = {};
        chain.forEach(function (c) { routeIds[c.id] = true; });
        if (section === 'resumen') { scheme(); }
        if (!map) { return; }
        routeLayer.clearLayers();
        var pts = [];
        for (var i = 0; i < chain.length - 1; i++) {
            var a = chain[i], b = chain[i + 1];
            var ae = a.k === 'e' ? a.eid : null;
            var cable = ae ? (data.cables || []).filter(function (c) { return (c.a === ae && c.b === b.eid) || (c.b === ae && c.a === b.eid); })[0] : null;
            if (cable) { L.polyline(cable.c, { color: '#ff6d00', weight: 5, opacity: 0.9 }).addTo(routeLayer); cable.c.forEach(function (p) { pts.push(p); }); }
            else if (a.lat && b.lat && (a.lat !== b.lat || a.lng !== b.lng)) { L.polyline([[a.lat, a.lng], [b.lat, b.lng]], { color: '#ff6d00', weight: 3, dashArray: '6 6' }).addTo(routeLayer); }
            if (a.lat) { pts.push([a.lat, a.lng]); }
            if (b.lat) { pts.push([b.lat, b.lng]); }
        }
        if (pts.length) { map.fitBounds(L.latLngBounds(pts).pad(0.25), { maxZoom: 18, animate: false }); }
        var meters = 0;
        toast('Ruta: ' + chain.slice().reverse().map(function (c) { return c.code || TSHORT[c.t]; }).join(' → '));
        return meters;
    }

    /* ================= editar (ventana) ================= */
    function modal(title, body) {
        $('modal-box').innerHTML = '<div class="ph">' + ic('edit') + '<h2>' + esc(title) + '</h2><span class="sp"></span><button class="pbtn" id="m-x">Cerrar</button></div><div class="body">' + body + '</div>';
        $('modal').className = 'open';
        $('m-x').onclick = closeModal;
    }
    function closeModal() { $('modal').className = ''; }
    $('modal').onclick = function (ev) { if (ev.target === this) { closeModal(); } };
    function opts(obj, sel) { return Object.keys(obj).map(function (k) { return '<option value="' + esc(k) + '"' + (String(k) === String(sel) ? ' selected' : '') + '>' + esc(obj[k]) + '</option>'; }).join(''); }
    function openEdit(it) {
        if (!it) { toast('Seleccione un elemento.'); return; }
        if (it.k === 'p') { toast('Los clientes se conectan y liberan desde la orden de trabajo o desde la ficha de la NAP.'); return; }
        if (!cfg.register || !cfg.urls.element) { toast('No tiene permiso para editar la red.', true); return; }
        modal('Editar · ' + (it.code || it.label), '<p>Cargando…</p>');
        var url = cfg.urls.element.replace(/\/0$/, '/' + it.eid);
        fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(function (r) { if (!r.ok) { throw new Error('No se pudo abrir.'); } return r.json(); })
            .then(function (d) { editForm(it, d, url); }).catch(function (e) { closeModal(); toast(e.message, true); });
    }
    function editForm(it, d, url) {
        var f = d.fields || {}, ro = !d.can_edit, dis = ro ? ' disabled' : '';
        var parents = items.filter(function (p) { return p.k === 'e' && p.rank < it.rank && p.eid !== it.eid; })
            .sort(function (a, b) { return a.rank - b.rank || String(a.label).localeCompare(String(b.label), 'es', { numeric: true }); });
        var h = ro ? '<div class="err">Solo puede cambiar lo que usted registró. Aquí ve los datos.</div>' : '';
        h += '<div class="f">';
        h += '<div><label>Código</label><input id="m-code" value="' + esc(f.code) + '" maxlength="80"' + dis + ' style="text-transform:uppercase"></div>';
        h += '<div><label>Nombre</label><input id="m-name" value="' + esc(f.name) + '" maxlength="190"' + dis + '></div>';
        h += '<div><label>Estado</label><select id="m-status"' + dis + '>' + opts(cfg.statuses, f.status || 'active') + '</select></div>';
        if (it.t === 'cable') {   // 2.53 · propiedades de la fibra
            h += '<div><label>Tipo de cable</label><select id="m-cable_type"' + dis + '><option value="">—</option>' + opts(cfg.cableTypes || {}, f.cable_type || '') + '</select></div>';
            h += '<div><label>Hilos</label><input id="m-fiber_count" type="number" min="1" max="864" value="' + esc(f.fiber_count) + '"' + dis + '></div>';
            h += '<div><label>Nivel de red</label><select id="m-network_level"' + dis + '><option value="">—</option>' + opts(cfg.levels || {}, f.network_level || '') + '</select></div>';
            h += '<div><label>Reserva (m)</label><input id="m-slack_m" type="number" min="0" max="5000" value="' + esc(f.slack_m) + '"' + dis + '></div>';
        } else {
        h += '<div><label>Pertenece a / conectado a</label><select id="m-parent"' + dis + '><option value="">(automático por las fibras)</option>' +
            parents.map(function (p) { return '<option value="' + p.eid + '"' + (Number(f.parent_id) === p.eid ? ' selected' : '') + '>' + esc(TSHORT[p.t] + ' · ' + p.label) + '</option>'; }).join('') + '</select></div>';
        }
        if (['nap', 'olt', 'odf', 'distribucion', 'splitter', 'equipo'].indexOf(it.t) >= 0) {
            h += '<div><label>Puertos</label><input id="m-total_ports" type="number" min="0" max="4096" value="' + esc(f.total_ports) + '"' + dis + '></div>';
            h += '<div><label>Splitter</label><input id="m-splitter" maxlength="40" placeholder="1x16" value="' + esc(f.splitter) + '"' + dis + '></div>';
        }
        if (['mufa', 'odf', 'distribucion'].indexOf(it.t) >= 0) {
            h += '<div><label>Capacidad de empalmes / hilos</label><input id="m-splice_capacity" type="number" min="0" max="1000" value="' + esc(f.splice_capacity) + '"' + dis + '></div>';
        }
        h += '<div><label>Marca</label><input id="m-brand" maxlength="80" value="' + esc(f.brand) + '"' + dis + '></div>';
        h += '<div><label>Modelo</label><input id="m-model" maxlength="80" value="' + esc(f.model) + '"' + dis + '></div>';
        h += '<div class="full"><label>Ubicación / dirección</label><input id="m-address" maxlength="500" value="' + esc(f.address) + '"' + dis + '></div>';
        h += '<div class="full"><label>Observaciones</label><textarea id="m-notes" rows="3" maxlength="5000"' + dis + '>' + esc(f.notes) + '</textarea></div></div>';
        h += '<div class="acts" style="display:flex;gap:8px;margin-top:12px">' + (ro ? '' : '<button class="btn pri" id="m-save">Guardar</button>') +
            (cfg.urls.editor ? '<button class="btn" id="m-move">Mover en el mapa</button>' : '') + '</div>';
        modal('Editar · ' + (it.code || it.label), h);
        if ($('m-move')) { $('m-move').onclick = function () { closeModal(); go('mapa'); }; }
        if (ro) { return; }
        $('m-save').onclick = function () {
            var b = this, body = {};
            ['code', 'name', 'status', 'splitter', 'brand', 'model', 'address', 'notes', 'cable_type', 'network_level'].forEach(function (k) { if ($('m-' + k)) { body[k] = $('m-' + k).value.trim() || null; } });
            ['total_ports', 'splice_capacity', 'fiber_count', 'slack_m'].forEach(function (k) { if ($('m-' + k)) { var v = $('m-' + k).value.trim(); body[k] = v === '' ? null : Number(v); } });
            if ($('m-parent')) { body.parent_id = $('m-parent').value ? Number($('m-parent').value) : null; }
            b.disabled = true; b.textContent = 'Guardando…';
            fetch(url, { method: 'PUT', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': cfg.csrf }, body: JSON.stringify(body) })
                .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { if (!r.ok) { throw new Error(j.errors ? Object.keys(j.errors).map(function (k) { return j.errors[k][0]; }).join(' ') : (j.message || 'No se pudo guardar.')); } return j; }); })
                .then(function (j) { closeModal(); toast(j.message || 'Guardado.'); var keepId = it.id; return load().then(function () { selected = byId[keepId] || selected; refresh(true); kpis(); }); })
                .catch(function (e) { b.disabled = false; b.textContent = 'Guardar'; toast(e.message, true); });
        };
    }


    /* ================= 2.53 · editar en el mapa: arrastrar, conectar con el mouse, clic derecho y pantalla completa ================= */
    var editMode = '', gesture = null, tempLine = null, shownPoints = [];
    function urlFor(eid, suffix) { return cfg.urls.element.replace(/\/0$/, '/' + eid) + (suffix || ''); }
    function sendJson(url, method, body) {
        return fetch(url, { method: method, credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': cfg.csrf }, body: JSON.stringify(body) })
            .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { if (!r.ok) { throw new Error(j.errors ? Object.keys(j.errors).map(function (k) { return j.errors[k][0]; }).join(' ') : (j.message || 'No se pudo guardar.')); } return j; }); });
    }
    function reloadKeep() { var keepId = selected && selected.id; return load().then(function () { selected = (keepId && byId[keepId]) || selected; refresh(true); kpis(); }); }
    function setEditMode(m) {
        editMode = editMode === m ? '' : m;
        document.querySelectorAll('.edtools [data-mode]').forEach(function (b) { b.classList.toggle('on', b.dataset.mode === editMode); });
        if (map) { map.getContainer().classList.toggle('mode-move', editMode === 'move'); map.getContainer().classList.toggle('mode-connect', editMode === 'connect'); }
        if (editMode === 'move') { toast('Mover: arrastre un elemento a su nueva ubicación. Las fibras que llegan a él lo siguen.'); }
        if (editMode === 'connect') { toast('Conectar: presione sobre un elemento y suelte sobre otro para unirlos con una fibra.'); }
    }
    function wireEdit(m, it) {
        if (!cfg.register) { return; }
        m.on('contextmenu', function (e) { L.DomEvent.stop(e); select(it); openEdit(it); });
        m.on('mousedown', function (e) {
            if (!editMode || e.originalEvent.button !== 0) { return; }
            L.DomEvent.stop(e);
            map.dragging.disable();
            gesture = { m: m, it: it, start: L.latLng(it.lat, it.lng), moved: false };
            if (editMode === 'connect') {
                tempLine = L.polyline([gesture.start, gesture.start], { color: '#ff6d00', weight: 3, dashArray: '6 6', interactive: false }).addTo(map);
            }
        });
    }
    function nearestPoint(latlng, except) {
        var p = map.latLngToContainerPoint(latlng), best = null, bd = 28;
        shownPoints.forEach(function (it) {
            if (except && it.eid === except.eid) { return; }
            var d = p.distanceTo(map.latLngToContainerPoint([it.lat, it.lng]));
            if (d < bd) { bd = d; best = it; }
        });
        return best;
    }
    function onMapMove(ev) {
        if (!gesture) { return; }
        if (editMode === 'move') { gesture.m.setLatLng(ev.latlng); gesture.moved = true; }
        if (editMode === 'connect' && tempLine) {
            var t = nearestPoint(ev.latlng, gesture.it);
            tempLine.setLatLngs([gesture.start, t ? [t.lat, t.lng] : ev.latlng]);
        }
    }
    document.addEventListener('mouseup', function (ev) {
        if (!gesture || !map) { return; }
        var g = gesture, ll = map.mouseEventToLatLng(ev);
        gesture = null;
        map.dragging.enable();
        if (tempLine) { map.removeLayer(tempLine); tempLine = null; }
        if (editMode === 'move' && g.moved) {
            var ok = window.confirm('¿Mover ' + (g.it.code || g.it.label) + ' aquí?');
            if (!ok) { g.m.setLatLng(g.start); return; }
            sendJson(urlFor(g.it.eid, '/mover'), 'PUT', { latitude: Number(ll.lat.toFixed(7)), longitude: Number(ll.lng.toFixed(7)) })
                .then(function (j) { toast(j.message || 'Movido.'); return reloadKeep(); })
                .catch(function (e) { g.m.setLatLng(g.start); toast(e.message, true); });
        } else if (editMode === 'connect') {
            var target = nearestPoint(ll, g.it);
            if (target) { connectDialog(g.it, target); } else { toast('Suelte sobre otro elemento para conectarlos.', true); }
        }
    });
    function connectDialog(a, b) {
        if (!cfg.urls.connect) { toast('No tiene permiso para editar la red.', true); return; }
        var h = '<p>Nueva fibra de <b>' + esc(TSHORT[a.t] + ' ' + (a.code || a.label)) + '</b> a <b>' + esc(TSHORT[b.t] + ' ' + (b.code || b.label)) + '</b>, en línea recta. La ruta por los postes se puede ajustar después en el Mapa de red.</p>';
        h += '<div class="f"><div><label>Código</label><input id="c-code" maxlength="80" style="text-transform:uppercase"></div>';
        h += '<div><label>Nombre</label><input id="c-name" maxlength="190"></div>';
        h += '<div><label>Tipo de cable</label><select id="c-cable_type"><option value="">—</option>' + opts(cfg.cableTypes || {}, '') + '</select></div>';
        h += '<div><label>Hilos</label><input id="c-fiber_count" type="number" min="1" max="864" placeholder="12"></div>';
        h += '<div><label>Nivel de red</label><select id="c-network_level"><option value="">—</option>' + opts(cfg.levels || {}, '') + '</select></div></div>';
        h += '<div class="acts" style="display:flex;gap:8px;margin-top:12px"><button class="btn pri" id="c-save">Conectar</button></div>';
        modal('Conectar con una fibra', h);
        $('c-save').onclick = function () {
            var btn = this, body = { from_id: a.eid, to_id: b.eid };
            ['code', 'name', 'cable_type', 'network_level'].forEach(function (k) { var v = $('c-' + k).value.trim(); if (v) { body[k] = v; } });
            if ($('c-fiber_count').value) { body.fiber_count = Number($('c-fiber_count').value); }
            btn.disabled = true; btn.textContent = 'Conectando…';
            sendJson(cfg.urls.connect, 'POST', body).then(function (j) { closeModal(); toast(j.message || 'Conectado.'); return reloadKeep(); })
                .catch(function (e) { btn.disabled = false; btn.textContent = 'Conectar'; toast(e.message, true); });
        };
    }
    function cableItem(c) { return { k: 'e', eid: c.id, id: 'cable-' + c.id, t: 'cable', code: c.code, label: c.code || ('Tramo ' + c.id), rank: 99 }; }
    function toggleFull(el) {
        if (document.fullscreenElement) { document.exitFullscreen(); return; }
        if (el.classList.contains('fs')) { el.classList.remove('fs'); fullChanged(); return; }
        if (el.requestFullscreen) { el.requestFullscreen().catch(function () { el.classList.add('fs'); fullChanged(); }); } else { el.classList.add('fs'); fullChanged(); }
    }
    function fullChanged() {
        var on = !!document.fullscreenElement || !!document.querySelector('.fs');
        document.querySelectorAll('[data-full]').forEach(function (b) { b.textContent = on ? '🗗' : '⛶'; b.title = on ? 'Salir de pantalla completa' : 'Pantalla completa'; });
        if (map) { setTimeout(function () { map.invalidateSize(); }, 80); }
    }
    document.addEventListener('fullscreenchange', fullChanged);
    document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape' && document.querySelector('.fs')) { document.querySelector('.fs').classList.remove('fs'); fullChanged(); } });
    if ($('fullbtn')) { $('fullbtn').onclick = function () { toggleFull(document.documentElement); }; }
    // clic derecho sobre un elemento del esquema (Resumen) → propiedades
    document.addEventListener('contextmenu', function (ev) {
        var n = ev.target.closest && ev.target.closest('#rows [data-id]');
        if (!n || n.dataset.cli || !cfg.register) { return; }
        var it = byId[n.dataset.id];
        if (!it || it.k !== 'e') { return; }
        ev.preventDefault();
        select(it);
        openEdit(it);
    });
    function editTools() {
        var C = L.Control.extend({ options: { position: 'topleft' }, onAdd: function () {
            var d = L.DomUtil.create('div', 'edtools leaflet-bar');
            d.innerHTML = (cfg.register ? '<button type="button" data-mode="move" title="Mover elementos arrastrando">✥ Mover</button>' +
                '<button type="button" data-mode="connect" title="Conectar dos elementos con una fibra">🔗 Conectar</button>' : '') +
                '<button type="button" data-full title="Pantalla completa">⛶</button>';
            L.DomEvent.disableClickPropagation(d);
            d.addEventListener('click', function (ev) {
                var b = ev.target.closest('button');
                if (!b) { return; }
                if (b.dataset.mode) { setEditMode(b.dataset.mode); }
                if (b.hasAttribute('data-full')) { toggleFull($('p-map')); }
            });
            return d;
        } });
        new C().addTo(map);
        map.on('mousemove', onMapMove);
    }

    /* ================= exportar ================= */
    function expMenu(btn) {
        var m = $('expmenu'), r = btn.getBoundingClientRect();
        if (m.className === 'open') { m.className = ''; return; }
        m.innerHTML = '<button data-x="kmz">KMZ <small>Google Earth</small></button><button data-x="kml">KML <small>Google Earth / QGIS</small></button>' +
            '<button data-x="csv">CSV <small>Excel</small></button><button data-x="pdf">PDF <small>Reporte para imprimir</small></button>';
        m.className = 'open';
        m.style.top = (r.bottom + 6) + 'px';
        m.style.left = Math.max(8, Math.min(window.innerWidth - 230, r.right - 210)) + 'px';
        m.querySelectorAll('[data-x]').forEach(function (b) { b.onclick = function () { m.className = ''; exportAs(b.getAttribute('data-x')); }; });
    }
    document.addEventListener('click', function (ev) { var m = $('expmenu'); if (m.className === 'open' && !m.contains(ev.target)) { m.className = ''; } });
    function filterText() {
        var t = [];
        if (filters.zone) { t.push('Zona: ' + filters.zone); }
        if (filters.node && byEid[filters.node]) { t.push('Nodo: ' + byEid[filters.node].label); }
        if (filters.st) { t.push('Estado: ' + STL[filters.st]); }
        if (filters.type) { t.push('Tipo: ' + TSHORT[filters.type]); }
        if (filters.q) { t.push('Búsqueda: ' + filters.q); }
        return t.length ? t.join(' · ') : 'Toda la red';
    }
    function exportAs(kind) {
        var list = filtered(false);
        if (!list.length) { toast('No hay elementos con estos filtros.', true); return; }
        var name = 'red-ftth-' + FtthExport.stamp(), bytes;
        var els = list.filter(function (it) { return it.k === 'e' && it.lat; });
        var ids = {};
        els.forEach(function (it) { ids[it.eid] = true; });
        var cables = (data.cables || []).filter(function (c) { return c.c && c.c.length > 1 && (!(filters.zone || filters.node || filters.q || filters.st || filters.type) || ids[c.a] || ids[c.b]); });
        if (kind === 'kml' || kind === 'kmz') {
            var doc = { name: 'Red FTTH · Kamsys Network (' + filterText() + ')',
                points: els.map(function (it) {
                    return { name: it.code || it.name || it.id, desc: TLONG[it.t] + (it.cap ? ' · ' + it.cap : '') + (it.capn ? ' · uso ' + it.used + '/' + it.capn : '') + ' · ' + STL[it.st] + (it.loc ? ' · ' + it.loc : ''),
                        lat: it.lat, lng: it.lng, color: (cfg.types[it.t] || {}).color, folder: TSHORT[it.t] || it.t,
                        data: { id: it.id, tipo: it.t, estado: STL[it.st], capacidad: it.cap, uso: it.capn ? it.used : null, zona: it.zone, conectado_a: it.to } };
                }),
                lines: cables.map(function (c) { return { name: c.code || 'Fibra ' + c.id, desc: (c.fibers ? c.fibers + ' hilos · ' : '') + (c.m ? c.m + ' m' : ''), coords: c.c, color: '#1e6fd9', width: 3, data: { hilos: c.fibers, metros: c.m } }; }),
                polygons: (data.zones || []).filter(function (z) { return !filters.zone || z.name === filters.zone; }).map(function (z, i) { return { name: z.name, rings: z.rings, color: !z.color || z.color === '#43a047' ? ZPAL[i % ZPAL.length] : z.color }; })
            };
            bytes = kind === 'kml' ? FtthExport.kml(doc) : FtthExport.kmz(doc);
        } else if (kind === 'csv') {
            var rows = [['ID', 'Tipo', 'Código', 'Nombre', 'Ubicación', 'Zona', 'Conectado a', 'Capacidad', 'Uso', 'Uso %', 'Estado', 'Latitud', 'Longitud', 'Marca / modelo', 'Última actualización', 'Observaciones']];
            list.forEach(function (it) { var p = pct(it); rows.push([it.id, TSHORT[it.t] || it.t, it.code, it.name, it.loc, it.zone, it.to, it.cap, it.capn ? it.used : '', p >= 0 ? p : '', STL[it.st], it.lat ? it.lat.toFixed(7) : '', it.lng ? it.lng.toFixed(7) : '', it.brand, it.upd, it.notes]); });
            bytes = FtthExport.csv(rows);
        } else {
            bytes = pdfReport(list, els, cables);
        }
        var err = FtthExport.download(name + '.' + kind, FtthExport.MIME[kind], bytes);
        toast(err || (kind.toUpperCase() + ' listo: ' + name + '.' + kind), !!err);
    }
    function pdfReport(list, els, cables) {
        var p = FtthExport.pdf({ landscape: true, footer: 'Kamsys Network · Dashboard de Documentación de la Red · ' + filterText() });
        function head(title) {
            p.rect(0, 0, p.W, 58, { fill: '#0b2a5b' });
            p.text(p.M, 13, 'Kamsys', { size: 17, bold: true, color: '#ffffff' });
            p.text(p.M + 66, 13, 'Network', { size: 17, bold: true, color: '#3cc6ff' });
            p.text(p.M, 36, 'Una marca de Soluciones Liven', { size: 8, color: '#c8daf5' });
            p.text(p.W - p.M, 14, title, { size: 15, bold: true, color: '#ffffff', align: 'right' });
            p.text(p.W - p.M, 36, filterText() + ' · ' + new Date().toLocaleString('es-DO'), { size: 8, color: '#c8daf5', align: 'right' });
            p.y = 72;
        }
        head('Dashboard de Documentación de la Red');
        var k = data.kpis, K = [['Oficina', k.central], ['Rack principal', k.rack], ['Servidores / core', k.equipo], ['ODF/FDP', k.odf], ['Cajas de empalme', k.mufa],
            ['Cajas de distribución', k.distribucion], ['NAPs', k.nap], ['Clientes', k.clientes]];
        var w = (p.W - 2 * p.M - 7 * 8) / 8;
        K.forEach(function (c, i) {
            var x = p.M + i * (w + 8);
            p.rect(x, p.y, w, 44, { fill: '#f3f6fb', stroke: '#d6e0ee' });
            p.text(x + 8, p.y + 7, fmt(c[1]), { size: 17, bold: true, color: '#0c1f44' });
            p.text(x + 8, p.y + 29, c[0], { size: 7.5, color: '#13284b', max: w - 12 });
        });
        p.y += 58;
        var by = {};
        list.forEach(function (it) { by[it.st] = (by[it.st] || 0) + 1; });
        p.text(p.M, p.y, 'Estado: ' + Object.keys(STL).filter(function (s) { return by[s]; }).map(function (s) { return STL[s] + ' ' + by[s]; }).join(' · ') + '   ·   ' + fmt(list.length) + ' elemento(s) en este reporte', { size: 9, color: '#5b6b85' });
        p.y += 18;
        p.text(p.M, p.y, 'Inventario de la red', { size: 12, bold: true, color: '#0b2a5b' });
        p.y += 17;
        p.table([{ t: 'ID', w: 62 }, { t: 'Tipo', w: 92 }, { t: 'Nombre', w: 118 }, { t: 'Ubicación', w: 120 }, { t: 'Conectado a', w: 100 }, { t: 'Capacidad', w: 70 },
            { t: 'Uso', w: 64, align: 'right' }, { t: 'Estado', w: 60 }, { t: 'Coordenadas', w: 84 }],
        list.map(function (it) {
            var q = pct(it);
            return [it.id, TSHORT[it.t] || it.t, it.k === 'p' ? it.name : (it.name || it.code || ''), it.loc || '', it.to || '', it.cap || '', q >= 0 ? fmt(it.used) + ' (' + q + '%)' : '',
                { text: STL[it.st], color: STC[it.st] }, it.lat ? it.lat.toFixed(4) + ',' + it.lng.toFixed(4) : ''];
        }), { size: 7.5, rowHeight: 14 });
        p.addPage(); head('Croquis de la red');
        FtthExport.sketch(p, { x: p.M, y: p.y, w: p.W - 2 * p.M, h: p.H - p.y - p.M - 12 },
            cables.map(function (c) { return { coords: c.c, color: '#1e6fd9', width: 1.1 }; }),
            els.filter(function (it) { return it.t !== 'cliente'; }).map(function (it) { return { lat: it.lat, lng: it.lng, color: (cfg.types[it.t] || {}).color, name: els.length <= 120 ? (it.code || '') : '' }; }));
        return p.bytes();
    }

    /* ================= documentos y reportes ================= */
    function docsPanel() {
        var h = panel('p-docs', 'doc', 'Documentos', 'Despliegues, diagramas y expediente', cfg.urls.docs ? '<a class="pbtn add" href="' + cfg.urls.docs + '">' + ic('plus') + ' Gestionar despliegues</a>' : '');
        h += '<div class="cards">';
        if (cfg.urls.project) {
            h += '<div class="card"><h3>Toda la red</h3><p>Mapa, diagrama unifilar, materiales, hilos y empalmes de toda la red.</p><div class="acts"><a class="btn pri" href="' + cfg.urls.project + '">Ver documentación</a>' +
                '<a class="btn" href="' + cfg.urls.diagram + '">Diagrama (SVG)</a></div></div>';
        }
        (cfg.projects || []).forEach(function (p) {
            h += '<div class="card"><h3>' + esc((p.code ? p.code + ' · ' : '') + p.name) + '</h3><p>' + esc(p.zone || 'Sin zona') + ' · ' + esc(p.status) + ' · ' + p.elements + ' elemento(s)</p>' +
                '<div class="acts"><a class="btn pri" href="' + p.url + '">Ver documentación</a><a class="btn" href="' + p.diagram + '">Diagrama (SVG)</a></div></div>';
        });
        if (cfg.urls.surveys) { h += '<div class="card"><h3>📁 Elementos y Recorridos FTTH</h3><p>Recorridos grabados en campo con la app: ruta GPS y elementos, con archivos KMZ, KML, CSV y PDF.</p><div class="acts"><a class="btn pri" href="' + cfg.urls.surveys + '">Abrir carpeta</a></div></div>'; }
        if (cfg.urls.dossier) { h += '<div class="card"><h3>Expediente técnico (INDOTEL)</h3><p>Datos de la red para el expediente y su descarga.</p><div class="acts"><a class="btn pri" href="' + cfg.urls.dossier + '">Abrir expediente</a></div></div>'; }
        if (!cfg.urls.project) { h += '<div class="empty">No tiene acceso a la documentación de la red.</div>'; }
        return h + '</div></section>';
    }
    function bindDocs() { }
    function reportsPanel() {
        var s = cfg.summary || {}, st = s.strands || {}, po = s.ports || {};
        function bar(parts) {
            var tot = parts.reduce(function (a, b) { return a + b[0]; }, 0) || 1;
            return '<div class="bar">' + parts.map(function (q) { return '<i style="width:' + (q[0] * 100 / tot) + '%;background:' + q[1] + '"></i>'; }).join('') + '</div>';
        }
        var m = [
            ['Metros de ruta', fmt(s.route_m) + ' m', 'Cable tendido: ' + fmt(s.cable_m) + ' m · reserva ' + fmt(s.slack_m) + ' m'],
            ['Fibra', fmt(s.fiber_km) + ' km', 'Kilómetros de hilo (metros × hilos)'],
            ['Hilos', fmt(st.total), fmt(st.used) + ' en uso · ' + fmt(st.free) + ' libres · ' + fmt(st.reserved) + ' reservados · ' + fmt(st.damaged) + ' dañados',
                bar([[st.used || 0, '#1e6fd9'], [st.free || 0, '#17b5d4'], [st.reserved || 0, '#f5a623'], [st.damaged || 0, '#e53935']])],
            ['Puertos', fmt(po.total), fmt(po.used) + ' ocupados · ' + fmt(po.free) + ' libres', bar([[po.used || 0, '#1e6fd9'], [po.free || 0, '#2e9e4f']])],
            ['Empalmes', fmt(s.splices), s.avg_loss ? 'Pérdida promedio ' + Number(s.avg_loss).toFixed(2) + ' dB' : 'Sin pérdidas medidas'],
            ['Postes', fmt(s.poles), fmt(s.photos) + ' foto(s) de la red']
        ];
        var h = panel('p-rep', 'chart', 'Reportes', 'Resumen de la red', '<button class="pbtn" id="b-exp3">' + ic('download') + ' Exportar</button>') + '<div class="cards">';
        m.forEach(function (x) { h += '<div class="card metric"><p>' + x[0] + '</p><b>' + x[1] + '</b><p>' + x[2] + '</p>' + (x[3] || '') + '</div>'; });
        var by = {};
        items.forEach(function (it) { by[it.st] = (by[it.st] || 0) + 1; });
        h += '<div class="card metric"><p>Estado de los elementos</p><b>' + fmt(items.length) + '</b><p>' + Object.keys(STL).filter(function (k) { return by[k]; }).map(function (k) { return STL[k] + ' ' + by[k]; }).join(' · ') + '</p>' +
            bar(Object.keys(STL).map(function (k) { return [by[k] || 0, STC[k]]; })) + '</div>';
        var full = items.filter(function (it) { return it.t === 'nap' && it.capn && it.used >= it.capn; }).length;
        var few = items.filter(function (it) { return it.t === 'nap' && it.capn && it.used < it.capn && it.capn - it.used <= 2; }).length;
        h += '<div class="card metric"><p>NAPs llenas o casi llenas</p><b>' + full + ' / ' + few + '</b><p>Llenas / con 2 puertos libres o menos</p></div>';
        if (cfg.urls.project) { h += '<div class="card"><h3>Materiales y diagrama</h3><p>Lista de materiales por marca y modelo, diagrama unifilar y detalle de hilos.</p><div class="acts"><a class="btn pri" href="' + cfg.urls.project + '">Abrir</a></div></div>'; }
        return h + '</div></section>';
    }
    function bindReports() { $('b-exp3').onclick = function (ev) { ev.stopPropagation(); expMenu(this); }; }

    /* ---------------- aviso ---------------- */
    var tt = null;
    function toast(msg, err) {
        var t = $('toast');
        t.textContent = msg; t.className = err ? 'err' : ''; t.style.display = 'block';
        clearTimeout(tt); tt = setTimeout(function () { t.style.display = 'none'; }, err ? 6000 : 3800);
    }

    /* ---------------- inicio ---------------- */
    frame();
    var first = (location.hash || '#resumen').slice(1);
    load().then(function () { autoCollapse(); go(secDef(first)[0] === first ? first : 'resumen', true); })
        .catch(function (e) { $('rows').innerHTML = '<div class="empty">' + esc(e.message) + '</div>'; });
    window.__ftthDash = { state: function () { return { section: section, items: items.length, selected: selected && selected.id }; }, go: go, exportAs: exportAs };
})();
