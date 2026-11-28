/* 2.15 · Recorrido del técnico: mapa, reproducción por tiempo y video de la trayectoria (sin servidor: se graba en el navegador). */
(function () {
    'use strict';
    var data = JSON.parse(document.getElementById('rv-data').textContent);
    var pts = data.points, stops = data.stops;
    if (!pts.length) return;

    var STREETS = 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}';
    var SAT = 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}';
    var map = L.map('rv-map', { preferCanvas: true });
    var streets = L.tileLayer(STREETS, { maxZoom: 19, maxNativeZoom: 19, attribution: 'Esri' }).addTo(map);
    var sat = L.tileLayer(SAT, { maxZoom: 19, maxNativeZoom: 19, attribution: 'Esri' });
    L.control.layers({ 'Calles': streets, 'Satélite': sat }).addTo(map);

    var latlngs = pts.map(function (p) { return [p.lat, p.lng]; });
    var line = L.polyline(latlngs, { color: '#1f6fe5', weight: 4, opacity: .85 }).addTo(map);
    map.fitBounds(line.getBounds(), { padding: [30, 30] });

    function hm(iso) {
        var d = new Date(iso);
        return d.toLocaleTimeString('es-DO', { hour: '2-digit', minute: '2-digit', hour12: true, timeZone: 'America/Santo_Domingo' });
    }
    function dur(m) { return m >= 60 ? Math.floor(m / 60) + ' h ' + (m % 60) + ' min' : m + ' min'; }

    L.circleMarker(latlngs[0], { radius: 7, color: '#fff', weight: 2, fillColor: '#16a34a', fillOpacity: 1 }).addTo(map).bindTooltip('Inicio ' + hm(pts[0].t));
    L.circleMarker(latlngs[latlngs.length - 1], { radius: 7, color: '#fff', weight: 2, fillColor: '#111827', fillOpacity: 1 }).addTo(map)
        .bindTooltip('Fin ' + hm(pts[pts.length - 1].t));
    pts.forEach(function (p) {
        if (p.src === 'step') {
            L.circleMarker([p.lat, p.lng], { radius: 4, color: '#7c3aed', weight: 1, fillOpacity: .9 }).addTo(map)
                .bindTooltip(hm(p.t) + ' · ' + (p.step || 'paso') + (p.order ? ' · ' + p.order : ''));
        }
    });
    var stopMarkers = {};
    stops.forEach(function (s) {
        var icon = L.divIcon({ className: '', iconSize: [26, 26], iconAnchor: [13, 13],
            html: '<div style="width:26px;height:26px;border-radius:50%;background:#c0392b;color:#fff;font:700 12px/26px sans-serif;text-align:center;border:2px solid #fff;box-shadow:0 1px 4px rgba(0,0,0,.4)">' + s.n + '</div>' });
        stopMarkers[s.n] = L.marker([s.lat, s.lng], { icon: icon }).addTo(map)
            .bindPopup('<b>Parada ' + s.n + '</b><br>' + hm(s.from) + ' – ' + hm(s.to) + '<br>' + dur(s.minutes) + (s.orders.length ? '<br>Órdenes: ' + s.orders.join(', ') : ''));
    });
    document.querySelectorAll('.rv-stop').forEach(function (el) {
        el.addEventListener('click', function () {
            var m = stopMarkers[el.getAttribute('data-n')];
            if (m) { map.flyTo(m.getLatLng(), 17); m.openPopup(); }
        });
    });

    /* ---------- reproducción por tiempo ---------- */
    var t0 = pts[0].ts, t1 = pts[pts.length - 1].ts, span = Math.max(1, t1 - t0);
    var cursor = L.circleMarker(latlngs[0], { radius: 8, color: '#fff', weight: 3, fillColor: '#f59e0b', fillOpacity: 1 }).addTo(map);
    var trail = L.polyline([], { color: '#f59e0b', weight: 5 }).addTo(map);
    var slider = document.getElementById('rv-slider'), clock = document.getElementById('rv-clock');
    var playBtn = document.getElementById('rv-play'), speedSel = document.getElementById('rv-speed');

    function positionAt(ts) {
        if (ts <= t0) return { i: 0, ll: latlngs[0] };
        for (var i = 1; i < pts.length; i++) {
            if (pts[i].ts >= ts) {
                var a = pts[i - 1], b = pts[i], f = (ts - a.ts) / Math.max(1, b.ts - a.ts);
                return { i: i, ll: [a.lat + (b.lat - a.lat) * f, a.lng + (b.lng - a.lng) * f] };
            }
        }
        return { i: pts.length - 1, ll: latlngs[latlngs.length - 1] };
    }
    function show(ts) {
        var p = positionAt(ts);
        cursor.setLatLng(p.ll);
        trail.setLatLngs(latlngs.slice(0, p.i).concat([p.ll]));
        clock.textContent = new Date(ts * 1000).toLocaleString('es-DO', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', hour12: true, timeZone: 'America/Santo_Domingo' });
        slider.value = Math.round((ts - t0) / span * 1000);
    }
    var playing = false, now = t0, last = null;
    function frame(stamp) {
        if (!playing) return;
        if (last !== null) now += (stamp - last) / 1000 * parseInt(speedSel.value, 10);
        last = stamp;
        if (now >= t1) { now = t1; playing = false; playBtn.textContent = '▶ Reproducir'; }
        show(now);
        if (playing) requestAnimationFrame(frame);
    }
    playBtn.addEventListener('click', function () {
        playing = !playing;
        playBtn.textContent = playing ? '❚❚ Pausa' : '▶ Reproducir';
        if (playing) { if (now >= t1) now = t0; last = null; requestAnimationFrame(frame); }
    });
    slider.addEventListener('input', function () { now = t0 + span * slider.value / 1000; show(now); });
    show(t0);

    /* ---------- video de la trayectoria ---------- */
    var videoBtn = document.getElementById('rv-video');
    if (!videoBtn) return;
    var W = 1280, H = 720, PAD = 70, SECONDS = 16, FPS = 30;

    function world(lat, lng, z) {
        var s = 256 * Math.pow(2, z), sin = Math.sin(lat * Math.PI / 180);
        return { x: (lng + 180) / 360 * s, y: (0.5 - Math.log((1 + sin) / (1 - sin)) / (4 * Math.PI)) * s };
    }
    function pickZoom() {
        var minLat = Infinity, maxLat = -Infinity, minLng = Infinity, maxLng = -Infinity;
        pts.forEach(function (p) { minLat = Math.min(minLat, p.lat); maxLat = Math.max(maxLat, p.lat); minLng = Math.min(minLng, p.lng); maxLng = Math.max(maxLng, p.lng); });
        for (var z = 18; z >= 3; z--) {
            var a = world(maxLat, minLng, z), b = world(minLat, maxLng, z);
            if (b.x - a.x <= W - 2 * PAD && b.y - a.y <= H - 2 * PAD - 60) {
                return { z: z, cx: (a.x + b.x) / 2, cy: (a.y + b.y) / 2 };
            }
        }
        var c = world((minLat + maxLat) / 2, (minLng + maxLng) / 2, 3);
        return { z: 3, cx: c.x, cy: c.y };
    }
    function loadTiles(view) {
        var ox = view.cx - W / 2, oy = view.cy - H / 2 + 30, n = Math.pow(2, view.z), jobs = [];
        for (var tx = Math.floor(ox / 256); tx <= Math.floor((ox + W) / 256); tx++) {
            for (var ty = Math.floor(oy / 256); ty <= Math.floor((oy + H) / 256); ty++) {
                if (ty < 0 || ty >= n) continue;
                (function (tx, ty) {
                    jobs.push(new Promise(function (resolve) {
                        var img = new Image();
                        img.crossOrigin = 'anonymous';   // sin permiso CORS la ficha no carga (y el video sigue sin fondo)
                        img.onload = function () { resolve({ img: img, x: tx * 256 - ox, y: ty * 256 - oy }); };
                        img.onerror = function () { resolve(null); };
                        img.src = STREETS.replace('{z}', view.z).replace('{y}', ty).replace('{x}', ((tx % n) + n) % n);
                    }));
                })(tx, ty);
            }
        }
        return Promise.all(jobs).then(function (tiles) { return { ox: ox, oy: oy, tiles: tiles.filter(Boolean) }; });
    }
    function mime() {
        var list = ['video/mp4;codecs=avc1.42E01E', 'video/mp4', 'video/webm;codecs=vp9', 'video/webm;codecs=vp8', 'video/webm'];
        for (var i = 0; i < list.length; i++) { if (window.MediaRecorder && MediaRecorder.isTypeSupported(list[i])) return list[i]; }
        return null;
    }

    videoBtn.addEventListener('click', function () {
        var type = mime();
        if (!type) { alert('Este navegador no puede grabar video. Use Chrome o Edge actualizados.'); return; }
        videoBtn.disabled = true;
        var label = videoBtn.textContent;
        videoBtn.textContent = 'Preparando…';
        var view = pickZoom();
        loadTiles(view).then(function (base) {
            var canvas = document.createElement('canvas');
            canvas.width = W; canvas.height = H;
            var ctx = canvas.getContext('2d');
            var xy = pts.map(function (p) { var w = world(p.lat, p.lng, view.z); return [w.x - base.ox, w.y - base.oy]; });
            var sxy = stops.map(function (s) { var w = world(s.lat, s.lng, view.z); return [w.x - base.ox, w.y - base.oy]; });
            var total = SECONDS * FPS, f = 0;

            function draw(ts) {
                ctx.fillStyle = '#e5e7eb'; ctx.fillRect(0, 0, W, H);
                base.tiles.forEach(function (t) { ctx.drawImage(t.img, t.x, t.y); });
                // índice del punto según el tiempo
                var i = 0;
                while (i < pts.length - 1 && pts[i + 1].ts <= ts) i++;
                var cur = xy[i];
                if (i < pts.length - 1) {
                    var a = pts[i], b = pts[i + 1], k = (ts - a.ts) / Math.max(1, b.ts - a.ts);
                    cur = [xy[i][0] + (xy[i + 1][0] - xy[i][0]) * k, xy[i][1] + (xy[i + 1][1] - xy[i][1]) * k];
                }
                ctx.lineJoin = 'round'; ctx.lineCap = 'round';
                ctx.strokeStyle = 'rgba(31,111,229,.35)'; ctx.lineWidth = 4;
                ctx.beginPath(); xy.forEach(function (p, j) { j ? ctx.lineTo(p[0], p[1]) : ctx.moveTo(p[0], p[1]); }); ctx.stroke();
                ctx.strokeStyle = '#1f6fe5'; ctx.lineWidth = 6;
                ctx.beginPath(); for (var j = 0; j <= i; j++) { j ? ctx.lineTo(xy[j][0], xy[j][1]) : ctx.moveTo(xy[j][0], xy[j][1]); } ctx.lineTo(cur[0], cur[1]); ctx.stroke();
                stops.forEach(function (s, n) {
                    if (new Date(s.from).getTime() / 1000 > ts) return;
                    var p = sxy[n];
                    ctx.fillStyle = '#c0392b'; ctx.strokeStyle = '#fff'; ctx.lineWidth = 3;
                    ctx.beginPath(); ctx.arc(p[0], p[1], 14, 0, 2 * Math.PI); ctx.fill(); ctx.stroke();
                    ctx.fillStyle = '#fff'; ctx.font = 'bold 14px sans-serif'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
                    ctx.fillText(String(s.n), p[0], p[1]);
                    ctx.textAlign = 'left'; ctx.font = 'bold 13px sans-serif';
                    var txt = hm(s.from) + ' · ' + dur(s.minutes), w = ctx.measureText(txt).width;
                    ctx.fillStyle = 'rgba(17,24,39,.85)'; ctx.fillRect(p[0] + 18, p[1] - 11, w + 12, 22);
                    ctx.fillStyle = '#fff'; ctx.fillText(txt, p[0] + 24, p[1]);
                });
                ctx.fillStyle = '#f59e0b'; ctx.strokeStyle = '#fff'; ctx.lineWidth = 4;
                ctx.beginPath(); ctx.arc(cur[0], cur[1], 11, 0, 2 * Math.PI); ctx.fill(); ctx.stroke();
                // franja superior: nombre, fecha y hora
                ctx.fillStyle = 'rgba(17,24,39,.88)'; ctx.fillRect(0, 0, W, 56);
                ctx.fillStyle = '#fff'; ctx.textAlign = 'left'; ctx.textBaseline = 'middle'; ctx.font = 'bold 22px sans-serif';
                ctx.fillText(data.name, 20, 28);
                ctx.textAlign = 'right'; ctx.font = 'bold 26px monospace';
                ctx.fillText(new Date(ts * 1000).toLocaleString('es-DO', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', hour12: true, timeZone: 'America/Santo_Domingo' }), W - 20, 28);
                ctx.textAlign = 'left'; ctx.font = '12px sans-serif'; ctx.fillStyle = 'rgba(17,24,39,.8)';
                ctx.fillText('Mapa: Esri · Portal KN', 12, H - 12);
            }

            draw(t0);
            var stream = canvas.captureStream(FPS);
            var rec = new MediaRecorder(stream, { mimeType: type, videoBitsPerSecond: 4000000 });
            var chunks = [];
            rec.ondataavailable = function (e) { if (e.data && e.data.size) chunks.push(e.data); };
            rec.onstop = function () {
                var blob = new Blob(chunks, { type: type.split(';')[0] });
                var a = document.createElement('a');
                a.href = URL.createObjectURL(blob);
                a.download = data.file + (type.indexOf('mp4') >= 0 ? '.mp4' : '.webm');
                document.body.appendChild(a); a.click(); a.remove();
                setTimeout(function () { URL.revokeObjectURL(a.href); }, 10000);
                videoBtn.disabled = false; videoBtn.textContent = label;
            };
            rec.start(500);
            var timer = setInterval(function () {
                f++;
                // 1 s quieto al inicio y al final; en medio avanza el tiempo
                var k = Math.min(1, Math.max(0, (f - FPS) / (total - 2 * FPS)));
                draw(t0 + span * k);
                videoBtn.textContent = 'Grabando ' + Math.min(100, Math.round(f / total * 100)) + '%';
                if (f >= total) { clearInterval(timer); setTimeout(function () { rec.stop(); }, 300); }
            }, 1000 / FPS);
        });
    });
})();
