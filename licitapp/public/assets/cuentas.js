// Cuentas objetivo como pipeline: mover cuentas entre etapas de relación desde el tablero (arrastrar o botón) o
// desde la lista (selector en la fila). La tarjeta y la fila se mueven juntas; el cambio se confirma con el
// servidor y, si falla, vuelven a su etapa. Vista Tablero/Lista, orden de la tabla y toasts vienen de pipeline.js.
(function () {
  'use strict';
  var raiz = document.querySelector('.vista-cuentas[data-vista]');
  var tablero = document.getElementById('tablero-cuentas');
  if (!raiz || !tablero) return;
  var filas = document.getElementById('lista-cuentas');
  var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  var accionUrl = (document.body.dataset.base || '') + 'cuentas_accion.php';
  var ETAPAS = Array.prototype.map.call(tablero.querySelectorAll('.carril'), function (c) { return c.dataset.carril; });
  var NOMBRES = {};
  tablero.querySelectorAll('.carril').forEach(function (c) { NOMBRES[c.dataset.carril] = c.dataset.nombre; });

  function $(sel, r) { return (r || document).querySelector(sel); }
  function $$(sel, r) { return Array.prototype.slice.call((r || document).querySelectorAll(sel)); }
  function tarjeta(codigo) { return $('.tarjeta[data-codigo="' + CSS.escape(codigo) + '"]', tablero); }
  function fila(codigo) { return filas && $('.fila-pipeline[data-codigo="' + CSS.escape(codigo) + '"]', filas); }

  var vistas = Pipeline.vistas({ raiz: raiz, clave: 'licitapp:cuentas-vista' });
  if (filas) {
    Pipeline.orden({
      tbody: filas,
      inicial: { clave: 'etapa', dir: 1 },
      descendentes: ['potencial'],
      desempate: 'nombre',
      valor: function (f, clave) {
        // Por etapa y, dentro de cada una, la que lleva más días primero.
        if (clave === 'etapa') return ETAPAS.indexOf(f.dataset.etapa) * 1e5 - (Number(f.dataset.ordenDias) || 0);
        if (clave === 'jugada') return f.dataset.ordenJugada === '' ? Infinity : Number(f.dataset.ordenJugada);
        if (clave === 'potencial') return Number(f.dataset.potencial) || 0;
        return (clave === 'nombre' ? f.dataset.ordenNombre : f.dataset.ordenResponsable) || '￿';
      }
    });
  }

  function enviar(codigo, etapa) {
    var datos = new FormData();
    datos.append('accion', 'guardar_cuenta');
    datos.append('codigo', codigo);
    datos.append('etapa', etapa);
    return fetch(accionUrl, {
      method: 'POST', credentials: 'same-origin', body: datos,
      headers: { Accept: 'application/json', 'X-CSRF-Token': csrf }
    }).then(function (r) {
      if (r.status === 419 || r.redirected) return { ok: false, error: 'Tu sesión expiró. Recarga la página para volver a ingresar.' };
      return r.json().catch(function () { return { ok: false, error: 'No pudimos guardar el cambio. Inténtalo de nuevo.' }; });
    }).catch(function () { return { ok: false, error: 'Sin conexión. El cambio no se guardó; vuelve a intentarlo.' }; });
  }

  // ---------------------------------------------------------------- pintar una etapa en tarjeta, fila y totales
  function pintar(codigo, etapa) {
    var card = tarjeta(codigo), f = fila(codigo);
    if (card) {
      card.dataset.etapa = etapa;
      var zona = $('.zona[data-soltar="' + etapa + '"]', tablero);
      zona.insertBefore(card, $('.tarjeta', zona) || $('.zona-vacia', zona));
      var siguiente = ETAPAS[ETAPAS.indexOf(etapa) + 1];
      var boton = $('.tarjeta-avanzar', card);
      boton.hidden = !siguiente;
      if (siguiente) {
        boton.dataset.mover = siguiente;
        boton.title = 'Mover a ' + NOMBRES[siguiente];
        boton.setAttribute('aria-label', boton.title);
      }
      // Menú "Mover a…": todas las etapas menos la actual.
      $$('.mover-opciones [data-mover]', card).forEach(function (b) { b.hidden = b.dataset.mover === etapa; });
      card.classList.remove('recien');
      void card.offsetWidth;
      card.classList.add('recien');
    }
    if (f) {
      f.dataset.etapa = etapa;
      $('[data-cambiar-etapa]', f).value = etapa;
    }
    // La sugerencia "¿Ya es cliente?" se oculta mientras está en Cliente activo (y vuelve si se deshace).
    [card, f].forEach(function (el) { if (el) $$('[data-sugerencia-cliente]', el).forEach(function (s) { s.hidden = etapa === 'cliente'; }); });
    filtrarEtapa();
    recalcular();
  }

  function recalcular() {
    // Columnas: lo que se ve (filtrado). Resumen: todas las cuentas; se ajusta con la diferencia de lo visible.
    var total = 0;
    ETAPAS.forEach(function (e) {
      var zona = $('.zona[data-soltar="' + e + '"]', tablero);
      var n = $$('.tarjeta', zona).length;
      zona.classList.toggle('vacia', !n);
      $$('[data-cuenta-columna="' + e + '"]').forEach(function (el) { el.textContent = n.toLocaleString('es-CL'); });
      var potencial = $$('.tarjeta', zona).reduce(function (s, c) { return s + (Number(c.dataset.potencial) || 0); }, 0);
      $$('[data-potencial-columna="' + e + '"]').forEach(function (el) { el.textContent = Pipeline.montoCorto(potencial); });
    });
    Pipeline.contarEstancadas(tablero);
    $$('.pipeline-etapas [data-etapa]').forEach(function (li) {
      var n = Number(li.querySelector('[data-cuenta-etapa]').textContent.replace(/\D/g, '')) || 0;
      total += n;
      li.style.setProperty('--peso', Math.max(1, n));
    });
    var clientes = $('[data-cuenta-etapa="cliente"]');
    if (clientes) {
      var n = Number(clientes.textContent.replace(/\D/g, '')) || 0;
      $$('[data-indicador="clientes"]').forEach(function (el) { el.textContent = n.toLocaleString('es-CL'); });
      $$('[data-indicador="clientes-pct"]').forEach(function (el) { el.textContent = Math.round(100 * n / Math.max(1, total)) + ' % de tus cuentas'; });
    }
  }

  // Resumen por etapa (todas las cuentas, no solo las filtradas): se ajusta con la cuenta que se mueve.
  function sumarResumen(etapa, delta, potencial) {
    var li = $('.pipeline-etapas [data-etapa="' + etapa + '"]');
    if (!li) return;
    var el = $('[data-cuenta-etapa]', li);
    var n = Math.max(0, (Number(el.textContent.replace(/\D/g, '')) || 0) + delta);
    el.textContent = n.toLocaleString('es-CL');
    $('[data-rotulo-etapa]', li).textContent = n === 1 ? 'cuenta' : 'cuentas';
    li.dataset.potencial = String(Math.max(0, (Number(li.dataset.potencial) || 0) + delta * potencial));
    $('[data-potencial-etapa]', li).textContent = '· ' + Pipeline.montoCorto(Number(li.dataset.potencial)) + '/año';
  }

  // Solo cuando el servidor confirma: si el cambio falla, los días en la etapa no cambian.
  function reiniciarDias(codigo) {
    Pipeline.reiniciarDias([tarjeta(codigo), fila(codigo)]);
    Pipeline.contarEstancadas(tablero);
  }

  // ---------------------------------------------------------------- mover (con deshacer)
  function mover(codigo, etapa, silencio) {
    var origen = (tarjeta(codigo) || fila(codigo) || {}).dataset;
    var antes = origen && origen.etapa;
    if (!antes || antes === etapa || ETAPAS.indexOf(etapa) < 0) return;
    var potencial = Number((tarjeta(codigo) || fila(codigo)).dataset.potencial) || 0;
    function aplicar(desde, hacia) { sumarResumen(desde, -1, potencial); sumarResumen(hacia, 1, potencial); pintar(codigo, hacia); }
    aplicar(antes, etapa);
    enviar(codigo, etapa).then(function (r) {
      if (!r.ok) {
        aplicar(etapa, antes);
        Pipeline.toast(r.error || 'No se pudo mover la cuenta.', true);
        return;
      }
      reiniciarDias(codigo);
      if (silencio) return;
      Pipeline.toast(etapa === 'cliente' ? '¡Bien! Quedó como cliente activo.' : 'Movida a ' + NOMBRES[etapa] + '.', false, {
        texto: 'Deshacer',
        fn: function () {
          aplicar(etapa, antes);
          enviar(codigo, antes).then(function (r2) {
            if (!r2.ok) { aplicar(antes, etapa); Pipeline.toast(r2.error || 'No se pudo deshacer. Recarga la página.', true); return; }
            reiniciarDias(codigo);
            Pipeline.toast('Listo, volvió a ' + NOMBRES[antes] + '.');
          });
        }
      });
    });
  }

  // ---------------------------------------------------------------- clics: avanzar, etapa del resumen, abrir el plan
  // Botón →, menú "Mover a…" y sugerencia de cliente: todos son [data-mover] dentro de una tarjeta o fila.
  function cerrarMenus(excepto) {
    $$('.mover-menu[open]', raiz).forEach(function (d) { if (d !== excepto) d.open = false; });
  }
  raiz.addEventListener('click', function (ev) {
    cerrarMenus(ev.target.closest('.mover-menu'));
    var boton = ev.target.closest('[data-mover]');
    var item = boton && boton.closest('[data-codigo]');
    if (item) {
      var menu = boton.closest('.mover-menu');
      if (menu) menu.open = false;
      mover(item.dataset.codigo, boton.dataset.mover);
      return;
    }
    var etapa = ev.target.closest('[data-ir-etapa]');
    if (etapa) { irAEtapa(etapa.dataset.irEtapa); return; }
    item = ev.target.closest('.tarjeta, .fila-pipeline');
    if (item && !ev.target.closest('a, button, select, label, details')) location.href = item.dataset.plan;
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Escape') return;
    var abierto = $('.mover-menu[open]', raiz);
    if (abierto) { abierto.open = false; abierto.querySelector('summary').focus(); }
  });
  document.addEventListener('click', function (ev) { if (!raiz.contains(ev.target)) cerrarMenus(null); });
  // Al abrir, el menú se ubica sobre el botón (o debajo si no cabe), alineado a su borde derecho.
  raiz.addEventListener('toggle', function (ev) {
    var d = ev.target;
    if (!d.classList || !d.classList.contains('mover-menu') || !d.open) return;
    var r = d.querySelector('summary').getBoundingClientRect(), menu = d.querySelector('.mover-opciones');
    var h = menu.offsetHeight, w = menu.offsetWidth;
    menu.style.left = Math.max(8, Math.min(r.right - w, window.innerWidth - w - 8)) + 'px';
    menu.style.top = (r.top - h - 6 >= 8 ? r.top - h - 6 : Math.min(r.bottom + 6, window.innerHeight - h - 8)) + 'px';
  }, true);
  window.addEventListener('scroll', function () { cerrarMenus(null); }, { passive: true, capture: true });
  tablero.addEventListener('keydown', function (ev) {
    if (ev.target.classList && ev.target.classList.contains('tarjeta') && ev.key === 'Enter') location.href = ev.target.dataset.plan;
  });
  if (filas) {
    filas.addEventListener('change', function (ev) {
      var sel = ev.target.closest('[data-cambiar-etapa]');
      if (sel) mover(sel.dataset.cambiarEtapa, sel.value);
    });
  }

  // Clic en una etapa del resumen: en el tablero lleva a su columna; en la lista muestra solo esa etapa (otro clic quita).
  // El filtro se vuelve a aplicar al mover una cuenta: si sale de la etapa filtrada, su fila se oculta (con "Deshacer").
  var etapaFiltrada = '';
  function filtrarEtapa() {
    if (!filas) return;
    $$('.fila-pipeline', filas).forEach(function (f) { f.hidden = !!etapaFiltrada && f.dataset.etapa !== etapaFiltrada; });
    // En el tablero, la etapa marcada en el resumen es la columna visible en celular: no se toca.
    if (vistas.actual() === 'lista') {
      $$('.pipeline-etapas [data-ir-etapa]').forEach(function (b) { b.setAttribute('aria-pressed', String(b.dataset.irEtapa === etapaFiltrada)); });
    }
    var vacia = $('.lista-vacia', raiz);
    if (vacia) vacia.hidden = !!$('.fila-pipeline:not([hidden])', filas);
  }
  function irAEtapa(etapa) {
    if (vistas.actual() === 'lista') {
      etapaFiltrada = etapaFiltrada === etapa ? '' : etapa;
      filtrarEtapa();
      return;
    }
    Pipeline.columnaMovil(tablero, etapa);
    $$('.pipeline-etapas [data-ir-etapa]').forEach(function (b) { b.setAttribute('aria-pressed', String(b.dataset.irEtapa === etapa)); });
    Pipeline.irAColumna(tablero, $('.carril[data-carril="' + etapa + '"]', tablero));
  }
  // En celular parte por la primera etapa con cuentas.
  var primera = $$('.carril', tablero).filter(function (c) { return $('.tarjeta', c); })[0];
  Pipeline.columnaMovil(tablero, primera ? primera.dataset.carril : ETAPAS[0]);
  Pipeline.contarEstancadas(tablero);

  // ---------------------------------------------------------------- arrastrar entre columnas
  var arrastrada = null;
  function limpiarZonas() { $$('[data-soltar].sobre', tablero).forEach(function (z) { z.classList.remove('sobre'); }); }
  tablero.addEventListener('dragstart', function (ev) {
    var card = ev.target.closest && ev.target.closest('.tarjeta');
    if (!card) return;
    arrastrada = card;
    ev.dataTransfer.effectAllowed = 'move';
    ev.dataTransfer.setData('text/plain', card.dataset.codigo);
    requestAnimationFrame(function () { card.classList.add('arrastrando'); tablero.classList.add('arrastrando'); });
  });
  tablero.addEventListener('dragend', function () {
    if (arrastrada) arrastrada.classList.remove('arrastrando');
    arrastrada = null;
    tablero.classList.remove('arrastrando');
    limpiarZonas();
  });
  tablero.addEventListener('dragover', function (ev) {
    var zona = ev.target.closest('[data-soltar]');
    if (!zona || !arrastrada) return;
    ev.preventDefault();
    ev.dataTransfer.dropEffect = 'move';
    if (!zona.classList.contains('sobre')) { limpiarZonas(); zona.classList.add('sobre'); }
  });
  tablero.addEventListener('dragleave', function (ev) {
    var zona = ev.target.closest('[data-soltar]');
    if (zona && !zona.contains(ev.relatedTarget)) zona.classList.remove('sobre');
  });
  tablero.addEventListener('drop', function (ev) {
    var zona = ev.target.closest('[data-soltar]');
    if (!zona || !arrastrada) return;
    ev.preventDefault();
    limpiarZonas();
    mover(arrastrada.dataset.codigo, zona.dataset.soltar);
  });
})();
