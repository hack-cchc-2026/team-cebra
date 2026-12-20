// Propuesta comercial: abre los desplegables al imprimir (para que el PDF lleve la evidencia y las partidas) y el botón «Guardar como PDF».
(function () {
  var abrir = function () { document.querySelectorAll('.pc details').forEach(function (d) { d.setAttribute('open', ''); }); };
  window.addEventListener('beforeprint', abrir);
  document.querySelectorAll('[data-imprimir]').forEach(function (b) { b.addEventListener('click', function () { abrir(); window.print(); }); });
})();
