/* 2.34 · Tablero en vivo: órdenes en ejecución y posición de los técnicos (cada 30 s). */
(() => {
    const url = document.currentScript?.dataset.url;
    const el = document.getElementById('board-map');
    if (!url || !el || !window.L) return;
    const map = L.map(el).setView([parseFloat(el.dataset.lat), parseFloat(el.dataset.lng)], 13);
    // 2.37 · calles o satélite (con nombres de calles encima)
    const streets = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19, attribution: '© Esri' }).addTo(map);
    const satellite = L.layerGroup([
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19, attribution: '© Esri, Maxar' }),
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19 }),
        L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Transportation/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19 }),
    ]);
    L.control.layers({ 'Calles': streets, 'Satélite': satellite }, null, { position: 'topright', collapsed: false }).addTo(map);
    const layer = L.featureGroup().addTo(map);
    const selLayer = L.layerGroup().addTo(map);
    let selected = null, last = null;
    const sortSel = document.getElementById('board-sort');
    try { const v = localStorage.getItem('kn-board-sort'); if (v && sortSel) sortSel.value = v; } catch (e) { }
    sortSel?.addEventListener('change', () => { try { localStorage.setItem('kn-board-sort', sortSel.value); } catch (e) { } if (last) render(last); });
    const cmp = (a, b) => String(a ?? '').localeCompare(String(b ?? ''), 'es', { sensitivity: 'base', numeric: true });
    function sorted(list) {
        const by = sortSel ? sortSel.value : 'estado';
        const l = list.slice();
        if (by === 'antiguedad') l.sort((a, b) => (a.opened_ts ?? 0) - (b.opened_ts ?? 0));
        else if (by === 'cliente') l.sort((a, b) => cmp(a.client, b.client));
        else if (by === 'tipo') l.sort((a, b) => cmp(a.type, b.type) || cmp(a.client, b.client));
        else if (by === 'tecnico') l.sort((a, b) => cmp(a.technician, b.technician) || cmp(a.code, b.code));
        else if (by === 'orden') l.sort((a, b) => cmp(a.code, b.code));
        return l;
    }
    // 2.37 · al elegir una orden: se marca el cliente en el mapa y se puede compartir la ubicación
    function shareText(o) { return `${o.client} · ${o.code}${o.address ? '\n' + o.address : ''}\n${o.maps_url}`; }
    function select(o, fly) {
        selected = o.id;
        selLayer.clearLayers();
        if (o.lat != null && o.lng != null) {
            L.marker([o.lat, o.lng], { icon: L.divIcon({ className: '', html: '<span class="sel-pin">📍</span>', iconSize: [30, 30], iconAnchor: [15, 30] }), zIndexOffset: 1000 })
                .bindPopup(`<b>${esc(o.code)}</b> · ${esc(o.client)}<br>${esc(o.address || '')}`).addTo(selLayer);
            if (fly) map.setView([o.lat, o.lng], Math.max(map.getZoom(), 17));
        }
        document.querySelectorAll('#board-list .item').forEach(it => it.classList.toggle('sel', it.dataset.id == o.id));
    }
    const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    const color = o => o.overdue ? '#e30613' : ({ assigned: '#9aa3b5', en_route: '#d69e2e', in_progress: '#173d91' }[o.status] || '#9aa3b5');
    const markers = {};
    let fitted = false;
    const dur = m => m == null ? '' : (m >= 60 ? Math.floor(m / 60) + ' h ' + (m % 60) + ' min' : m + ' min');

    async function load() {
        let d;
        try { const r = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }); if (!r.ok) return; d = await r.json(); } catch (e) { return; }
        last = d;
        render(d);
    }
    function render(d) {
        document.getElementById('board-at').textContent = 'actualizado ' + d.at;
        Object.entries(d.counts).forEach(([k, v]) => { const b = document.getElementById('c-' + k); if (b) b.textContent = v; });
        layer.clearLayers();
        const orderPos = {};
        d.orders.forEach(o => {
            if (o.lat == null || o.lng == null) return;
            orderPos[o.id] = [o.lat, o.lng];
            const m = L.circleMarker([o.lat, o.lng], { radius: 9, color: '#fff', weight: 2, fillColor: color(o), fillOpacity: 1 })
                .bindPopup(`<b>${esc(o.code)}</b> · ${esc(o.client)}<br>${esc(o.status_label)}${o.overdue ? ' · 🚩 vencida' : ''}${o.unstarted ? ' · ⏰ sin salir' : ''}<br>${esc(o.crew || '')}<br><a href="${esc(o.url)}">Abrir orden</a>`);
            m.on('click', () => { select(o, false); if (last) render(last); });
            m.addTo(layer); markers['o' + o.id] = m;
        });
        d.technicians.forEach(t => {
            const icon = L.divIcon({ className: '', html: `<span class="tech-pin" style="background:${t.overdue ? '#e30613' : (t.state === 'en_route' ? '#d69e2e' : (t.state === 'in_progress' ? '#173d91' : '#4a5568'))}">👷 ${esc(t.name.split(' ')[0])}</span>`, iconAnchor: [20, 12] });
            const m = L.marker([t.lat, t.lng], { icon }).bindPopup(`<b>${esc(t.name)}</b><br>Ubicación de las ${esc(t.at)} (hace ${t.ago} min)${t.acc ? ' · ±' + t.acc + ' m' : ''}<br>${t.order_code ? 'Orden ' + esc(t.order_code) : 'Sin orden en curso'}${t.fleet ? '<br>📱 Flota ' + esc(t.fleet) : ''}${t.route_url ? '<br><a href="' + esc(t.route_url) + '">Recorrido de hoy en vivo</a>' : ''}`);
            m.addTo(layer); markers['t' + t.id] = m;
            if (t.order_id && orderPos[t.order_id]) L.polyline([[t.lat, t.lng], orderPos[t.order_id]], { color: t.overdue ? '#e30613' : '#173d91', weight: 2, dashArray: '6 6' }).addTo(layer);
        });
        if (!fitted && layer.getLayers().length) { map.fitBounds(layer.getBounds().pad(0.2), { maxZoom: 15 }); fitted = true; }

        const list = document.getElementById('board-list');
        const orders = sorted(d.orders);
        list.innerHTML = orders.length ? orders.map(o => `<div class="item${o.id === selected ? ' sel' : ''}" data-id="${o.id}">
            <div style="display:flex;justify-content:space-between;gap:6px"><b><span class="dot" style="background:${color(o)}"></span>${esc(o.code)}</b>
                <span class="small">${o.overdue ? '<b style="color:#e30613">🚩 Vencida</b>' : (o.unstarted ? '<b style="color:#b7791f">⏰ Sin salir</b>' : esc(o.status_label))}</span></div>
            <div style="font-weight:600">${esc(o.client)}</div>
            <div class="small muted">${esc(o.type || '')}${o.address ? ' · ' + esc(o.address) : ''}</div>
            <div class="small">👷 ${esc(o.crew || '—')}</div>
            <div class="small muted">${esc(o.status_label)} hace ${dur(o.minutes)}${o.due ? ' · vence ' + esc(o.due) + (o.due_minutes != null && o.due_minutes >= 0 ? ' (quedan ' + dur(o.due_minutes) + ')' : '') : ' · el plazo empieza al salir'}
                ${o.lat == null ? ' · sin coordenadas' : ''} · abierta ${esc(o.opened || '')} · <a href="${esc(o.url)}">abrir</a></div>
            ${o.whatsapp && o.whatsapp.length ? '<div class="small">' + o.whatsapp.map(w => `<a href="${esc(w.link)}" target="_blank" rel="noopener" title="${w.fleet ? 'Flota ' + esc(w.fleet) : 'Teléfono de su ficha'}">💬 ${esc(w.name)}</a>`).join(' · ') + '</div>' : ''}
            ${o.id === selected && o.maps_url ? `<div class="share-box"><b class="small" style="align-self:center">Compartir ubicación:</b>
                <a class="btn ghost" href="https://wa.me/?text=${encodeURIComponent(shareText(o))}" target="_blank" rel="noopener">WhatsApp</a>
                <a class="btn ghost" href="mailto:?subject=${encodeURIComponent('Ubicación de ' + o.client + ' · ' + o.code)}&body=${encodeURIComponent(shareText(o))}">Correo</a>
                <button class="btn ghost" type="button" data-copy="${o.id}">Copiar</button>
                ${navigator.share ? `<button class="btn ghost" type="button" data-share="${o.id}">Más…</button>` : ''}</div>` : ''}</div>`).join('')
            : '<p class="muted" style="padding:12px">No hay órdenes en ejecución.</p>';
        if (!d.locations) list.insertAdjacentHTML('afterbegin', '<p class="muted small" style="padding:8px 12px;margin:0">Su usuario no tiene permiso para ver la ubicación de los técnicos.</p>');
        list.querySelectorAll('.item').forEach(it => it.addEventListener('click', e => {
            if (e.target.closest('a,button')) return;
            const o = d.orders.find(x => x.id == it.dataset.id);
            if (!o) return;
            select(o, true);
            render(d);
        }));
        list.querySelectorAll('[data-copy]').forEach(b => b.addEventListener('click', async () => {
            const o = d.orders.find(x => x.id == b.dataset.copy);
            try { await navigator.clipboard.writeText(shareText(o)); b.textContent = '✔ Copiado'; }
            catch (e) { window.prompt('Copie la ubicación:', shareText(o)); }
        }));
        list.querySelectorAll('[data-share]').forEach(b => b.addEventListener('click', () => {
            const o = d.orders.find(x => x.id == b.dataset.share);
            navigator.share({ title: 'Ubicación de ' + o.client, text: shareText(o) }).catch(() => {});
        }));
        // la orden elegida sigue marcada al actualizar
        const cur = d.orders.find(x => x.id === selected);
        if (cur) select(cur, false); else { selected = null; selLayer.clearLayers(); }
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
