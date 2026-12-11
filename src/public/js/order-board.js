/* 2.34 · Tablero en vivo: órdenes en ejecución y posición de los técnicos (cada 30 s). */
(() => {
    const url = document.currentScript?.dataset.url;
    const el = document.getElementById('board-map');
    if (!url || !el || !window.L) return;
    const map = L.map(el).setView([parseFloat(el.dataset.lat), parseFloat(el.dataset.lng)], 13);
    L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19, attribution: '© Esri' }).addTo(map);
    const layer = L.featureGroup().addTo(map);
    const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    const color = o => o.overdue ? '#e30613' : ({ assigned: '#9aa3b5', en_route: '#d69e2e', in_progress: '#173d91' }[o.status] || '#9aa3b5');
    const markers = {};
    let fitted = false;
    const dur = m => m == null ? '' : (m >= 60 ? Math.floor(m / 60) + ' h ' + (m % 60) + ' min' : m + ' min');

    async function load() {
        let d;
        try { const r = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }); if (!r.ok) return; d = await r.json(); } catch (e) { return; }
        document.getElementById('board-at').textContent = 'actualizado ' + d.at;
        Object.entries(d.counts).forEach(([k, v]) => { const b = document.getElementById('c-' + k); if (b) b.textContent = v; });
        layer.clearLayers();
        const orderPos = {};
        d.orders.forEach(o => {
            if (o.lat == null || o.lng == null) return;
            orderPos[o.id] = [o.lat, o.lng];
            const m = L.circleMarker([o.lat, o.lng], { radius: 9, color: '#fff', weight: 2, fillColor: color(o), fillOpacity: 1 })
                .bindPopup(`<b>${esc(o.code)}</b> · ${esc(o.client)}<br>${esc(o.status_label)}${o.overdue ? ' · 🚩 vencida' : ''}${o.unstarted ? ' · ⏰ sin salir' : ''}<br>${esc(o.crew || '')}<br><a href="${esc(o.url)}">Abrir orden</a>`);
            m.addTo(layer); markers['o' + o.id] = m;
        });
        d.technicians.forEach(t => {
            const icon = L.divIcon({ className: '', html: `<span class="tech-pin" style="background:${t.overdue ? '#e30613' : (t.state === 'en_route' ? '#d69e2e' : (t.state === 'in_progress' ? '#173d91' : '#4a5568'))}">👷 ${esc(t.name.split(' ')[0])}</span>`, iconAnchor: [20, 12] });
            const m = L.marker([t.lat, t.lng], { icon }).bindPopup(`<b>${esc(t.name)}</b><br>Ubicación de las ${esc(t.at)} (hace ${t.ago} min)${t.acc ? ' · ±' + t.acc + ' m' : ''}<br>${t.order_code ? 'Orden ' + esc(t.order_code) : 'Sin orden en curso'}`);
            m.addTo(layer); markers['t' + t.id] = m;
            if (t.order_id && orderPos[t.order_id]) L.polyline([[t.lat, t.lng], orderPos[t.order_id]], { color: t.overdue ? '#e30613' : '#173d91', weight: 2, dashArray: '6 6' }).addTo(layer);
        });
        if (!fitted && layer.getLayers().length) { map.fitBounds(layer.getBounds().pad(0.2), { maxZoom: 15 }); fitted = true; }

        const list = document.getElementById('board-list');
        list.innerHTML = d.orders.length ? d.orders.map(o => `<div class="item" data-id="${o.id}">
            <div style="display:flex;justify-content:space-between;gap:6px"><b><span class="dot" style="background:${color(o)}"></span>${esc(o.code)}</b>
                <span class="small">${o.overdue ? '<b style="color:#e30613">🚩 Vencida</b>' : (o.unstarted ? '<b style="color:#b7791f">⏰ Sin salir</b>' : esc(o.status_label))}</span></div>
            <div style="font-weight:600">${esc(o.client)}</div>
            <div class="small muted">${esc(o.type || '')}${o.address ? ' · ' + esc(o.address) : ''}</div>
            <div class="small">👷 ${esc(o.crew || '—')}</div>
            <div class="small muted">${esc(o.status_label)} hace ${dur(o.minutes)}${o.due ? ' · vence ' + esc(o.due) + (o.due_minutes != null && o.due_minutes >= 0 ? ' (quedan ' + dur(o.due_minutes) + ')' : '') : ' · el plazo empieza al salir'}
                ${o.lat == null ? ' · sin coordenadas' : ''} · <a href="${esc(o.url)}">abrir</a></div></div>`).join('')
            : '<p class="muted" style="padding:12px">No hay órdenes en ejecución.</p>';
        if (!d.locations) list.insertAdjacentHTML('afterbegin', '<p class="muted small" style="padding:8px 12px;margin:0">Su usuario no tiene permiso para ver la ubicación de los técnicos.</p>');
        list.querySelectorAll('.item').forEach(it => it.addEventListener('click', e => {
            if (e.target.tagName === 'A') return;
            const m = markers['o' + it.dataset.id];
            if (m) { map.setView(m.getLatLng(), 16); m.openPopup(); }
        }));
    }
    document.getElementById('board-full')?.addEventListener('click', () => {
        const b = document.getElementById('board');
        b.classList.toggle('full');
        if (b.classList.contains('full') && document.documentElement.requestFullscreen) document.documentElement.requestFullscreen().catch(() => {});
        else if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
        setTimeout(() => map.invalidateSize(), 250);
    });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') { document.getElementById('board')?.classList.remove('full'); setTimeout(() => map.invalidateSize(), 250); } });
    load();
    setInterval(load, 30000);
})();
