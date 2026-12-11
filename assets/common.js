/* Project Track PH – shared helpers: theme, toast, tooltip, lightbox, API, charts. No dependencies. */
(function () {
  'use strict';
  const PT = window.PT = {};
  PT.esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  PT.$ = (s, r = document) => r.querySelector(s);
  PT.$$ = (s, r = document) => [...r.querySelectorAll(s)];
  const esc = PT.esc;

  // ----- icons (stroke SVGs that follow the text colour; they replace emoji) -----
  const IC = {
    calendar: '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
    clock: '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
    link: '<path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/>',
    flag: '<path d="M4 22V4"/><path d="M4 4h13l-2 4 2 4H4"/>',
    chart: '<path d="M3 3v18h18"/><path d="M8 17v-5M13 17V8M18 17v-9"/>',
    alert: '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
    bell: '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.9 1.9 0 0 0 3.4 0"/>',
    camera: '<path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3z"/><circle cx="12" cy="13" r="3"/>',
    lock: '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
    flask: '<path d="M9 3h6M10 3v6L4.5 19a1.5 1.5 0 0 0 1.3 2.2h12.4a1.5 1.5 0 0 0 1.3-2.2L14 9V3"/><path d="M7.5 15h9"/>',
    check: '<path d="M20 6 9 17l-5-5"/>',
    x: '<path d="M18 6 6 18M6 6l12 12"/>',
    reset: '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/>',
    left: '<path d="M19 12H5M12 19l-7-7 7-7"/>',
    right: '<path d="M5 12h14M12 5l7 7-7 7"/>'
  };
  PT.ico = n => '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (IC[n] || '') + '</svg>';
  PT.hydrateIcons = (root = document) => PT.$$('i[data-ic]', root).forEach(el => { el.outerHTML = PT.ico(el.dataset.ic); });
  document.addEventListener('DOMContentLoaded', () => PT.hydrateIcons());

  // ----- map (OpenStreetMap embed: no API key, no library) -----
  PT.mapSrc = (lat, lng) => { lat = +lat; lng = +lng; return 'https://www.openstreetmap.org/export/embed.html?bbox=' + [lng - .008, lat - .005, lng + .008, lat + .005].join(',') + '&layer=mapnik&marker=' + lat + ',' + lng; };
  PT.mapLink = (lat, lng) => 'https://www.openstreetmap.org/?mlat=' + (+lat) + '&mlon=' + (+lng) + '#map=16/' + (+lat) + '/' + (+lng);

  // ----- theme (default = system preference; choice persisted) -----
  PT.theme = () => document.documentElement.dataset.theme;
  PT.setTheme = t => { document.documentElement.dataset.theme = t; localStorage.setItem('ptp_theme', t); };
  PT.toggleTheme = () => PT.setTheme(PT.theme() === 'dark' ? 'light' : 'dark');
  try { matchMedia('(prefers-color-scheme: dark)').addEventListener('change', e => { if (!localStorage.getItem('ptp_theme')) document.documentElement.dataset.theme = e.matches ? 'dark' : 'light'; }); } catch (e) { /* old browser */ }

  // ----- toast -----
  PT.toast = (msg, kind = '') => {
    let el = document.getElementById('toast');
    if (!el) { el = document.createElement('div'); el.id = 'toast'; el.setAttribute('role', 'status'); el.setAttribute('aria-live', 'polite'); document.body.appendChild(el); }
    el.textContent = msg; el.className = 'show ' + kind; clearTimeout(PT.toast.t); PT.toast.t = setTimeout(() => el.className = '', 4200);
  };

  // ----- API -----
  PT.makeApi = base => async function api(action, o = {}) {
    const opts = { method: o.body ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store', headers: Object.assign({}, o.headers || {}) };
    if (o.body) { if (o.body instanceof FormData) opts.body = o.body; else { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(o.body); } }
    let r, d;
    try { r = await fetch(`${base}?action=${action}${o.q || ''}`, opts); } catch (e) { throw Object.assign(new Error('network'), { status: 0 }); }
    d = await r.json().catch(() => null);
    if (d === null) throw Object.assign(new Error('bad-response'), { status: r.status || 0 });
    if (!r.ok) throw Object.assign(new Error(d.error || 'Request failed.'), { status: r.status, server: true });
    return d;
  };

  // ----- tooltip (delegated; works for mouse, keyboard focus and touch) -----
  let tip;
  function showTip(text, x, y) {
    if (!tip) { tip = document.createElement('div'); tip.id = 'ptip'; tip.setAttribute('role', 'tooltip'); document.body.appendChild(tip); }
    tip.textContent = text; tip.classList.add('on');
    const w = tip.offsetWidth, h = tip.offsetHeight; tip.style.left = Math.max(8, Math.min(innerWidth - w - 8, x - w / 2)) + 'px'; tip.style.top = Math.max(8, y - h - 14) + 'px';
  }
  const hideTip = () => tip && tip.classList.remove('on');
  document.addEventListener('pointermove', e => { const t = e.target.closest && e.target.closest('.pt'); t ? showTip(t.dataset.tip, e.clientX, e.clientY) : hideTip(); });
  document.addEventListener('pointerdown', e => { const t = e.target.closest && e.target.closest('.pt'); t ? showTip(t.dataset.tip, e.clientX, e.clientY) : hideTip(); });
  document.addEventListener('scroll', hideTip, true);

  // ----- lightbox (click-to-enlarge, arrows, Esc) -----
  PT.lbText = { close: 'Close', prev: 'Previous', next: 'Next' };
  let lb, lbItems = [], lbI = 0;
  function lbDraw() {
    const it = lbItems[lbI]; PT.$('img', lb).src = it.url; PT.$('img', lb).alt = it.cap || ''; PT.$('.cap', lb).textContent = (it.cap ? it.cap + ' · ' : '') + (lbI + 1) + ' / ' + lbItems.length;
    PT.$('[data-lb-prev]', lb).hidden = PT.$('[data-lb-next]', lb).hidden = lbItems.length < 2;
  }
  PT.lightbox = (items, i = 0) => {
    if (!lb) {
      lb = document.createElement('dialog'); lb.id = 'lb'; lb.setAttribute('aria-label', 'Photo viewer');
      lb.innerHTML = '<div class="bar"><span><button class="btn sm" data-lb-prev type="button"></button> <button class="btn sm" data-lb-next type="button"></button></span><button class="btn sm" data-lb-close type="button"></button></div><img alt=""><div class="cap"></div>';
      document.body.appendChild(lb);
      lb.addEventListener('click', e => { if (e.target === lb || e.target.closest('[data-lb-close]')) lb.close(); else if (e.target.closest('[data-lb-prev]')) { lbI = (lbI + lbItems.length - 1) % lbItems.length; lbDraw(); } else if (e.target.closest('[data-lb-next]')) { lbI = (lbI + 1) % lbItems.length; lbDraw(); } });
      lb.addEventListener('keydown', e => { if (e.key === 'ArrowLeft' && lbItems.length > 1) { lbI = (lbI + lbItems.length - 1) % lbItems.length; lbDraw(); } if (e.key === 'ArrowRight' && lbItems.length > 1) { lbI = (lbI + 1) % lbItems.length; lbDraw(); } });
    }
    PT.$('[data-lb-prev]', lb).innerHTML = PT.ico('left') + ' ' + esc(PT.lbText.prev); PT.$('[data-lb-next]', lb).innerHTML = esc(PT.lbText.next) + ' ' + PT.ico('right'); PT.$('[data-lb-close]', lb).innerHTML = PT.ico('x') + ' ' + esc(PT.lbText.close);
    lbItems = items; lbI = i; lbDraw(); if (!lb.open) lb.showModal();
  };
  document.addEventListener('click', e => {
    const a = e.target.closest && e.target.closest('[data-lb]'); if (!a) return;
    e.preventDefault(); const g = a.closest('[data-lbgroup]') || a.parentElement; const els = PT.$$('[data-lb]', g);
    PT.lightbox(els.map(x => ({ url: x.dataset.lb, cap: x.dataset.cap || '' })), Math.max(0, els.indexOf(a)));
  });
  // broken image -> graceful placeholder (no inline onerror handlers)
  document.addEventListener('error', e => { const im = e.target; if (im && im.tagName === 'IMG') { const m = im.closest('.media,.thumb'); if (m) m.classList.add('noimg'); im.remove(); } }, true);

  // ----- small visuals -----
  PT.thumbs = (urls, caps = [], alt = '', cls = '') => urls && urls.length ? `<div class="thumbs ${cls}" data-lbgroup>${urls.map((u, i) => `<a class="thumb" href="${esc(u)}" data-lb="${esc(u)}" data-cap="${esc(caps[i] || '')}"><img loading="lazy" src="${esc(u)}" alt="${esc(caps[i] || alt)}"></a>`).join('')}</div>` : '';
  PT.ring = (pct, o = {}) => {
    const p = pct == null ? 0 : Math.max(0, Math.min(100, pct)), C = 2 * Math.PI * 26;
    return `<div class="ring ${o.big ? 'lg' : ''}" role="img" aria-label="${esc(o.label || '')}"><svg viewBox="0 0 64 64" aria-hidden="true"><circle class="ring-bg" cx="32" cy="32" r="26"/><circle class="ring-fg ${esc(o.cls || 'primary')}" cx="32" cy="32" r="26" style="stroke-dasharray:${(p / 100 * C).toFixed(1)} ${C.toFixed(1)}"/></svg><span>${esc(o.text ?? (pct == null ? '—' : Math.round(p)))}</span></div>`;
  };
  PT.spark = v => {
    if (!v || v.length < 2) return '';
    const W = 84, H = 26, mn = Math.min(...v), mx = Math.max(...v), r = (mx - mn) || 1;
    const pts = v.map((y, i) => [(i / (v.length - 1) * (W - 6) + 3).toFixed(1), (H - 4 - (y - mn) / r * (H - 8)).toFixed(1)]);
    return `<svg class="spark" viewBox="0 0 ${W} ${H}" aria-hidden="true"><polyline points="${pts.map(p => p.join(',')).join(' ')}"/><circle cx="${pts[pts.length - 1][0]}" cy="${pts[pts.length - 1][1]}" r="2.6"/></svg>`;
  };

  // ----- line / area chart with hover tooltips -----
  let gid = 0;
  function smooth(p, lo, hi) {
    if (p.length < 2) return ''; let d = `M${p[0][0].toFixed(1)},${p[0][1].toFixed(1)}`;
    if (p.length === 2) return d + ` L${p[1][0].toFixed(1)},${p[1][1].toFixed(1)}`;
    for (let i = 0; i < p.length - 1; i++) {
      const p0 = p[i - 1] || p[i], p1 = p[i], p2 = p[i + 1], p3 = p[i + 2] || p2, k = .18, cy = v => Math.max(lo, Math.min(hi, v));
      d += ` C${(p1[0] + (p2[0] - p0[0]) * k).toFixed(1)},${cy(p1[1] + (p2[1] - p0[1]) * k).toFixed(1)} ${(p2[0] - (p3[0] - p1[0]) * k).toFixed(1)},${cy(p2[1] - (p3[1] - p1[1]) * k).toFixed(1)} ${p2[0].toFixed(1)},${p2[1].toFixed(1)}`;
    }
    return d;
  }
  /** o: {label, x0,x1 (ms), y0=0,y1=100, ysuffix='%', xfmt(ms), bands:[{from,to,cls}], marks:[{t,label}], series:[{name,cls,pts:[[ms,v,tip]],dash,area,dots,smooth}]} */
  PT.lineChart = o => {
    const W = 720, H = 270, L = 44, R = 18, T = 20, B = 36, iw = W - L - R, ih = H - T - B, y0 = o.y0 ?? 0, y1 = o.y1 ?? 100, span = (o.x1 - o.x0) || 1, suf = o.ysuffix ?? '%';
    const X = t => L + (t - o.x0) / span * iw, Y = v => T + ih - (Math.max(y0, Math.min(y1, v)) - y0) / (y1 - y0) * ih;
    const id = 'g' + (++gid); let s = `<svg class="chart" viewBox="0 0 ${W} ${H}" role="img" aria-label="${esc(o.label)}"><defs>`;
    ['primary', 'accent'].forEach(c => s += `<linearGradient id="${id}${c}" x1="0" y1="0" x2="0" y2="1"><stop offset="0" class="sa-${c}"/><stop offset="1" class="sb-${c}"/></linearGradient>`);
    s += '</defs>';
    (o.bands || []).forEach(b => s += `<rect class="band band-${esc(b.cls)}" x="${L}" y="${Y(b.to)}" width="${iw}" height="${Math.max(0, Y(b.from) - Y(b.to))}"/>`);
    for (let i = 0; i <= 4; i++) { const v = y0 + (y1 - y0) * i / 4; s += `<line class="ch-grid" x1="${L}" x2="${W - R}" y1="${Y(v)}" y2="${Y(v)}"/><text class="ch-txt" x="${L - 8}" y="${Y(v) + 4}" text-anchor="end">${Math.round(v)}${suf}</text>`; }
    for (let i = 0; i <= 4; i++) { const t = o.x0 + span * i / 4; s += `<text class="ch-txt" x="${X(t)}" y="${H - 12}" text-anchor="${i === 0 ? 'start' : i === 4 ? 'end' : 'middle'}">${esc(o.xfmt ? o.xfmt(t) : t)}</text>`; }
    (o.marks || []).forEach(m => { if (m.t < o.x0 || m.t > o.x1) return; const x = X(m.t), r = x > W * .7; s += `<line class="ch-mark" x1="${x}" x2="${x}" y1="${T}" y2="${T + ih}"/><text class="ch-mark-t" x="${r ? x - 5 : x + 5}" y="${T - 7}" text-anchor="${r ? 'end' : 'start'}">${esc(m.label)}</text>`; });
    o.series.forEach(se => {
      if (!se.pts || !se.pts.length) return; const p = se.pts.map(q => [X(q[0]), Y(q[1])]);
      if (se.pts.length > 1) {
        const d = se.smooth === false ? 'M' + p.map(q => q.map(n => n.toFixed(1)).join(',')).join(' L') : smooth(p, T, T + ih);
        if (se.area) s += `<path d="${d} L${p[p.length - 1][0].toFixed(1)},${Y(y0)} L${p[0][0].toFixed(1)},${Y(y0)} Z" fill="url(#${id}${se.area === true ? 'primary' : se.area})"/>`;
        s += `<path class="ch-line c-${esc(se.cls)} ${se.dash ? 'dash' : ''}" d="${d}"/>`;
      }
      if (se.dots) se.pts.forEach((q, i) => { s += `<circle class="ch-hit pt" tabindex="0" cx="${p[i][0]}" cy="${p[i][1]}" r="13" data-tip="${esc(q[2] || q[1])}"/><circle class="ch-dot c-${esc(se.cls)}" cx="${p[i][0]}" cy="${p[i][1]}" r="4" pointer-events="none"/>`; });
    });
    s += '</svg>';
    s += `<div class="legend">${o.series.filter(se => se.name).map(se => `<span><i class="c-${esc(se.cls)} ${se.dash ? 'dash' : ''}"></i>${esc(se.name)}</span>`).join('')}</div>`;
    return s;
  };
  PT.hbars = (rows, o = {}) => rows.map(r => `<div class="hbar"><span title="${esc(r.name)}" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${esc(r.name)}</span><div class="tr" role="img" aria-label="${esc(r.name)}: ${esc(r.text)}"><i class="${esc(r.cls || '')}" style="width:${Math.max(2, Math.min(100, r.pct))}%"></i></div><b>${esc(r.text)}</b></div>`).join('');
})();

