@extends('layouts.guest')
@section('title', 'Entrar con mi rostro')
@section('content')
{{-- 2.49 · Acceso facial: desafío de 3 poses (de frente y girando a cada lado) con la cámara del equipo --}}
<style>
    .face-wrap{position:relative;width:100%;max-width:420px;margin:10px auto;aspect-ratio:3/4;background:#0b1530;border-radius:14px;overflow:hidden}
    .face-wrap video{width:100%;height:100%;object-fit:cover;transform:scaleX(-1)}
    .face-oval{position:absolute;left:18%;top:12%;width:64%;height:70%;border:3px dashed rgba(255,255,255,.75);border-radius:50%}
    .face-pose{position:absolute;left:0;right:0;bottom:0;padding:12px;background:rgba(7,26,66,.82);color:#fff;text-align:center;font-weight:600;font-size:18px}
    .face-count{position:absolute;top:10px;right:14px;color:#fff;font-size:42px;font-weight:700;text-shadow:0 2px 6px #000}
    .face-arrow{position:absolute;top:40%;font-size:64px;color:#ffd21f;text-shadow:0 2px 6px #000}
    .face-steps{display:flex;gap:6px;justify-content:center;margin:6px 0}.face-steps span{width:34px;height:6px;border-radius:3px;background:#ccd}.face-steps span.done{background:#127a46}
</style>
<div class="login">
    <div class="login-box">
        <div class="login-art">
            <img src="{{ asset('img/logo-liven.png') }}" alt="Soluciones Liven">
            <span class="tag">Portal KN</span>
            <h1>Entrar con mi rostro</h1>
            <p>Mire a la cámara y siga las indicaciones: de frente y girando un poco la cabeza a cada lado.</p>
        </div>
        <div class="login-form">
            <img class="login-logo-sm" src="{{ asset('img/logo-liven.png') }}" alt="Soluciones Liven">
            <h2>Entrar con mi rostro</h2>
            <div id="insecure" class="alert bad" style="display:none">La cámara solo funciona por conexión segura (https).
                <a href="{{ config('portalkn.secure_url') }}/login/rostro">Abrir el portal por https</a> (necesita Tailscale encendido).</div>
            <div id="msg" class="alert bad" role="alert" style="display:none"></div>
            <div id="step1">
                <div class="field">
                    <label for="username">Usuario</label>
                    <input id="username" type="text" autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" maxlength="190" autofocus>
                </div>
                <button class="btn" id="start" type="button" style="width:100%;justify-content:center">Comenzar</button>
            </div>
            <div id="step2" style="display:none">
                <div class="face-steps"><span></span><span></span><span></span></div>
                <div class="face-wrap">
                    <video id="video" playsinline autoplay muted></video>
                    <div class="face-oval"></div>
                    <div class="face-arrow" id="arrow"></div>
                    <div class="face-count" id="count"></div>
                    <div class="face-pose" id="pose">Preparando la cámara…</div>
                </div>
                <button class="btn ghost" id="retry" type="button" style="width:100%;justify-content:center;display:none">Intentar de nuevo</button>
            </div>
            <p class="muted small" style="margin-top:18px"><a href="{{ route('login') }}">Entrar con mi contraseña</a> · La contraseña se pide la primera vez,
                cada {{ config('portalkn.face.password_days') }} días y después de {{ config('portalkn.face.max_failures') }} intentos fallidos.</p>
        </div>
    </div>
</div>
<canvas id="canvas" style="display:none"></canvas>
<script>
(function () {
    const $ = id => document.getElementById(id);
    const csrf = '{{ csrf_token() }}';
    const urls = {challenge: '{{ route('login.face.challenge') }}', login: '{{ route('login.face.attempt') }}'};
    let stream = null, busy = false;
    if (!window.isSecureContext || !navigator.mediaDevices) { $('insecure').style.display = 'block'; $('start').disabled = true; }
    function msg(t) { $('msg').style.display = t ? 'block' : 'none'; $('msg').textContent = t || ''; }
    function stop() { if (stream) { stream.getTracks().forEach(t => t.stop()); stream = null; } }
    const sleep = ms => new Promise(r => setTimeout(r, ms));
    async function post(url, body) {
        const r = await fetch(url, {method: 'POST', body, headers: {'X-CSRF-TOKEN': csrf, 'Accept': 'application/json'}, credentials: 'same-origin'});
        let j = {}; try { j = await r.json(); } catch (e) {}
        if (!r.ok) throw new Error(j.message || (j.errors ? Object.values(j.errors)[0][0] : 'No se pudo completar. Intente de nuevo.'));
        return j;
    }
    function grab() {
        const v = $('video'), c = $('canvas'), w = 640, h = Math.round(w * v.videoHeight / v.videoWidth);
        c.width = w; c.height = h; c.getContext('2d').drawImage(v, 0, 0, w, h);
        return new Promise(r => c.toBlob(r, 'image/jpeg', 0.88));
    }
    async function run() {
        if (busy) return; busy = true; msg('');
        const user = $('username').value.replace(/\s+/g, '').toLowerCase();
        try {
            const fd = new FormData(); fd.append('username', user);
            const ch = await post(urls.challenge, fd);
            $('step1').style.display = 'none'; $('step2').style.display = 'block'; $('retry').style.display = 'none';
            document.querySelectorAll('.face-steps span').forEach(s => s.classList.remove('done'));
            stream = await navigator.mediaDevices.getUserMedia({video: {facingMode: 'user', width: {ideal: 960}, height: {ideal: 1280}}, audio: false});
            $('video').srcObject = stream; await $('video').play(); await sleep(ch.poses.length === 1 ? 500 : 700);
            // 2.54 · modo rápido (una foto): sin cuenta regresiva ni barra de pasos
            document.querySelectorAll('.face-steps span').forEach((s, i) => { s.style.display = i < ch.poses.length && ch.poses.length > 1 ? '' : 'none'; });
            const frames = [];
            for (let i = 0; i < ch.poses.length; i++) {
                const p = ch.poses[i];
                $('pose').textContent = p.text;
                // la vista es un espejo: «su izquierda» se ve hacia la izquierda de la pantalla
                $('arrow').textContent = p.pose === 'izquierda' ? '⬅' : (p.pose === 'derecha' ? '➡' : '');
                $('arrow').style.left = p.pose === 'izquierda' ? '6%' : ''; $('arrow').style.right = p.pose === 'derecha' ? '6%' : '';
                if (ch.poses.length > 1) { for (let n = 2; n > 0; n--) { $('count').textContent = n; await sleep(500); } }
                $('count').textContent = '📸'; frames.push(await grab());
                document.querySelectorAll('.face-steps span')[i].classList.add('done');
            }
            $('count').textContent = ''; $('arrow').textContent = ''; $('pose').textContent = 'Verificando…';
            stop();
            const fd2 = new FormData(); fd2.append('username', user); fd2.append('challenge', ch.challenge);
            frames.forEach((b, i) => fd2.append('frames[]', b, 'pose' + (i + 1) + '.jpg'));
            const res = await post(urls.login, fd2);
            $('pose').textContent = '✔ Bienvenido'; location.href = res.redirect;
        } catch (e) {
            stop(); msg(e.message === 'Permission denied' || e.name === 'NotAllowedError' ? 'Permita el uso de la cámara en el navegador.' : e.message);
            $('pose').textContent = 'No se pudo entrar'; $('retry').style.display = $('step2').style.display === 'block' ? 'flex' : 'none';
        } finally { busy = false; }
    }
    $('start').addEventListener('click', run);
    $('username').addEventListener('keydown', e => { if (e.key === 'Enter') run(); });
    $('retry').addEventListener('click', () => { $('step2').style.display = 'none'; $('step1').style.display = 'block'; msg(''); });
})();
</script>
@endsection
