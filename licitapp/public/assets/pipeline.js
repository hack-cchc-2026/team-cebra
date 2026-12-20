// Piezas comunes de los pipelines (Seguimiento y Cuentas objetivo): vista Tablero/Lista, orden de la tabla e ir a
// una columna del tablero. Cada página arma su lógica propia encima (mover, filtros, panel lateral).
(function () {
  'use strict';
  function $$(sel, raiz) { return Array.prototype.slice.call((raiz || document).querySelectorAll(sel)); }
  var suave = function () { return window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth'; };

  /**
   * Selector Tablero | Lista. Los enlaces [data-cambiar-vista] cambian sin recargar; la vista queda en la URL
   * (?vista=…) y, si no viene en la URL, se usa la última que eligió esta persona en este navegador.
   * Los formularios con <input name="vista"> la conservan al filtrar.
   */
  function vistas(opciones) {
    var raiz = opciones.raiz, clave = opciones.clave;
    function cambiar(vista, recordar) {
      raiz.dataset.vista = vista;
      $$('[data-panel-vista]', raiz).forEach(function (p) { p.hidden = p.dataset.panelVista !== vista; });
      $$('[data-cambiar-vista]', raiz).forEach(function (a) {
        if (a.dataset.cambiarVista === vista) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
      });
      $$('input[name="vista"]', raiz).forEach(function (i) { i.value = vista; });
      var url = new URL(location.href);
      url.searchParams.set('vista', vista);
      history.replaceState(null, '', url);
      if (recordar) { try { localStorage.setItem(clave, vista); } catch (e) { /* sin almacenamiento: solo esta visita */ } }
      if (opciones.alCambiar) opciones.alCambiar(vista);
    }
    raiz.addEventListener('click', function (ev) {
      var a = ev.target.closest('[data-cambiar-vista]');
      if (!a || ev.metaKey || ev.ctrlKey || ev.shiftKey) return;
      ev.preventDefault();
      cambiar(a.dataset.cambiarVista, true);
    });
    if (!new URLSearchParams(location.search).get('vista')) {
      var guardada = null;
      try { guardada = localStorage.getItem(clave); } catch (e) { /* sin almacenamiento */ }
      if (guardada && guardada !== raiz.dataset.vista && $$('[data-panel-vista="' + guardada + '"]', raiz).length) cambiar(guardada, false);
    }
    return { cambiar: cambiar, actual: function () { return raiz.dataset.vista; } };
  }

  /**
   * Orden de la tabla por columna: los botones [data-ordenar] del encabezado ordenan las filas del tbody con
   * valor(fila, clave). Las claves de "descendentes" parten de mayor a menor; otro clic invierte.
   * El desempate usa la clave "desempate" (ascendente), para que el orden sea estable.
   */
  function orden(opciones) {
    var tbody = opciones.tbody, tabla = tbody.closest('table');
    var actual = opciones.inicial || { clave: null, dir: 1 };
    function comparar(x, y) { return typeof x === 'string' ? x.localeCompare(y, 'es') : (x === y ? 0 : (x < y ? -1 : 1)); }
    function ordenar(clave) {
      var dir = actual.clave === clave ? -actual.dir : ((opciones.descendentes || []).indexOf(clave) >= 0 ? -1 : 1);
      actual = { clave: clave, dir: dir };
      var filas = $$(':scope > tr', tbody);
      filas.sort(function (a, b) {
        return comparar(opciones.valor(a, clave), opciones.valor(b, clave)) * dir
          || (opciones.desempate ? comparar(opciones.valor(a, opciones.desempate), opciones.valor(b, opciones.desempate)) : 0);
      });
      filas.forEach(function (f) { tbody.appendChild(f); });
      $$('thead th', tabla).forEach(function (th) {
        var b = th.querySelector('[data-ordenar]');
        if (b && b.dataset.ordenar === clave) th.setAttribute('aria-sort', dir === 1 ? 'ascending' : 'descending'); else th.removeAttribute('aria-sort');
      });
    }
    tabla.querySelector('thead').addEventListener('click', function (ev) {
      var b = ev.target.closest('[data-ordenar]');
      if (b) ordenar(b.dataset.ordenar);
    });
    return { ordenar: ordenar };
  }

  /** Lleva el tablero hasta una columna (desplazamiento horizontal y vertical) y la resalta un momento. */
  function irAColumna(tablero, carril) {
    tablero.scrollTo({ left: tablero.scrollLeft + carril.getBoundingClientRect().left - tablero.getBoundingClientRect().left, behavior: suave() });
    tablero.scrollIntoView({ block: 'nearest', behavior: suave() });
    carril.classList.remove('resaltado');
    void carril.offsetWidth;
    carril.classList.add('resaltado');
  }

  /** Monto abreviado como montoCorto() de PHP: "$12,5 M", "$350 mil". */
  function montoCorto(v) {
    if (!v) return '$0';
    if (v >= 1e6) {
      var m = v / 1e6;
      return '$' + (v >= 1e7 ? Math.round(m).toLocaleString('es-CL') : String(Math.round(m * 10) / 10).replace('.', ',')) + ' M';
    }
    return '$' + Math.round(v / 1000).toLocaleString('es-CL') + ' mil';
  }

  /** Aviso breve; con accion = {texto, fn} muestra un botón (p. ej. "Deshacer") y dura más. */
  var toastTimer;
  function toast(texto, error, accion) {
    var t = document.getElementById('toast');
    if (!t) return;
    t.textContent = '';
    var span = document.createElement('span');
    span.textContent = texto;
    t.appendChild(span);
    if (accion) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'toast-accion';
      b.textContent = accion.texto;
      b.addEventListener('click', function () { ocultarToast(t); accion.fn(); });
      t.appendChild(b);
    }
    t.setAttribute('role', error ? 'alert' : 'status');
    t.classList.add('visible');
    // Como "popover" queda por encima del panel lateral (que es modal); sin soporte, se ve igual sin él.
    if (t.showPopover) {
      t.setAttribute('popover', 'manual');
      if (t.matches(':popover-open')) t.hidePopover();
      t.showPopover();
    }
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { ocultarToast(t); }, accion ? 8000 : (error ? 6000 : 3500));
  }

  function ocultarToast(t) {
    t.classList.remove('visible');
    if (t.hidePopover && t.matches(':popover-open')) t.hidePopover();
  }

  /** En celular el tablero muestra una sola columna: esta. En escritorio no cambia nada visible. */
  function columnaMovil(tablero, clave) {
    tablero.dataset.carrilMovil = clave;
    $$('.carril', tablero).forEach(function (c) { c.classList.toggle('en-movil', c.dataset.carril === clave); });
  }

  /**
   * Días en la etapa (diasEtapaHtml en PHP): al mover, la tarjeta o la fila parte de nuevo en "hoy", igual que en el
   * servidor (también al deshacer, que es otro cambio de etapa). Cada elemento puede tener data-orden-dias para ordenar.
   */
  function reiniciarDias(elementos) {
    elementos.forEach(function (el) {
      if (!el) return;
      if (el.dataset.ordenDias !== undefined) el.dataset.ordenDias = '0';
      $$('.dias-etapa', el).forEach(function (d) {
        d.dataset.diasEtapa = '0';
        d.removeAttribute('data-estancada');
        d.removeAttribute('data-limite');
        d.title = 'Llegó hoy a esta etapa';
        d.lastElementChild.textContent = 'hoy';
      });
    });
  }

  /** "N sin avanzar" en la cabecera de cada columna que tiene plazo ([data-estancadas]); oculto si no hay. */
  function contarEstancadas(tablero) {
    $$('.carril', tablero).forEach(function (c) {
      var aviso = c.querySelector('[data-estancadas]');
      if (!aviso) return;
      var n = $$('.tarjeta:not([hidden]):not(.saliendo) .dias-etapa[data-estancada]', c).length;
      aviso.hidden = !n;
      aviso.textContent = n + ' sin avanzar';
      aviso.title = n === 1 ? 'Una tarjeta lleva más de lo esperado en esta etapa' : n + ' tarjetas llevan más de lo esperado en esta etapa';
    });
  }

  window.Pipeline = { vistas: vistas, orden: orden, irAColumna: irAColumna, columnaMovil: columnaMovil, toast: toast,
    reiniciarDias: reiniciarDias, contarEstancadas: contarEstancadas, montoCorto: montoCorto };
})();
