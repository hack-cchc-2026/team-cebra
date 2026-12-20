// Simulador de "Precios para ganar": ubica una oferta (como % del monto publicado) frente a los precios que ganaron
// en el rubro. Los datos (proporciones ordenadas y percentiles por modalidad) vienen en #datos-precios.
(function () {
  'use strict';
  var caja = document.querySelector('[data-simulador-precio]');
  var fuente = document.getElementById('datos-precios');
  if (!caja || !fuente) return;
  var datos;
  try { datos = JSON.parse(fuente.textContent); } catch (e) { return; }

  var MIN = 0.3, MAX = 1.5;
  var monto = caja.querySelector('[name="monto"]');
  var oferta = caja.querySelector('[name="oferta"]');
  var rotuloMonto = caja.querySelector('[data-rotulo-monto]');
  var banda = caja.querySelector('[data-banda]');
  var mediana = caja.querySelector('[data-mediana]');
  var marca = caja.querySelector('[data-marca]');
  var resultado = caja.querySelector('[data-resultado]');
  var NOMBRES = { licitaciones: ['licitación', 'monto estimado', 'el ganador ofertó'], compra_agil: ['Compra Ágil', 'monto disponible', 'la ganadora cotizó'] };

  function numero(input) { return parseInt(String(input.value).replace(/\D/g, ''), 10) || 0; }
  function pesos(n) { return '$' + Math.round(n).toLocaleString('es-CL'); }
  function pct(p) { return Math.round(p * 100) + ' %'; }
  function posicion(p) { return (Math.min(MAX, Math.max(MIN, p)) - MIN) / (MAX - MIN) * 100; }
  function modalidad() { return (caja.querySelector('[name="modalidad"]:checked') || {}).value || 'licitaciones'; }
  function formatear(input) {
    var n = numero(input);
    input.value = n ? n.toLocaleString('es-CL') : '';
  }
  // Casos en que el ganador cobró lo mismo o más que la proporción p (búsqueda binaria en la lista ordenada).
  function sobre(lista, p) {
    var bajo = 0, alto = lista.length;
    while (bajo < alto) {
      var medio = (bajo + alto) >> 1;
      if (lista[medio] < p) bajo = medio + 1; else alto = medio;
    }
    return lista.length - bajo;
  }

  function pintar() {
    var clave = modalidad(), d = datos[clave], nombre = NOMBRES[clave];
    rotuloMonto.textContent = nombre[1].charAt(0).toUpperCase() + nombre[1].slice(1);
    if (!d || !d.proporciones.length) {
      banda.style.width = '0';
      mediana.hidden = true;
      marca.hidden = true;
      resultado.textContent = 'Aún no hay casos suficientes de ' + nombre[0] + ' en tu rubro con estos filtros.';
      return;
    }
    banda.style.left = posicion(d.p25) + '%';
    banda.style.width = (posicion(d.p75) - posicion(d.p25)) + '%';
    mediana.hidden = false;
    mediana.style.left = posicion(d.mediana) + '%';
    var m = numero(monto), o = numero(oferta);
    var rango = 'entre ' + pct(d.p25) + ' y ' + pct(d.p75) + ' del ' + nombre[1];
    if (!m) {
      marca.hidden = true;
      resultado.textContent = 'En ' + nombre[0] + ', el precio ganador suele estar ' + rango + '.';
      return;
    }
    var tipico = ' El precio ganador suele estar entre ' + pesos(m * d.p25) + ' y ' + pesos(m * d.p75) + ' (mediana ' + pesos(m * d.mediana) + ').';
    if (!o) {
      marca.hidden = true;
      resultado.textContent = 'Para ' + pesos(m) + ' de ' + nombre[1] + ':' + tipico;
      return;
    }
    var p = o / m;
    marca.hidden = false;
    marca.style.left = posicion(p) + '%';
    var casos = sobre(d.proporciones, p);
    var share = Math.round(100 * casos / d.proporciones.length);
    var lectura = p > d.p75 ? ' Está sobre el rango típico: sube el riesgo de perder por precio.'
      : (p < d.p25 ? ' Está bajo el rango típico: revisa que tu margen lo resista.' : ' Está dentro del rango en que se suele ganar.');
    resultado.textContent = 'Tu oferta es el ' + pct(p) + ' del ' + nombre[1] + '. En ' + share + ' % de los casos de tu rubro ' + nombre[2]
      + ' lo mismo o más.' + lectura + tipico;
  }

  [monto, oferta].forEach(function (input) {
    input.addEventListener('input', pintar);
    input.addEventListener('blur', function () { formatear(input); });
  });
  caja.querySelectorAll('[name="modalidad"]').forEach(function (r) { r.addEventListener('change', pintar); });
  pintar();
})();
