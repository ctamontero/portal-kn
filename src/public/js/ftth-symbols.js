/* Portal KN 2.40 · Símbolos FTTH compartidos por los mapas:
 * - iconos propios de caja NAP, caja de empalme (mufa), splitter y caja de distribución;
 * - código de colores de hilos y tubos (TIA-598);
 * - dibujo de un tramo de fibra como un haz de hilos, uno por color, paralelos a la ruta. */
(function () {
    'use strict';
    if (!window.L) { return; }

    var TIA = [
        ['Azul', '#1565c0'], ['Naranja', '#ef6c00'], ['Verde', '#2e7d32'], ['Marrón', '#6d4c41'], ['Gris', '#90a4ae'], ['Blanco', '#f5f5f5'],
        ['Rojo', '#c62828'], ['Negro', '#212121'], ['Amarillo', '#fdd835'], ['Violeta', '#7b1fa2'], ['Rosa', '#f06292'], ['Aguamarina', '#26c6da']
    ];
    var PORT = { ok: '#2e7d32', few: '#f9a825', full: '#c62828', none: '#90a4ae' };

    function color(n) { return TIA[((n - 1) % 12 + 12) % 12]; }
    function perTube(count) { return Math.max(1, Math.min(12, count || 12)); }

    /* ---------------- iconos ---------------- */
    function svg(w, h, body) {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="' + w + '" height="' + h + '" viewBox="0 0 ' + w + ' ' + h + '">' + body + '</svg>';
    }
    // 2.41 · insignia con el color (y número) del hilo que alimenta la caja
    function badge(n, x, y) {
        if (!n) { return ''; }
        var c = color(n)[1], dark = ['#f5f5f5', '#fdd835', '#26c6da', '#90a4ae', '#f06292'].indexOf(c) >= 0;
        return '<circle cx="' + x + '" cy="' + y + '" r="6.2" fill="' + c + '" stroke="#263238" stroke-width="1.2"/>' +
            '<text x="' + x + '" y="' + (y + 2.6) + '" text-anchor="middle" font-family="Arial" font-size="7" font-weight="bold" fill="' + (dark ? '#263238' : '#fff') + '">' + n + '</text>';
    }
    // Caja NAP: caja gris con tapa, borde del color de su ocupación y los puertos abajo.
    function napSvg(state, faded, n) {
        var c = PORT[state] || PORT.none;
        var ports = '';
        for (var i = 0; i < 4; i++) { ports += '<rect x="' + (7 + i * 5) + '" y="18.5" width="3" height="3" rx=".6" fill="#37474f"/>'; }
        return svg(38, 28, '<g opacity="' + (faded ? 0.45 : 1) + '">' +
            '<path d="M16 1v4" stroke="#455a64" stroke-width="2"/>' +
            '<rect x="3" y="5" width="26" height="19" rx="3" fill="#eceff1" stroke="' + c + '" stroke-width="2.6"/>' +
            '<rect x="3" y="5" width="26" height="5" rx="2" fill="' + c + '"/>' +
            '<text x="16" y="16.5" text-anchor="middle" font-family="Arial" font-size="6.5" font-weight="bold" fill="#263238">NAP</text>' + ports + badge(n, 30, 7) + '</g>');
    }
    // Caja de empalme (mufa): cierre cilíndrico con bandas y fibras entrando por ambos lados.
    function spliceSvg(faded) {
        return svg(36, 22, '<g opacity="' + (faded ? 0.45 : 1) + '">' +
            '<path d="M0 11h6M30 11h6M0 8h6M30 14h6" stroke="#455a64" stroke-width="1.6"/>' +
            '<rect x="5" y="3" width="26" height="16" rx="8" fill="#f4511e" stroke="#bf360c" stroke-width="1.6"/>' +
            '<path d="M11 3.6v14.8M25 3.6v14.8" stroke="#ffccbc" stroke-width="1.6"/>' +
            '<text x="18" y="13.6" text-anchor="middle" font-family="Arial" font-size="6.5" font-weight="bold" fill="#fff">E</text></g>');
    }
    // Splitter: un hilo entra y se reparte.
    function splitterSvg(faded, n) {
        return svg(34, 24, '<g opacity="' + (faded ? 0.45 : 1) + '">' +
            '<path d="M3 12h6" stroke="#00695c" stroke-width="2"/>' +
            '<path d="M9 4.5 23 9v6L9 19.5z" fill="#00897b" stroke="#004d40" stroke-width="1.4"/>' +
            '<path d="M23 9.5h3M23 12h3M23 14.5h3" stroke="#004d40" stroke-width="1.4"/>' + badge(n, 27, 6.5) + '</g>');
    }
    // Caja de distribución: como la NAP, en azul y más alta.
    function distSvg(faded) {
        return svg(30, 30, '<g opacity="' + (faded ? 0.45 : 1) + '">' +
            '<rect x="4" y="3" width="22" height="24" rx="3" fill="#e8eaf6" stroke="#3949ab" stroke-width="2.4"/>' +
            '<rect x="4" y="3" width="22" height="5" rx="2" fill="#3949ab"/>' +
            '<text x="15" y="18" text-anchor="middle" font-family="Arial" font-size="6.5" font-weight="bold" fill="#1a237e">CD</text>' +
            '<path d="M9 22h12" stroke="#3949ab" stroke-width="1.4" stroke-dasharray="2 1.5"/></g>');
    }

    /** Icono de Leaflet para el tipo (null si el tipo no tiene icono propio). */
    function icon(type, state, faded, strand) {
        var html, size;
        if (type === 'nap') { html = napSvg(state, faded, strand); size = [38, 28]; }
        else if (type === 'mufa') { html = spliceSvg(faded); size = [36, 22]; }
        else if (type === 'splitter') { html = splitterSvg(faded, strand); size = [34, 24]; }
        else if (type === 'distribucion') { html = distSvg(faded); size = [30, 30]; }
        else { return null; }
        return L.divIcon({ className: 'ftth-sym', html: html, iconSize: size, iconAnchor: [size[0] / 2, size[1] / 2], tooltipAnchor: [0, -size[1] / 2] });
    }

    /* ---------------- haz de hilos ---------------- */
    // Desplaza una línea N píxeles a su derecha (en el zoom actual) y la devuelve en latitud/longitud.
    function offset(map, latlngs, px) {
        if (!px) { return latlngs; }
        var p = latlngs.map(function (ll) { return map.latLngToLayerPoint(ll); });
        var out = [];
        for (var i = 0; i < p.length; i++) {
            var n = [0, 0], k = 0;
            [[p[i - 1], p[i]], [p[i], p[i + 1]]].forEach(function (s) {
                if (!s[0] || !s[1]) { return; }
                var dx = s[1].x - s[0].x, dy = s[1].y - s[0].y, len = Math.sqrt(dx * dx + dy * dy) || 1;
                n[0] += -dy / len; n[1] += dx / len; k++;
            });
            var nl = Math.sqrt(n[0] * n[0] + n[1] * n[1]) || 1;
            var scale = k === 2 ? Math.min(2.5, 1 / Math.max(0.4, nl / 2)) : 1;   // en las curvas el desplazamiento crece (inglete), con tope
            out.push(map.layerPointToLatLng(L.point(p[i].x + n[0] / nl * px * scale, p[i].y + n[1] / nl * px * scale)));
        }
        return out;
    }

    /**
     * Dibuja un tramo como haz de hilos en el grupo `into`. Hasta 24 hilos se dibuja cada hilo; con más, cada tubo.
     * opts: {count, only (número de hilo), statuses ({n: [letra, destino]}), label, onClick}
     */
    function bundle(map, into, latlngs, opts) {
        var count = opts.count || 12;
        var byTube = count > 24;
        var lines = byTube ? Math.ceil(count / perTube(count)) : count;
        var gap = 2.4;
        var start = -((lines - 1) * gap) / 2;
        var made = [];
        if (opts.only) {
            var c = color(((opts.only - 1) % perTube(count)) + 1);
            into.addLayer(L.polyline(latlngs, { color: '#263238', weight: 8, opacity: 0.55, interactive: false }));
            var hi = L.polyline(latlngs, { color: c[1], weight: 5, opacity: 1 });
            hi.bindTooltip(opts.label + ' · hilo ' + opts.only + ' (' + c[0] + ')' + statusText(opts.statuses, opts.only), { sticky: true });
            into.addLayer(hi);
            return [hi];
        }
        into.addLayer(L.polyline(latlngs, { color: '#263238', weight: lines * gap + 3, opacity: 0.45, interactive: false }));
        for (var i = 0; i < lines; i++) {
            var n = i + 1;
            var col = byTube ? color(n) : color(((n - 1) % perTube(count)) + 1);
            var st = !byTube && opts.statuses ? opts.statuses[n] : null;
            var ln = L.polyline(offset(map, latlngs, start + i * gap), {
                color: col[1], weight: 2.2, opacity: st && st[0] === 'd' ? 0.6 : 1, dashArray: st && st[0] === 'd' ? '3 3' : null
            });
            ln.bindTooltip(opts.label + ' · ' + (byTube ? 'tubo ' + n + ' (' + col[0] + ')' : 'hilo ' + n + ' (' + col[0] + ')' + statusText(opts.statuses, n)), { sticky: true });
            if (opts.onClick) { ln.on('click', opts.onClick); }
            into.addLayer(ln);
            made.push(ln);
        }
        return made;
    }
    /** 2.41 · Troncal (feeder): negra con una línea blanca al centro. */
    function feeder(into, latlngs, label) {
        into.addLayer(L.polyline(latlngs, { color: '#111111', weight: 7, opacity: 1, lineCap: 'butt' }));
        var w = L.polyline(latlngs, { color: '#ffffff', weight: 1.6, opacity: 1, lineCap: 'butt' });
        w.bindTooltip(label, { sticky: true });
        into.addLayer(w);
        return w;
    }
    /** 2.41 · El tramo que alimenta un splitter o una NAP va del color de su hilo. */
    function strandLine(into, latlngs, n, label) {
        var c = color(n);
        into.addLayer(L.polyline(latlngs, { color: '#263238', weight: 6.5, opacity: 0.7 }));
        var l = L.polyline(latlngs, { color: c[1], weight: 4, opacity: 1 });
        l.bindTooltip(label + ' · hilo ' + n + ' (' + c[0] + ')', { sticky: true });
        into.addLayer(l);
        return l;
    }
    var STATUS = { f: 'libre', u: 'en uso', r: 'reservado', d: 'dañado' };
    function statusText(statuses, n) {
        var s = statuses && statuses[n];
        if (!s) { return ''; }
        return ' · ' + (STATUS[s[0]] || s[0]) + (s[1] ? ' → ' + s[1] : '');
    }

    window.FtthSymbols = { TIA: TIA, color: color, perTube: perTube, icon: icon, bundle: bundle, feeder: feeder, strandLine: strandLine, offset: offset, PORT: PORT };
})();
