// Solo metadatos desde Licitador.app; el navegador carga la imagen directamente desde Wikimedia.
(function () {
  'use strict';
  const elementos = Array.from(document.querySelectorAll('[data-logo-comprador]'));
  if (!elementos.length) return;
  const consultas = new Map();
  const creditos = new Set();
  const cola = [];
  let trabajando = false;
  const base = document.body.dataset.base || '';

  function urlPermitida(valor, hosts) {
    try {
      const u = new URL(valor);
      return u.protocol === 'https:' && hosts.includes(u.hostname) && !u.username && !u.password && !u.port;
    } catch (_) { return false; }
  }
  function enlace(texto, href) {
    const a = document.createElement('a');
    a.textContent = texto; a.href = href; a.target = '_blank'; a.rel = 'noopener noreferrer';
    return a;
  }
  function acreditar(logo, nombre) {
    if (creditos.has(logo.fuente)) return;
    creditos.add(logo.fuente);
    let caja = document.getElementById('creditos-logos');
    if (!caja) {
      caja = document.createElement('details'); caja.id = 'creditos-logos'; caja.className = 'creditos-logos';
      const titulo = document.createElement('summary'); titulo.textContent = 'Créditos de los logos';
      caja.append(titulo, document.createElement('ul'));
      (document.querySelector('.pie') || document.querySelector('main')).append(caja);
    }
    const li = document.createElement('li');
    li.append(enlace(nombre + ' · Wikimedia Commons', logo.fuente));
    if (logo.autor) li.append(document.createTextNode(' — ' + logo.autor));
    if (logo.credito) li.append(document.createTextNode(' · ' + logo.credito));
    li.append(document.createTextNode(' · '));
    const licenciaUrl = urlPermitida(logo.licencia_url, ['creativecommons.org', 'www.gnu.org', 'commons.wikimedia.org']) ? logo.licencia_url : logo.fuente;
    li.append(enlace(logo.licencia, licenciaUrl));
    if (logo.nota) li.append(document.createTextNode(' · ' + logo.nota));
    caja.querySelector('ul').append(li);
  }
  function mostrar(el, logo) {
    if (!logo || !urlPermitida(logo.url, ['upload.wikimedia.org', 'thumb.wikimedia.org'])
      || !urlPermitida(logo.fuente, ['commons.wikimedia.org'])) return;
    const img = new Image();
    // El nombre de la institución ya está junto al emblema: evitar anunciarlo dos veces.
    img.alt = ''; img.decoding = 'async'; img.referrerPolicy = 'no-referrer'; img.hidden = true;
    img.addEventListener('load', function () {
      if (!img.naturalWidth) return;
      el.querySelector('[data-logo-respaldo]').hidden = true;
      img.hidden = false; el.classList.add('logo-cargado');
      el.title = 'Imagen de Wikimedia Commons' + (logo.nota ? '. ' + logo.nota : '');
      acreditar(logo, el.dataset.logoNombre || 'Comprador');
    }, { once: true });
    img.addEventListener('error', function () { img.remove(); }, { once: true });
    el.append(img); img.src = logo.url;
  }
  async function procesar() {
    if (trabajando) return;
    trabajando = true;
    while (cola.length) {
      const { codigo, resolver } = cola.shift();
      const control = new AbortController();
      const limite = setTimeout(() => control.abort(), 25000);
      try {
        const respuesta = await fetch(base + 'logo_comprador.php?codigo=' + encodeURIComponent(codigo), {
          credentials: 'same-origin', headers: { 'Accept': 'application/json' }, signal: control.signal
        });
        const datos = respuesta.ok && !respuesta.redirected ? await respuesta.json() : null;
        resolver(datos && datos.logo ? datos.logo : null);
      } catch (_) { resolver(null); }
      finally { clearTimeout(limite); }
    }
    trabajando = false;
  }
  function cargar(el) {
    const codigo = el.dataset.logoComprador;
    if (!consultas.has(codigo)) {
      consultas.set(codigo, new Promise(resolve => cola.push({ codigo, resolver: resolve })));
      procesar();
    }
    consultas.get(codigo).then(logo => mostrar(el, logo));
  }
  if ('IntersectionObserver' in window) {
    const observador = new IntersectionObserver(entradas => entradas.forEach(entrada => {
      if (entrada.isIntersecting) { observador.unobserve(entrada.target); cargar(entrada.target); }
    }), { rootMargin: '120px' });
    elementos.forEach(el => observador.observe(el));
  } else elementos.forEach(cargar);
}());
