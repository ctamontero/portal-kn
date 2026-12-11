/* 2.32 · Alertas de órdenes para la secretaría: vencidas (🚩) y asignadas sin salir. Se muestran al abrir el portal
   y se repiten cada N minutos (configurable) mientras sigan pendientes, solo en horario laboral. */
(() => {
    const url = document.currentScript?.dataset.url;
    if (!url) return;
    const KEY = 'kn-order-alerts-shown';
    let box = null;
    const get = () => { try { return parseInt(localStorage.getItem(KEY) || '0', 10); } catch (e) { return 0; } };
    const set = v => { try { localStorage.setItem(KEY, String(v)); } catch (e) { } };
    const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    const beep = () => {
        try {
            const a = new (window.AudioContext || window.webkitAudioContext)(), o = a.createOscillator(), g = a.createGain();
            o.frequency.value = 880; g.gain.value = 0.08; o.connect(g); g.connect(a.destination); o.start(); o.stop(a.currentTime + 0.25);
        } catch (e) { }
    };
    const show = (data) => {
        box?.remove();
        const over = data.items.filter(i => i.kind === 'overdue'), wait = data.items.filter(i => i.kind === 'unstarted');
        box = document.createElement('div');
        box.className = 'order-alerts';
        box.setAttribute('role', 'alert');
        const li = i => `<li>${i.kind === 'overdue' ? '🚩' : '⏰'} <a href="${esc(i.url)}">${esc(i.code)}</a> · ${esc(i.client)}<div class="muted">${esc(i.technician)} · ${esc(i.since)}</div></li>`;
        box.innerHTML = `<button class="x" type="button" aria-label="Cerrar">×</button>`
            + (over.length ? `<h3 style="color:var(--bad)">🚩 ${over.length} orden(es) vencida(s)</h3><ul>${over.map(li).join('')}</ul>` : '')
            + (wait.length ? `<h3 style="margin-top:8px;color:#b7791f">⏰ ${wait.length} asignada(s) sin salir (+${data.unstarted_hours} h)</h3><ul>${wait.map(li).join('')}</ul>` : '')
            + `<p class="muted small" style="margin:8px 0 0">Se repite cada ${data.interval} min mientras sigan pendientes.</p>`;
        box.querySelector('.x').addEventListener('click', () => { box.remove(); box = null; set(Date.now()); });
        document.body.appendChild(box);
        beep();
    };
    // 2.36 · aviso de flota en uso: «Juan está usando la flota F-12» (cada inicio de sesión nuevo, una vez)
    const FKEY = 'kn-fleet-seen';
    const fleet = (list) => {
        let seen = 0;
        try { seen = parseInt(localStorage.getItem(FKEY) || '0', 10); } catch (e) { }
        if (!seen) { try { localStorage.setItem(FKEY, String(Date.now())); } catch (e) { } return; }   // primera vez: sin avisos viejos
        const fresh = list.filter(f => f.ts > seen);
        if (!fresh.length) return;
        try { localStorage.setItem(FKEY, String(Math.max(...fresh.map(f => f.ts)))); } catch (e) { }
        const t = document.createElement('div');
        t.className = 'order-alerts';
        t.style.borderColor = 'var(--blue)';
        t.style.bottom = box ? 'auto' : '16px';
        t.style.top = box ? '16px' : 'auto';
        t.innerHTML = '<button class="x" type="button" aria-label="Cerrar">×</button><h3>📱 Flota en uso</h3><ul>'
            + fresh.map(f => `<li><b>${esc(f.name)}</b> está usando la flota <b>${esc(f.label)}</b> · ${esc(f.at)}</li>`).join('') + '</ul>';
        t.querySelector('.x').addEventListener('click', () => t.remove());
        document.body.appendChild(t);
        setTimeout(() => t.remove(), 60000);
    };
    const check = async () => {
        try {
            const r = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!r.ok) return;
            const data = await r.json();
            fleet(data.fleet || []);
            if (!data.working || !data.items.length) { box?.remove(); box = null; return; }
            if (Date.now() - get() >= data.interval * 60000) { show(data); set(Date.now()); }
        } catch (e) { }
    };
    check();
    setInterval(check, 60000);
})();
