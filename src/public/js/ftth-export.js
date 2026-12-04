/* Portal KN 2.27 · Exportar la red FTTH en el navegador: KML, KMZ (zip), CSV y PDF. Sin librerías externas.
 * window.FtthExport.kml(doc) → texto · .kmz(doc) → bytes · .csv(rows) → texto · .pdf(opts) → documento · .download(nombre, mime, bytes|texto)
 * doc = { name, points: [{name, desc, lat, lng, color, folder, data:{}}], lines: [{name, desc, coords:[[lat,lng],…], color, width, folder}],
 *         polygons: [{name, rings:[[[lat,lng],…]], color, folder}] } */
(function () {
    'use strict';

    function xml(s) { return String(s === null || s === undefined ? '' : s).replace(/[<>&"']/g, function (c) { return { '<': '&lt;', '>': '&gt;', '&': '&amp;', '"': '&quot;', "'": '&apos;' }[c]; }); }
    function kmlColor(hex, alpha) {
        var h = String(hex || '#888888').replace('#', '');
        if (h.length === 3) { h = h[0] + h[0] + h[1] + h[1] + h[2] + h[2]; }
        return (alpha || 'ff') + h.substr(4, 2) + h.substr(2, 2) + h.substr(0, 2);
    }
    function fx(n) { return Number(n).toFixed(7); }

    function kml(doc) {
        var styles = {}, folders = {}, order = [];
        function folder(name) { name = name || 'Elementos'; if (!folders[name]) { folders[name] = []; order.push(name); } return folders[name]; }
        function style(kind, color, width) {
            var id = kind + '-' + String(color || '#888').replace('#', '') + (width ? '-' + width : '');
            if (!styles[id]) {
                styles[id] = kind === 'p'
                    ? '<Style id="' + id + '"><IconStyle><color>' + kmlColor(color) + '</color><scale>0.9</scale><Icon><href>http://maps.google.com/mapfiles/kml/shapes/placemark_circle.png</href></Icon></IconStyle><LabelStyle><scale>0.75</scale></LabelStyle></Style>'
                    : kind === 'l'
                        ? '<Style id="' + id + '"><LineStyle><color>' + kmlColor(color) + '</color><width>' + (width || 3) + '</width></LineStyle></Style>'
                        : '<Style id="' + id + '"><LineStyle><color>' + kmlColor(color) + '</color><width>2</width></LineStyle><PolyStyle><color>' + kmlColor(color, '40') + '</color></PolyStyle></Style>';
            }
            return id;
        }
        function ext(data) {
            if (!data) { return ''; }
            var k = Object.keys(data).filter(function (x) { return data[x] !== null && data[x] !== undefined && data[x] !== ''; });
            return k.length ? '<ExtendedData>' + k.map(function (x) { return '<Data name="' + xml(x) + '"><value>' + xml(data[x]) + '</value></Data>'; }).join('') + '</ExtendedData>' : '';
        }
        (doc.polygons || []).forEach(function (p) {
            var rings = (p.rings || []).filter(function (r) { return r && r.length > 2; });
            if (!rings.length) { return; }
            function ring(r) { var c = r.map(function (q) { return fx(q[1]) + ',' + fx(q[0]) + ',0'; }); c.push(c[0]); return '<LinearRing><coordinates>' + c.join(' ') + '</coordinates></LinearRing>'; }
            folder(p.folder || 'Zonas').push('<Placemark><name>' + xml(p.name) + '</name><styleUrl>#' + style('z', p.color) + '</styleUrl><Polygon><outerBoundaryIs>' + ring(rings[0]) +
                '</outerBoundaryIs>' + rings.slice(1).map(function (r) { return '<innerBoundaryIs>' + ring(r) + '</innerBoundaryIs>'; }).join('') + '</Polygon></Placemark>');
        });
        (doc.lines || []).forEach(function (l) {
            if (!l.coords || l.coords.length < 2) { return; }
            folder(l.folder || 'Fibras').push('<Placemark><name>' + xml(l.name) + '</name>' + (l.desc ? '<description>' + xml(l.desc) + '</description>' : '') +
                '<styleUrl>#' + style('l', l.color, l.width) + '</styleUrl>' + ext(l.data) + '<LineString><tessellate>1</tessellate><coordinates>' +
                l.coords.map(function (q) { return fx(q[1]) + ',' + fx(q[0]) + ',0'; }).join(' ') + '</coordinates></LineString></Placemark>');
        });
        (doc.points || []).forEach(function (p) {
            folder(p.folder || 'Elementos').push('<Placemark><name>' + xml(p.name) + '</name>' + (p.desc ? '<description>' + xml(p.desc) + '</description>' : '') +
                '<styleUrl>#' + style('p', p.color) + '</styleUrl>' + ext(p.data) + '<Point><coordinates>' + fx(p.lng) + ',' + fx(p.lat) + ',0</coordinates></Point></Placemark>');
        });
        var k = '<?xml version="1.0" encoding="UTF-8"?>\n<kml xmlns="http://www.opengis.net/kml/2.2">\n<Document>\n<name>' + xml(doc.name || 'Red FTTH') + '</name>\n';
        Object.keys(styles).forEach(function (id) { k += styles[id] + '\n'; });
        order.forEach(function (f) { k += '<Folder><name>' + xml(f) + '</name>\n' + folders[f].join('\n') + '\n</Folder>\n'; });
        return k + '</Document>\n</kml>\n';
    }

    /* ---------------- zip sin compresión (KMZ) ---------------- */
    var CRC = (function () { var t = [], c, n, k; for (n = 0; n < 256; n++) { c = n; for (k = 0; k < 8; k++) { c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1; } t[n] = c >>> 0; } return t; })();
    function crc32(b) { var c = 0xFFFFFFFF; for (var i = 0; i < b.length; i++) { c = CRC[(c ^ b[i]) & 0xFF] ^ (c >>> 8); } return (c ^ 0xFFFFFFFF) >>> 0; }
    function zip(files) {
        var enc = new TextEncoder(), parts = [], central = [], offset = 0, d = new Date();
        var time = (d.getHours() << 11) | (d.getMinutes() << 5) | (d.getSeconds() >> 1);
        var date = ((d.getFullYear() - 1980) << 9) | ((d.getMonth() + 1) << 5) | d.getDate();
        files.forEach(function (f) {
            var name = enc.encode(f.name), data = typeof f.data === 'string' ? enc.encode(f.data) : f.data, crc = crc32(data);
            var h = new DataView(new ArrayBuffer(30));
            h.setUint32(0, 0x04034b50, true); h.setUint16(4, 20, true); h.setUint16(6, 0x0800, true); h.setUint16(8, 0, true);
            h.setUint16(10, time, true); h.setUint16(12, date, true); h.setUint32(14, crc, true); h.setUint32(18, data.length, true);
            h.setUint32(22, data.length, true); h.setUint16(26, name.length, true); h.setUint16(28, 0, true);
            parts.push(new Uint8Array(h.buffer), name, data);
            var c = new DataView(new ArrayBuffer(46));
            c.setUint32(0, 0x02014b50, true); c.setUint16(4, 20, true); c.setUint16(6, 20, true); c.setUint16(8, 0x0800, true); c.setUint16(10, 0, true);
            c.setUint16(12, time, true); c.setUint16(14, date, true); c.setUint32(16, crc, true); c.setUint32(20, data.length, true); c.setUint32(24, data.length, true);
            c.setUint16(28, name.length, true); c.setUint32(38, 0, true); c.setUint32(42, offset, true);
            central.push(new Uint8Array(c.buffer), name);
            offset += 30 + name.length + data.length;
        });
        var csize = central.reduce(function (s, p) { return s + p.length; }, 0);
        var e = new DataView(new ArrayBuffer(22));
        e.setUint32(0, 0x06054b50, true); e.setUint16(8, files.length, true); e.setUint16(10, files.length, true);
        e.setUint32(12, csize, true); e.setUint32(16, offset, true);
        return concat(parts.concat(central, [new Uint8Array(e.buffer)]));
    }
    function concat(all) {
        var out = new Uint8Array(all.reduce(function (s, p) { return s + p.length; }, 0)), pos = 0;
        all.forEach(function (p) { out.set(p, pos); pos += p.length; });
        return out;
    }
    function kmz(doc) { return zip([{ name: 'doc.kml', data: kml(doc) }]); }

    function csv(rows) {
        return '﻿' + rows.map(function (r) {
            return r.map(function (v) { v = v === null || v === undefined ? '' : String(v); return /[",;\n\r]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; }).join(',');
        }).join('\r\n') + '\r\n';
    }

    /* ---------------- PDF (Helvetica, WinAnsi) ----------------
     * var p = FtthExport.pdf({landscape:true}); p.text(x, y, 'Hola', {size:10, bold:true, color:'#0b2545'}); p.rect(x,y,w,h,{fill:'#eee'});
     * p.line(x1,y1,x2,y2,{color, width}); p.poly([[x,y],…], {color, width}); p.circle(x,y,r,{fill}); p.table(cols, rows, opts); p.addPage();
     * Coordenadas en puntos desde la esquina superior izquierda. */
    var WIN = { 0x20AC: 128, 0x201A: 130, 0x0192: 131, 0x201E: 132, 0x2026: 133, 0x2020: 134, 0x2021: 135, 0x02C6: 136, 0x2030: 137, 0x0160: 138, 0x2039: 139,
        0x0152: 140, 0x017D: 142, 0x2018: 145, 0x2019: 146, 0x201C: 147, 0x201D: 148, 0x2022: 149, 0x2013: 150, 0x2014: 151, 0x02DC: 152, 0x2122: 153,
        0x0161: 154, 0x203A: 155, 0x0153: 156, 0x017E: 158, 0x0178: 159 };
    function winAnsi(s) {
        var out = '';
        s = String(s === null || s === undefined ? '' : s);
        for (var i = 0; i < s.length; i++) {
            var c = s.charCodeAt(i), b = c < 128 || (c >= 160 && c <= 255) ? c : (WIN[c] || (c === 0x2192 ? 62 : 63));
            if (c === 0x2192) { out += '->'; continue; }
            if (b === 40 || b === 41 || b === 92) { out += '\\' + String.fromCharCode(b); } else if (b < 32) { out += ' '; } else { out += String.fromCharCode(b); }
        }
        return out;
    }
    function rgb(hex) {
        var h = String(hex || '#000000').replace('#', '');
        if (h.length === 3) { h = h[0] + h[0] + h[1] + h[1] + h[2] + h[2]; }
        return [parseInt(h.substr(0, 2), 16) / 255, parseInt(h.substr(2, 2), 16) / 255, parseInt(h.substr(4, 2), 16) / 255].map(function (v) { return v.toFixed(3); }).join(' ');
    }
    // anchos de Helvetica (1/1000) para ASCII 32–126; el resto ~ 556
    var HW = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];
    function width(s, size, bold) {
        var w = 0;
        s = String(s || '');
        for (var i = 0; i < s.length; i++) { var c = s.charCodeAt(i); w += (c >= 32 && c <= 126 ? HW[c - 32] : 556) * (bold ? 1.06 : 1); }
        return w * size / 1000;
    }
    function fit(s, max, size, bold) {
        s = String(s === null || s === undefined ? '' : s);
        if (width(s, size, bold) <= max) { return s; }
        while (s.length > 1 && width(s + '…', size, bold) > max) { s = s.slice(0, -1); }
        return s + '…';
    }

    function pdf(opts) {
        opts = opts || {};
        var W = opts.landscape ? 842 : 595, H = opts.landscape ? 595 : 842, M = opts.margin || 36;
        var pages = [], cur = null, footer = opts.footer || '';
        var api = {
            W: W, H: H, M: M, y: M,
            addPage: function () { cur = []; pages.push(cur); api.y = M; if (opts.onPage) { opts.onPage(api, pages.length); } return api; },
            text: function (x, y, s, o) {
                o = o || {};
                var size = o.size || 10, str = o.max ? fit(s, o.max, size, o.bold) : String(s === null || s === undefined ? '' : s);
                if (o.align === 'right') { x -= width(str, size, o.bold); } else if (o.align === 'center') { x -= width(str, size, o.bold) / 2; }
                cur.push('BT /' + (o.bold ? 'F2' : 'F1') + ' ' + size + ' Tf ' + rgb(o.color || '#1d2433') + ' rg ' + x.toFixed(2) + ' ' + (H - y - size * 0.8).toFixed(2) + ' Td (' + winAnsi(str) + ') Tj ET');
                return api;
            },
            rect: function (x, y, w, h, o) {
                o = o || {};
                var op = o.fill && o.stroke ? 'B' : (o.fill ? 'f' : 'S');
                cur.push((o.fill ? rgb(o.fill) + ' rg ' : '') + (o.stroke ? rgb(o.stroke) + ' RG ' + (o.width || 0.6) + ' w ' : '') + x.toFixed(2) + ' ' + (H - y - h).toFixed(2) + ' ' + w.toFixed(2) + ' ' + h.toFixed(2) + ' re ' + op);
                return api;
            },
            line: function (x1, y1, x2, y2, o) { return api.poly([[x1, y1], [x2, y2]], o); },
            poly: function (pts, o) {
                o = o || {};
                if (pts.length < 2) { return api; }
                var s = rgb(o.color || '#000') + ' RG ' + (o.width || 1) + ' w 1 J 1 j ' + (o.dash ? '[' + o.dash.join(' ') + '] 0 d ' : '[] 0 d ');
                pts.forEach(function (p, i) { s += p[0].toFixed(2) + ' ' + (H - p[1]).toFixed(2) + (i ? ' l ' : ' m '); });
                cur.push(s + 'S');
                return api;
            },
            circle: function (x, y, r, o) {
                o = o || {};
                var k = 0.5523 * r, yy = H - y;
                cur.push((o.fill ? rgb(o.fill) + ' rg ' : '') + (o.stroke ? rgb(o.stroke) + ' RG ' + (o.width || 0.8) + ' w ' : '') +
                    (x + r) + ' ' + yy + ' m ' + (x + r) + ' ' + (yy + k) + ' ' + (x + k) + ' ' + (yy + r) + ' ' + x + ' ' + (yy + r) + ' c ' +
                    (x - k) + ' ' + (yy + r) + ' ' + (x - r) + ' ' + (yy + k) + ' ' + (x - r) + ' ' + yy + ' c ' +
                    (x - r) + ' ' + (yy - k) + ' ' + (x - k) + ' ' + (yy - r) + ' ' + x + ' ' + (yy - r) + ' c ' +
                    (x + k) + ' ' + (yy - r) + ' ' + (x + r) + ' ' + (yy - k) + ' ' + (x + r) + ' ' + yy + ' c ' + (o.fill && o.stroke ? 'B' : (o.fill ? 'f' : 'S')));
                return api;
            },
            /** Tabla con encabezado repetido en cada página. cols: [{t:'Título', w:80, align}], rows: [[…]] */
            table: function (cols, rows, o) {
                o = o || {};
                var size = o.size || 8, rh = o.rowHeight || 15, x0 = o.x || M, head = o.head || '#0b3a7e';
                function header() {
                    var x = x0;
                    api.rect(x0, api.y, cols.reduce(function (s, c) { return s + c.w; }, 0), rh + 2, { fill: head });
                    cols.forEach(function (c) { api.text(c.align === 'right' ? x + c.w - 4 : x + 4, api.y + 4, c.t, { size: size, bold: true, color: '#ffffff', max: c.w - 8, align: c.align }); x += c.w; });
                    api.y += rh + 2;
                }
                header();
                rows.forEach(function (r, i) {
                    if (api.y + rh > H - M - 14) { api.addPage(); header(); }
                    var x = x0;
                    if (i % 2) { api.rect(x0, api.y, cols.reduce(function (s, c) { return s + c.w; }, 0), rh, { fill: '#f2f5fa' }); }
                    cols.forEach(function (c, j) {
                        var v = r[j], color = null;
                        if (v && typeof v === 'object') { color = v.color; v = v.text; }
                        api.text(c.align === 'right' ? x + c.w - 4 : x + 4, api.y + 3.5, v, { size: size, max: c.w - 8, align: c.align, color: color || '#1d2433', bold: !!(color) });
                        x += c.w;
                    });
                    api.y += rh;
                });
                api.y += 6;
                return api;
            },
            bytes: function () {
                var enc = function (s) { var b = new Uint8Array(s.length); for (var i = 0; i < s.length; i++) { b[i] = s.charCodeAt(i) & 255; } return b; };
                var objs = [], n = pages.length;
                objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
                var kids = [];
                for (var i = 0; i < n; i++) { kids.push((5 + i * 2) + ' 0 R'); }
                objs[2] = '<< /Type /Pages /Kids [' + kids.join(' ') + '] /Count ' + n + ' >>';
                objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
                objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
                pages.forEach(function (ops, i) {
                    var foot = footer ? 'BT /F1 7 Tf 0.45 0.5 0.6 rg ' + M + ' 18 Td (' + winAnsi(footer) + ') Tj ET BT /F1 7 Tf ' + (W - M - 40) + ' 18 Td (' + winAnsi('Página ' + (i + 1) + ' de ' + n) + ') Tj ET' : '';
                    var content = ops.join('\n') + '\n' + foot;
                    objs[5 + i * 2] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' + W + ' ' + H + '] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' + (6 + i * 2) + ' 0 R >>';
                    objs[6 + i * 2] = '<< /Length ' + content.length + ' >>\nstream\n' + content + '\nendstream';
                });
                var out = '%PDF-1.4\n%âãÏÓ\n', offs = [];
                for (var j = 1; j < objs.length; j++) { offs[j] = out.length; out += j + ' 0 obj\n' + objs[j] + '\nendobj\n'; }
                var xref = out.length;
                out += 'xref\n0 ' + objs.length + '\n0000000000 65535 f \n';
                for (var q = 1; q < objs.length; q++) { out += ('0000000000' + offs[q]).slice(-10) + ' 00000 n \n'; }
                out += 'trailer\n<< /Size ' + objs.length + ' /Root 1 0 R >>\nstartxref\n' + xref + '\n%%EOF\n';
                return enc(out);
            },
            fit: fit, width: width
        };
        api.addPage();
        return api;
    }

    /** Dibuja puntos y líneas (lat/lng) dentro de un recuadro del PDF, como un croquis. */
    function sketch(p, box, lines, points) {
        var all = [];
        lines.forEach(function (l) { (l.coords || []).forEach(function (c) { all.push(c); }); });
        points.forEach(function (q) { all.push([q.lat, q.lng]); });
        p.rect(box.x, box.y, box.w, box.h, { fill: '#f7f9fc', stroke: '#c9d3e3' });
        if (!all.length) { p.text(box.x + box.w / 2, box.y + box.h / 2, 'Sin coordenadas', { align: 'center', color: '#6b7280' }); return; }
        var minLat = Infinity, maxLat = -Infinity, minLng = Infinity, maxLng = -Infinity;
        all.forEach(function (c) { minLat = Math.min(minLat, c[0]); maxLat = Math.max(maxLat, c[0]); minLng = Math.min(minLng, c[1]); maxLng = Math.max(maxLng, c[1]); });
        var kx = Math.cos((minLat + maxLat) / 2 * Math.PI / 180), dx = Math.max((maxLng - minLng) * kx, 1e-6), dy = Math.max(maxLat - minLat, 1e-6);
        var pad = 18, s = Math.min((box.w - 2 * pad) / dx, (box.h - 2 * pad) / dy);
        var ox = box.x + (box.w - dx * s) / 2, oy = box.y + (box.h - dy * s) / 2;
        function xy(c) { return [ox + (c[1] - minLng) * kx * s, oy + (maxLat - c[0]) * s]; }
        lines.forEach(function (l) { p.poly((l.coords || []).map(xy), { color: l.color || '#e53935', width: l.width || 1.6, dash: l.dash }); });
        points.forEach(function (q) {
            var c = xy([q.lat, q.lng]);
            p.circle(c[0], c[1], 3.2, { fill: q.color || '#1e88e5', stroke: '#ffffff', width: 0.6 });
            if (q.name) { p.text(c[0] + 5, c[1] - 4, q.name, { size: 6.5, bold: true, color: '#1d2433' }); }
        });
        // escala
        var meters = dx * s > 0 ? (111320 * dx) / (dx * s) * 60 : 0;
        if (meters) { p.line(box.x + 10, box.y + box.h - 10, box.x + 70, box.y + box.h - 10, { color: '#37474f', width: 1.2 }); p.text(box.x + 74, box.y + box.h - 14, Math.round(meters) + ' m', { size: 6.5, color: '#37474f' }); }
    }

    function b64(bytes) { var s = ''; for (var i = 0; i < bytes.length; i += 0x8000) { s += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000)); } return btoa(s); }
    /** En la app Kamsys Agents se guarda con su puente (Descargas + Compartir); en el navegador, descarga normal. */
    function download(name, mime, data) {
        var bytes = typeof data === 'string' ? new TextEncoder().encode(data) : data;
        if (window.KamsysAgent) {
            if (typeof window.KamsysAgent.saveFile !== 'function' && typeof window.KamsysAgent.saveFile !== 'object') {
                return 'Actualice Kamsys Agents (1.11 o superior) para exportar archivos desde la app.';
            }
            window.KamsysAgent.saveFile(name, mime, b64(bytes));
            return null;
        }
        var url = URL.createObjectURL(new Blob([bytes], { type: mime }));
        var a = document.createElement('a');
        a.href = url; a.download = name; document.body.appendChild(a); a.click(); a.remove();
        setTimeout(function () { URL.revokeObjectURL(url); }, 4000);
        return null;
    }
    var MIME = { kml: 'application/vnd.google-earth.kml+xml', kmz: 'application/vnd.google-earth.kmz', csv: 'text/csv', pdf: 'application/pdf' };
    function stamp(d) { d = d || new Date(); function p(n) { return ('0' + n).slice(-2); } return d.getFullYear() + p(d.getMonth() + 1) + p(d.getDate()) + '-' + p(d.getHours()) + p(d.getMinutes()); }

    window.FtthExport = { kml: kml, kmz: kmz, zip: zip, crc32: crc32, csv: csv, pdf: pdf, sketch: sketch, download: download, MIME: MIME, stamp: stamp };
})();
