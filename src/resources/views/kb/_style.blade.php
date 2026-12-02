<style>
.kb-hero{background:linear-gradient(135deg,var(--navy),var(--blue));color:#fff;border-radius:16px;padding:26px 28px;margin-bottom:18px;position:relative;overflow:hidden}
.kb-hero h1{color:#fff;margin:0 0 4px}.kb-hero p{margin:0;color:#cfe0ff}
.kb-hero::after{content:"";position:absolute;right:-40px;top:-40px;width:180px;height:180px;border-radius:50%;background:rgba(0,141,212,.35)}
.kb-search{display:flex;gap:8px;margin-top:16px;position:relative;z-index:1}.kb-search input{flex:1;border:0;border-radius:10px;padding:12px 14px;font-size:15px}
.kb-sections{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:14px;margin-bottom:18px}
.kb-sec{display:block;background:#fff;border:1px solid var(--line);border-radius:14px;padding:18px;text-decoration:none;color:var(--ink);border-top:5px solid var(--c);transition:transform .12s,box-shadow .12s}
.kb-sec:hover{transform:translateY(-2px);box-shadow:0 8px 22px rgba(7,26,66,.10)}
.kb-sec .ic{font-size:30px}.kb-sec h3{margin:8px 0 4px;color:var(--navy)}.kb-sec p{margin:0;color:var(--muted);font-size:13px}
.kb-sec .n{display:inline-block;margin-top:10px;font-size:12px;font-weight:700;color:var(--c)}
.kb-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:12px}
.kb-item{display:flex;gap:12px;background:#fff;border:1px solid var(--line);border-radius:12px;padding:14px;text-decoration:none;color:var(--ink)}
.kb-item:hover{border-color:var(--sky)}.kb-item .ic{font-size:26px;line-height:1}.kb-item b{color:var(--navy)}
.kb-chips{display:flex;gap:6px;flex-wrap:wrap;margin-top:6px}.kb-chip{font-size:11px;padding:2px 8px;border-radius:20px;background:var(--soft);color:var(--muted);font-weight:600}
.kb-chip.v{background:#e8f3fb;color:var(--sky)}.kb-chip.a{background:var(--warnbg);color:var(--warn)}.kb-chip.ok{background:var(--okbg);color:var(--ok)}
.kb-steps{counter-reset:paso;list-style:none;padding:0;margin:0}
.kb-step{position:relative;padding:0 0 22px 56px}.kb-step::before{counter-increment:paso;content:counter(paso);position:absolute;left:0;top:0;width:38px;height:38px;border-radius:50%;background:var(--navy);color:#fff;display:flex;align-items:center;justify-content:center;font-weight:800}
.kb-step::after{content:"";position:absolute;left:18px;top:42px;bottom:4px;width:2px;background:var(--line)}.kb-step:last-child::after{display:none}
.kb-step.done::before{background:var(--ok);content:"✓"}
.kb-step h3{margin:6px 0 6px;color:var(--navy);display:flex;justify-content:space-between;gap:10px;align-items:flex-start}
.kb-step .txt{white-space:pre-line}.kb-step img{max-width:100%;border-radius:10px;border:1px solid var(--line);margin-top:10px;cursor:zoom-in;background:#fff}
.kb-tip,.kb-warn{border-radius:10px;padding:10px 12px;margin-top:10px;font-size:14px}.kb-tip{background:#e8f3fb;color:#0b4f78}.kb-warn{background:var(--warnbg);color:var(--warn)}
.kb-done{font-size:12px;font-weight:600;color:var(--muted);white-space:nowrap;display:flex;gap:6px;align-items:center;cursor:pointer}
.kb-progress{height:8px;background:var(--soft);border-radius:8px;overflow:hidden}.kb-progress i{display:block;height:100%;width:0;background:linear-gradient(90deg,var(--sky),var(--ok));transition:width .2s}
.kb-check label{display:flex;gap:10px;align-items:flex-start;padding:8px 0;border-bottom:1px dashed var(--line);cursor:pointer}
.kb-check input{margin-top:3px;transform:scale(1.2)}
.kb-video{width:100%;max-height:440px;border-radius:12px;background:#000}
.kb-zoom{position:fixed;inset:0;background:rgba(7,26,66,.85);display:none;align-items:center;justify-content:center;z-index:50;padding:20px}.kb-zoom img{max-width:100%;max-height:100%;border-radius:10px;background:#fff}
</style>
