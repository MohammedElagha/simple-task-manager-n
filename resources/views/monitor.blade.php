@extends('layouts.app')

@section('title', 'Monitoring')

@push('head')
<style>
    .mon-grid   { display:grid; gap:1rem; grid-template-columns:repeat(auto-fit,minmax(320px,1fr)); }
    .mon-gauge  { height:10px; border-radius:6px; background:var(--border); overflow:hidden; }
    .mon-gauge > div { height:100%; background:#22c55e; width:0; transition:width .4s, background .3s; }
    .mon-big    { font-size:1.6rem; font-weight:700; line-height:1.1; }
    .mon-muted  { color:var(--text-muted); font-size:.8rem; }
    .mon-table  { width:100%; font-size:.82rem; }
    .mon-table th { color:var(--text-muted); font-weight:600; text-align:left; padding:.25rem .4rem; }
    .mon-table td { padding:.25rem .4rem; border-top:1px solid var(--border); vertical-align:top; word-break:break-word; }
    .mon-find   { border-left:4px solid; padding:.5rem .75rem; border-radius:.4rem; margin-bottom:.5rem; background:var(--surface-2); }
    .mon-crit { border-color:#dc2626; } .mon-warn { border-color:#f59e0b; }
    .mon-info { border-color:#3b82f6; } .mon-ok   { border-color:#22c55e; }
    .mon-chart  { width:100%; height:110px; display:block; }
    .mon-pill   { display:inline-block; padding:.05rem .5rem; border-radius:1rem; font-size:.75rem; background:var(--border); margin:0 .25rem .25rem 0; }
    .mon-err    { color:#dc2626; }
</style>
@endpush

@section('content')
<div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-3">
    <div>
        <h4 class="fw-bold mb-1 d-flex align-items-center gap-2" style="color:var(--text)">
            <i class="bi bi-activity" style="color:var(--purple-500);"></i> Monitoring
        </h4>
        <p class="mb-0 mon-muted">Logs, server resources and the daily load test · <span id="updated">loading…</span></p>
    </div>
    <select id="hours" class="form-select form-select-sm" style="width:auto">
        <option value="6">Last 6 h</option>
        <option value="24" selected>Last 24 h</option>
        <option value="72">Last 3 days</option>
        <option value="168">Last 7 days</option>
    </select>
</div>

<div class="glass-card p-3 mb-3">
    <h6 class="fw-bold mb-2">Bottleneck analysis</h6>
    <div id="findings" class="mon-muted">Analysing…</div>
</div>

<div class="mon-grid mb-3">
    <div class="glass-card p-3">
        <div class="mon-muted">CPU (live)</div><div class="mon-big" id="cpu-v">–</div>
        <div class="mon-gauge mt-2"><div id="cpu-g"></div></div>
        <div class="mon-muted mt-2" id="load-v"></div>
    </div>
    <div class="glass-card p-3">
        <div class="mon-muted">RAM (live)</div><div class="mon-big" id="mem-v">–</div>
        <div class="mon-gauge mt-2"><div id="mem-g"></div></div>
        <div class="mon-muted mt-2" id="mem-d"></div>
    </div>
    <div class="glass-card p-3">
        <div class="mon-muted">Disk /</div><div class="mon-big" id="disk-v">–</div>
        <div class="mon-gauge mt-2"><div id="disk-g"></div></div>
        <div class="mon-muted mt-2" id="disk-d"></div>
    </div>
</div>

<div class="mon-grid mb-3">
    <div class="glass-card p-3"><h6 class="fw-bold">CPU % history</h6><svg id="ch-cpu" class="mon-chart"></svg></div>
    <div class="glass-card p-3"><h6 class="fw-bold">RAM % history</h6><svg id="ch-mem" class="mon-chart"></svg></div>
    <div class="glass-card p-3"><h6 class="fw-bold">Health-probe response (ms)</h6><svg id="ch-probe" class="mon-chart"></svg></div>
</div>

<div class="glass-card p-3 mb-3">
    <h6 class="fw-bold">Daily load test</h6>
    <div id="lt-empty" class="mon-muted" style="display:none">No runs recorded yet.</div>
    <div class="mon-grid mb-2">
        <div><div class="mon-muted">p95 response (ms) per run</div><svg id="ch-lt-p95" class="mon-chart"></svg></div>
        <div><div class="mon-muted">Throughput (req/s) per run</div><svg id="ch-lt-rps" class="mon-chart"></svg></div>
        <div><div class="mon-muted">CPU / RAM during latest run (%)</div><svg id="ch-lt-res" class="mon-chart"></svg></div>
    </div>
    <div style="overflow-x:auto"><table class="mon-table" id="lt-table"></table></div>
</div>

<div class="mon-grid mb-3">
    <div class="glass-card p-3">
        <h6 class="fw-bold">Apache access</h6><div id="ac-sum"></div>
        <svg id="ch-ac" class="mon-chart"></svg>
        <div class="mon-muted mt-2">Top endpoints</div><table class="mon-table" id="ac-paths"></table>
        <div class="mon-muted mt-2">Top error responses</div><table class="mon-table" id="ac-errs"></table>
        <div class="mon-muted mt-2">Top clients</div><table class="mon-table" id="ac-ips"></table>
        <div class="mon-muted mt-2">Recent 5xx</div><table class="mon-table" id="ac-5xx"></table>
    </div>
    <div class="glass-card p-3">
        <h6 class="fw-bold">Laravel log</h6><div id="lv-sum"></div>
        <svg id="ch-lv" class="mon-chart"></svg>
        <div class="mon-muted mt-2">Most repeated errors</div><table class="mon-table" id="lv-top"></table>
        <div class="mon-muted mt-2">Recent errors / warnings</div><table class="mon-table" id="lv-recent"></table>
    </div>
    <div class="glass-card p-3">
        <h6 class="fw-bold">Apache error log</h6><div id="ae-sum"></div>
        <svg id="ch-ae" class="mon-chart"></svg>
        <div class="mon-muted mt-2">Most repeated</div><table class="mon-table" id="ae-top"></table>
        <div class="mon-muted mt-2">Recent errors / warnings</div><table class="mon-table" id="ae-recent"></table>
    </div>
</div>
@endsection

@push('scripts')
<script>
(function () {
    const DATA_URL = @json(route('monitor.data'));
    const LIVE_URL = @json(route('monitor.live'));
    const $ = id => document.getElementById(id);
    const esc = v => String(v ?? '').replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
    const num = (n, d = 0) => n == null ? '–' : Number(n).toFixed(d);
    const COL = {purple:'#8b5cf6', red:'#dc2626', amber:'#f59e0b', green:'#22c55e', blue:'#3b82f6', grey:'#9ca3af'};
    let th = {cpu_warn: 80, mem_warn: 85, disk_warn: 85};

    // ── tiny SVG charts ─────────────────────────────────────────────────
    function line(el, series, opts = {}) {
        const W = 600, H = 110, pad = 22;
        const pts = series.flatMap(s => s.pts);
        if (!pts.length) { el.innerHTML = '<text x="10" y="55" fill="currentColor" opacity=".5" font-size="12">No data yet</text>'; el.setAttribute('viewBox', `0 0 ${W} ${H}`); return; }
        const xs = pts.map(p => p[0]), xmin = Math.min(...xs), xmax = Math.max(...xs) || 1;
        const ymax = opts.max || Math.max(1, ...pts.map(p => p[1])) * 1.1;
        const X = x => pad + (xmax === xmin ? 0.5 : (x - xmin) / (xmax - xmin)) * (W - pad - 4);
        const Y = y => H - 14 - (y / ymax) * (H - 24);
        let out = `<line x1="${pad}" y1="${H-14}" x2="${W}" y2="${H-14}" stroke="currentColor" opacity=".2"/>`;
        out += `<text x="0" y="12" font-size="10" fill="currentColor" opacity=".6">${num(ymax)}</text>`;
        if (opts.warn) out += `<line x1="${pad}" x2="${W}" y1="${Y(opts.warn)}" y2="${Y(opts.warn)}" stroke="${COL.amber}" stroke-dasharray="4" opacity=".7"/>`;
        series.forEach(s => {
            if (s.pts.length === 1) out += `<circle cx="${X(s.pts[0][0])}" cy="${Y(s.pts[0][1])}" r="3" fill="${s.color}"/>`;
            else out += `<polyline fill="none" stroke="${s.color}" stroke-width="1.8" points="${s.pts.map(p => X(p[0]).toFixed(1) + ',' + Y(p[1]).toFixed(1)).join(' ')}"/>`;
        });
        const fx = opts.fx || (x => x);
        out += `<text x="${pad}" y="${H-2}" font-size="10" fill="currentColor" opacity=".6">${esc(fx(xmin))}</text>`;
        out += `<text x="${W}" y="${H-2}" font-size="10" text-anchor="end" fill="currentColor" opacity=".6">${esc(fx(xmax))}</text>`;
        el.setAttribute('viewBox', `0 0 ${W} ${H}`); el.innerHTML = out;
    }
    // stacked bars: items = [{t, a, b, ...}], keys = [['a', color], ...]
    function bars(el, items, keys) {
        const W = 600, H = 110, pad = 22;
        el.setAttribute('viewBox', `0 0 ${W} ${H}`);
        if (!items || !items.length) { el.innerHTML = ''; return; }
        const max = Math.max(1, ...items.map(i => keys.reduce((a, [k]) => a + i[k], 0)));
        const bw = (W - pad) / items.length;
        let out = `<text x="0" y="12" font-size="10" fill="currentColor" opacity=".6">${max}</text>`;
        items.forEach((it, n) => {
            let y = H - 14;
            keys.forEach(([k, c]) => {
                const h = it[k] / max * (H - 26);
                if (h > 0) out += `<rect x="${pad + n * bw + 1}" y="${y - h}" width="${Math.max(1, bw - 2)}" height="${h}" fill="${c}"><title>${esc(it.t)} ${k}: ${it[k]}</title></rect>`;
                y -= h;
            });
        });
        out += `<text x="${pad}" y="${H-2}" font-size="10" fill="currentColor" opacity=".6">${esc(items[0].t)}</text>`;
        out += `<text x="${W}" y="${H-2}" font-size="10" text-anchor="end" fill="currentColor" opacity=".6">${esc(items[items.length-1].t)}</text>`;
        el.innerHTML = out;
    }
    const table = (el, head, rows) => {
        el.innerHTML = rows.length
            ? `<thead><tr>${head.map(h => `<th>${h}</th>`).join('')}</tr></thead><tbody>${rows.map(r => `<tr>${r.map(c => `<td>${c}</td>`).join('')}</tr>`).join('')}</tbody>`
            : `<tbody><tr><td class="mon-muted">Nothing to show</td></tr></tbody>`;
    };
    const pills = o => Object.entries(o || {}).map(([k, v]) => `<span class="mon-pill">${esc(k)}: <b>${v}</b></span>`).join('') || '<span class="mon-muted">none</span>';
    const fmtTime = t => new Date(t * 1000).toLocaleString([], {month:'short', day:'numeric', hour:'2-digit', minute:'2-digit'});
    const hm = t => new Date(t * 1000).toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'});
    const bytes = b => b > 1e9 ? num(b/1e9, 1) + ' GB' : b > 1e6 ? num(b/1e6, 1) + ' MB' : num(b/1e3) + ' kB';

    function gauge(id, pct, warn) {
        $(id + '-v').textContent = num(pct, 1) + '%';
        const g = $(id + '-g'); g.style.width = Math.min(100, pct) + '%';
        g.style.background = pct >= 95 ? COL.red : pct >= warn ? COL.amber : COL.green;
    }

    async function live() {
        try {
            const d = await (await fetch(LIVE_URL, {headers: {Accept: 'application/json'}})).json();
            gauge('cpu', d.cpu, th.cpu_warn); gauge('mem', d.mem.pct, th.mem_warn); gauge('disk', d.disk.pct, th.disk_warn);
            $('load-v').textContent = `load ${d.load.l1} / ${d.load.l5} / ${d.load.l15} · ${d.load.cores} core(s) · up ${num(d.uptime/86400, 1)} d`;
            $('mem-d').textContent = `${d.mem.avail_mb} of ${d.mem.total_mb} MB available · swap ${d.mem.swap_pct}%`;
            $('disk-d').textContent = `${d.disk.free_gb} of ${d.disk.total_gb} GB free`;
        } catch (e) { /* keep last values */ }
    }

    function logBlock(prefix, d, cols) {
        if (d.error) { $(prefix + '-sum').innerHTML = `<div class="mon-err mon-muted">${esc(d.error)}</div>`; return false; }
        return true;
    }

    async function full() {
        let d;
        try { d = await (await fetch(DATA_URL + '?hours=' + $('hours').value, {headers: {Accept: 'application/json'}})).json(); }
        catch (e) { $('updated').textContent = 'update failed'; return; }
        th = d.thresholds; $('updated').textContent = 'updated ' + d.generated;

        $('findings').innerHTML = d.findings.map(f =>
            `<div class="mon-find mon-${f.sev}"><b>${esc(f.title)}</b><div class="mon-muted">${esc(f.detail)}</div></div>`).join('');

        const h = d.history, fx = hm;
        line($('ch-cpu'), [{color: COL.purple, pts: h.map(p => [p.t, p.cpu])}], {max: 100, warn: th.cpu_warn, fx});
        line($('ch-mem'), [{color: COL.blue, pts: h.map(p => [p.t, p.mem])}], {max: 100, warn: th.mem_warn, fx});
        line($('ch-probe'), [{color: COL.green, pts: h.filter(p => p.probe_ms != null).map(p => [p.t, p.probe_ms])}], {warn: th.slow_ms, fx});

        // load tests
        const lt = d.loadtests, asc = [...lt].reverse();
        $('lt-empty').style.display = lt.length ? 'none' : '';
        line($('ch-lt-p95'), [{color: COL.purple, pts: asc.map(r => [r.ts, r.p95_ms])}], {warn: th.slow_ms, fx: t => new Date(t*1000).toLocaleDateString([], {month:'short', day:'numeric'})});
        line($('ch-lt-rps'), [{color: COL.green, pts: asc.map(r => [r.ts, r.rps])}], {fx: t => new Date(t*1000).toLocaleDateString([], {month:'short', day:'numeric'})});
        const ser = lt[0] ? lt[0].series : [];
        line($('ch-lt-res'), [
            {color: COL.purple, pts: ser.map(s => [s.at, s.cpu])},
            {color: COL.blue,   pts: ser.map(s => [s.at, s.mem])}], {max: 100, fx: t => t + 's'});
        table($('lt-table'), ['When','Requests','Failed','req/s','avg ms','p95 ms','p99 ms','max ms','CPU avg/max','RAM max','Slowest path (p95)'],
            lt.map(r => {
                const slow = Object.entries(r.paths).sort((a, b) => b[1].p95_ms - a[1].p95_ms)[0];
                return [fmtTime(r.ts), r.requests, r.failures > 0 ? `<b class="mon-err">${r.failures}</b>` : 0, num(r.rps, 1), num(r.avg_ms), num(r.p95_ms), num(r.p99_ms), num(r.max_ms),
                    `${num(r.cpu_avg)}% / ${num(r.cpu_max)}%`, num(r.mem_max) + '%', slow ? `${esc(slow[0])} (${num(slow[1].p95_ms)})` : '–'];
            }));

        // apache access
        const a = d.access;
        if (logBlock('ac', a)) {
            $('ac-sum').innerHTML = `<div class="mb-1"><b>${a.total.toLocaleString()}</b> requests · ${bytes(a.bytes)}</div>` + pills(a.classes);
            bars($('ch-ac'), a.hourly, [['ok', COL.green], ['c4', COL.amber], ['c5', COL.red]]);
            table($('ac-paths'), ['Endpoint', 'Hits'], a.top_paths.map(r => [esc(r[0]), r[1]]));
            table($('ac-errs'), ['Status / endpoint', 'Hits'], a.top_errors.map(r => [esc(r[0]), r[1]]));
            table($('ac-ips'), ['Client', 'Hits'], a.top_ips.map(r => [esc(r[0]), r[1]]));
            table($('ac-5xx'), ['Time', 'Status', 'Request'], a.recent_5xx.map(r => [esc(r.time), r.status, esc(r.path)]));
        }
        // laravel
        const l = d.laravel;
        if (logBlock('lv', l)) {
            $('lv-sum').innerHTML = pills(l.levels) + `<div class="mon-muted">${l.exceptions} exception(s) · ${l.err_1h} error(s) in the last hour · <span style="color:${COL.red}">■</span> errors <span style="color:${COL.amber}">■</span> warnings</div>`;
            bars($('ch-lv'), l.hourly, [['err', COL.red], ['warn', COL.amber]]);
            table($('lv-top'), ['Message', '×'], l.top.map(r => [esc(r[0]), r[1]]));
            table($('lv-recent'), ['Time', 'Level', 'Message'], l.recent.map(r => [esc(r.time), esc(r.level), esc(r.message)]));
        }
        // apache error
        const e = d.apache_error;
        if (logBlock('ae', e)) {
            $('ae-sum').innerHTML = pills(e.levels);
            bars($('ch-ae'), e.hourly, [['err', COL.red], ['warn', COL.amber]]);
            table($('ae-top'), ['Message', '×'], e.top.map(r => [esc(r[0]), r[1]]));
            table($('ae-recent'), ['Time', 'Level', 'Message'], e.recent.map(r => [esc(r.time), esc(r.level), esc(r.message)]));
        }
    }

    $('hours').addEventListener('change', full);
    live(); full();
    setInterval(live, 5000);
    setInterval(full, 30000);
})();
</script>
@endpush
