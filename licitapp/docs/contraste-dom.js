/* Ejecutar como expresión con `orca eval --page ID --expression … --json`.
 * Lectura de estilos calculados; no modifica el DOM ni envía formularios.
 * No certifica imágenes, máscaras, pseudo-elementos ni texto solapado: requieren inspección visual.
 * Gradientes RGB opacos: mínimo entre extremos. Colores con alpha: composición sRGB.
 */
(() => {
  const parse = v => {
    const m = v.match(/^rgba?\(([^)]+)\)$/);
    return m ? m[1].split(/[, /]+/).map(Number).concat(m[1].split(/[, /]+/).length === 3 ? [1] : []) : null;
  };
  const over = (a, b) => a.slice(0, 3).map((v, i) => v * a[3] + b[i] * (1 - a[3])).concat(1);
  const lum = a => a.slice(0, 3).map(v => v / 255).map(v => v <= .04045 ? v / 12.92 : ((v + .055) / 1.055) ** 2.4).reduce((s, v, i) => s + v * [.2126, .7152, .0722][i], 0);
  const ratio = (a, b) => (Math.max(lum(a), lum(b)) + .05) / (Math.min(lum(a), lum(b)) + .05);
  const hex = a => '#' + a.slice(0, 3).map(v => Math.round(v).toString(16).padStart(2, '0')).join('');
  function backgrounds(el) {
    if (!el) return [[255, 255, 255, 1]];
    const s = getComputedStyle(el), c = parse(s.backgroundColor) || [0, 0, 0, 0];
    const base = c[3] === 1 ? [c] : backgrounds(el.parentElement).map(b => over(c, b));
    if (s.backgroundImage !== 'none') {
      if (s.backgroundImage.includes('url(')) return [];
      const stops = [...s.backgroundImage.matchAll(/rgba?\([^)]+\)/g)].map(x => parse(x[0]));
      if (stops.length) return stops.flatMap(a => base.map(b => over(a, b)));
    }
    return base;
  }
  const rows = [], seen = new Set();
  for (const el of document.querySelectorAll('body *')) {
    if (!el.getClientRects().length || !el.checkVisibility({checkVisibilityCSS: true, checkOpacity: true}) || el.closest('[disabled],[aria-disabled="true"],.saltar,.sr-only,.visualmente-oculto')) continue;
    const s = getComputedStyle(el);
    const ownText = [...el.childNodes].some(n => n.nodeType === 3 && n.textContent.trim());
    for (const pseudo of [null, ...(el.matches('input[placeholder],textarea[placeholder]') ? ['::placeholder'] : [])]) {
      if (!ownText && !pseudo && !el.matches('input,textarea,select')) continue;
      const style = pseudo ? getComputedStyle(el, pseudo) : s;
      const fg = parse(style.color), bgs = backgrounds(el);
      if (!fg) continue;
      const icon = el.classList.contains('ico');
      const threshold = icon || parseFloat(s.fontSize) >= 24 || (parseFloat(s.fontSize) >= 18.6667 && parseInt(s.fontWeight) >= 700) ? 3 : 4.5;
      const candidates = bgs.map(bg => ({bg, ratio: ratio(over(fg, bg), bg)})).sort((a, b) => a.ratio - b.ratio);
      const worst = candidates[0];
      const row = {selector: el.tagName.toLowerCase() + (el.className ? '.' + String(el.className).trim().split(/\s+/).join('.') : '') + (pseudo || ''), color: hex(fg), background: worst ? hex(worst.bg) : 'imagen: revisión manual', ratio: worst ? +worst.ratio.toFixed(4) : null, threshold, pass: worst ? worst.ratio >= threshold : null, fontSize: s.fontSize};
      const key = JSON.stringify(row);
      if (!seen.has(key)) { rows.push(row); seen.add(key); }
    }
  }
  return {url: location.pathname, viewport: {width: innerWidth, height: innerHeight}, rows, failures: rows.filter(r => r.pass === false), manual: rows.filter(r => r.pass === null)};
})()
