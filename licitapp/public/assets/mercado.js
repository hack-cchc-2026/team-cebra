// Tu mercado (panel/mercado.php): las pestañas pesadas (Resumen, Dónde competir) se pintan como esqueleto y su
// contenido llega por fetch de ?parcial=1, para no bloquear la pantalla mientras corren las agregaciones. Al filtrar
// (la página se recarga por GET) se conserva la posición de scroll guardándola antes de salir y restaurándola cuando
// el contenido ya está en pantalla. Si el fetch falla, se cae al render síncrono completo (?parcial=full).
(function () {
  'use strict';
  var cont = document.getElementById('mercado-contenido');
  if (!cont || !cont.dataset.parcialUrl) return;
  var CLAVE_SCROLL = 'licitapp:mercado:scroll';

  function restaurarScroll() {
    try {
      var y = sessionStorage.getItem(CLAVE_SCROLL);
      if (y !== null) {
        sessionStorage.removeItem(CLAVE_SCROLL);
        window.scrollTo(0, parseInt(y, 10) || 0);
      }
    } catch (e) { /* sessionStorage no disponible: sin restauración */ }
  }

  function cargar(url) {
    cont.setAttribute('aria-busy', 'true');
    fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { if (!r.ok) { throw new Error('http ' + r.status); } return r.text(); })
      .then(function (html) {
        cont.innerHTML = html;
        cont.removeAttribute('aria-busy');
        cont.classList.add('cargado');
        restaurarScroll();
      })
      .catch(function () {
        // Respaldo: render síncrono completo en la misma página.
        window.location = url.replace(/([?&])parcial=1(?=&|$)/, '$1parcial=full');
      });
  }

  // Guarda la posición antes de que la página se recargue al filtrar.
  window.addEventListener('pagehide', function () {
    try { sessionStorage.setItem(CLAVE_SCROLL, String(window.scrollY || window.pageYOffset || 0)); } catch (e) {}
  });

  cargar(cont.dataset.parcialUrl);
})();
