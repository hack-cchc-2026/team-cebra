// Pipeline de seguimiento: vista Tablero (arrastrar entre etapas) y vista Lista (tabla ordenable, etapa en la fila),
// panel lateral (etapa, responsable, pasos y nota), filtros y "Deshacer". La tarjeta es la fuente de verdad: la fila
// de la lista se repinta desde ella. Cada cambio se confirma con el servidor; si falla, todo vuelve a su lugar.
(function () {
  'use strict';
  var tablero = document.getElementById('tablero');
  if (!tablero) return;
  var datos = JSON.parse(document.getElementById('datos-seguimiento').textContent);
  var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  var accionUrl = (document.body.dataset.base || '') + 'accion.php';
  var cajon = document.getElementById('cajon');
  var notaCampo = document.getElementById('cajon-nota');
  var SIGUIENTE = { interesa: 'preparando', preparando: 'postulada' };
  var ABIERTAS = ['interesa', 'preparando'];
  var CARRIL = { interesa: 'interesa', preparando: 'preparando', postulada: 'postulada', ganada: 'resultado', perdida: 'resultado' };
  var RESULTADOS = ['ganada', 'perdida'];
  var ETAPAS = ['interesa', 'preparando', 'postulada', 'ganada', 'perdida'];
  var LIMITE_RESULTADOS = Number(tablero.dataset.limiteResultados) || 8;
  var actual = null;
  var notaGuardada = '';

  function $(sel, raiz) { return (raiz || document).querySelector(sel); }
  function $$(sel, raiz) { return Array.prototype.slice.call((raiz || document).querySelectorAll(sel)); }
  var listaFilas = document.getElementById('lista-filas');
  function tarjeta(codigo) { return $('.tarjeta[data-codigo="' + CSS.escape(codigo) + '"]', tablero); }
  function fila(codigo) { return listaFilas && $('.fila-pipeline[data-codigo="' + CSS.escape(codigo) + '"]', listaFilas); }
  function abierta(etapa) { return ABIERTAS.indexOf(etapa) >= 0; }
  function normalizar(t) { return String(t || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); }

  var montoCorto = Pipeline.montoCorto;


  var toast = Pipeline.toast;

  function enviar(codigo, cambios) {
    return fetch(accionUrl, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify({ codigo: codigo, cambios: cambios })
    }).then(function (r) {
      if (r.status === 401 || r.status === 419 || r.redirected) return { ok: false, error: 'Tu sesión expiró. Recarga la página para volver a ingresar.' };
      return r.json().catch(function () { return { ok: false, error: 'No pudimos guardar el cambio. Inténtalo de nuevo.' }; });
    }).catch(function () { return { ok: false, error: 'Sin conexión. El cambio no se guardó; vuelve a intentarlo.' }; });
  }

  // ---------------------------------------------------------------- tarjetas y totales
  function pintarEtapa(card, etapa) {
    card.dataset.etapa = etapa;
    var plazo = $('.tarjeta-plazo span', card);
    if (plazo) plazo.textContent = abierta(etapa) ? plazo.parentNode.dataset.abierta : plazo.parentNode.dataset.oficial;
    var boton = $('.tarjeta-avanzar', card);
    if (SIGUIENTE[etapa]) {
      if (!boton) {
        boton = document.createElement('button');
        boton.type = 'button';
        boton.className = 'tarjeta-avanzar';
        boton.innerHTML = '<span class="ico" style="font-size:18px" aria-hidden="true">&#xbc93;</span>';
        $('.tarjeta-pie', card).appendChild(boton);
      }
      boton.dataset.mover = SIGUIENTE[etapa];
      boton.title = 'Mover a ' + datos.etapas[SIGUIENTE[etapa]];
      boton.setAttribute('aria-label', boton.title);
    } else if (boton) {
      boton.remove();
    }
    pintarFila(card);
  }

  // La fila de la lista copia la etapa, el responsable y los pasos de su tarjeta.
  function pintarFila(card) {
    var f = fila(card.dataset.codigo);
    if (!f) return;
    var etapa = card.dataset.etapa;
    f.dataset.etapa = etapa;
    f.dataset.ordenEtapa = String(ETAPAS.indexOf(etapa));
    f.dataset.responsable = card.dataset.responsable || '';
    f.classList.toggle('saliendo', card.classList.contains('saliendo'));
    var sel = $('[data-cambiar-etapa]', f);
    if (sel && ETAPAS.indexOf(etapa) >= 0) sel.value = etapa;
    var d = datos.tarjetas[card.dataset.codigo];
    if (!d) return;
    var u = d.responsable_id && datos.usuarios[d.responsable_id];
    var av = $('.mini-avatar', f), nombre = $('.fila-responsable-nombre', f);
    av.classList.toggle('sin-asignar', !u);
    av.textContent = u ? u.iniciales : '+';
    nombre.textContent = u ? u.nombre : 'Sin asignar';
    nombre.classList.toggle('tenue', !u);
    f.dataset.ordenResponsable = u ? u.nombre.toLowerCase() : '';
    var n = d.preparacion.length;
    f.dataset.ordenPasos = String(n);
    $('.fila-pasos-barra span', f).style.width = Math.round(100 * n / datos.pasos) + '%';
    $('.fila-pasos-n', f).textContent = n + '/' + datos.pasos;
    $('.fila-pasos', f).title = n + ' de ' + datos.pasos + ' pasos de la oferta';
  }

  function pintarDatos(card, d) {
    var pasos = $('.dato-pasos', card);
    pasos.classList.toggle('vacio-dato', !d.preparacion.length);
    $('span', pasos).textContent = d.preparacion.length + '/' + datos.pasos;
    $('.dato-nota', card).hidden = !d.nota;
    var u = d.responsable_id && datos.usuarios[d.responsable_id];
    var av = $('.mini-avatar', card);
    av.classList.toggle('sin-asignar', !u);
    av.textContent = u ? u.iniciales : '+';
    av.title = u ? 'Responsable: ' + u.nombre : 'Sin responsable';
    card.dataset.responsable = d.responsable_id || '';
    pintarFila(card);
  }

  function insertar(card, etapa) {
    var zona = $('[data-lista="' + etapa + '"]', tablero);
    var ref = null;
    if (RESULTADOS.indexOf(etapa) >= 0) {
      ref = $('.tarjeta', zona);
    } else {
      var ts = Number(card.dataset.cierre) || Infinity;
      $$('.tarjeta', zona).some(function (o) {
        if (o !== card && (Number(o.dataset.cierre) || Infinity) > ts) { ref = o; return true; }
        return false;
      });
    }
    zona.insertBefore(card, ref || $('.zona-vacia', zona));
  }

  function destacar(card) {
    card.classList.remove('recien');
    void card.offsetWidth;
    card.classList.add('recien');
  }

  function poner(sel, texto) { $$(sel).forEach(function (el) { el.textContent = texto; }); }

  function recalcular() {
    var total = { interesa: [0, 0], preparando: [0, 0], postulada: [0, 0], ganada: [0, 0], perdida: [0, 0] };
    var juego = [0, 0];
    var semana = 0;
    $$('.tarjeta:not(.saliendo)', tablero).forEach(function (c) {
      var e = c.dataset.etapa, v = Number(c.dataset.monto) || 0, activa = c.dataset.activa === '1';
      var dias = c.dataset.dias === '' ? null : Number(c.dataset.dias);
      total[e][0]++; total[e][1] += v;
      if ((abierta(e) && activa) || e === 'postulada') { juego[0]++; juego[1] += v; }
      if (abierta(e) && activa && dias !== null && dias >= 0 && dias <= 7) semana++;
    });
    // Los resultados antiguos no están en la página: se suman desde los totales del servidor.
    $$('.tarjeta.excedente', tablero).forEach(function (c) { c.classList.remove('excedente'); });
    RESULTADOS.forEach(function (e) {
      var lista = $('[data-lista="' + e + '"]', tablero);
      total[e][0] += Number(lista.dataset.ocultas) || 0;
      total[e][1] += Number(lista.dataset.valorOculto) || 0;
      $$('.tarjeta:not(.saliendo)', lista).forEach(function (c, i) { c.classList.toggle('excedente', i >= LIMITE_RESULTADOS); });
    });
    Object.keys(total).forEach(function (e) {
      poner('[data-cuenta-etapa="' + e + '"]', total[e][0].toLocaleString('es-CL'));
      poner('[data-valor-etapa="' + e + '"]', montoCorto(total[e][1]));
    });
    poner('[data-cuenta-carril="interesa"]', total.interesa[0]);
    poner('[data-cuenta-carril="preparando"]', total.preparando[0]);
    poner('[data-cuenta-carril="postulada"]', total.postulada[0]);
    poner('[data-cuenta-carril="resultado"]', (total.ganada[0] + total.perdida[0]).toLocaleString('es-CL'));
    var resueltas = total.ganada[0] + total.perdida[0];
    poner('[data-indicador="en-juego"]', montoCorto(juego[1]));
    poner('[data-indicador="en-juego-n"]', juego[0] + (juego[0] === 1 ? ' licitación abierta o postulada' : ' licitaciones abiertas o postuladas'));
    poner('[data-indicador="semana"]', semana);
    poner('[data-indicador="tasa"]', resueltas ? Math.round(100 * total.ganada[0] / resueltas) + '%' : '—');
    poner('[data-indicador="tasa-detalle"]', resueltas ? total.ganada[0] + ' de ' + resueltas + ' resueltas' : 'Aún sin resultados');
    poner('[data-indicador="ganado"]', montoCorto(total.ganada[1]));
    poner('[data-indicador="ganado-n"]', total.ganada[0] + (total.ganada[0] === 1 ? ' adjudicación' : ' adjudicaciones'));
    $$('[data-lista]', tablero).forEach(function (z) { z.classList.toggle('vacia', !$('.tarjeta:not(.saliendo)', z)); });
    $$('.pipeline-etapas [data-etapa]').forEach(function (li) { li.style.setProperty('--peso', Math.max(1, total[li.dataset.etapa][0])); });
  }

  // ---------------------------------------------------------------- mover entre etapas
  function mover(codigo, etapa, silencio) {
    var card = tarjeta(codigo);
    if (!card || card.dataset.etapa === etapa) return;
    var antes = card.dataset.etapa;
    var padre = card.parentNode;
    var sig = card.nextSibling;
    var aviso = $('.tarjeta-aviso', card);
    var sale = !CARRIL[etapa];

    function aplicar() {
      if (aviso) aviso.remove();
      if (sale) {
        card.classList.add('saliendo');
        pintarFila(card);
        if (actual === codigo) cajon.close();
      } else {
        pintarEtapa(card, etapa);
        insertar(card, etapa);
        if (RESULTADOS.indexOf(etapa) >= 0) verResultado(etapa);
        destacar(card);
      }
      recalcular();
      filtrar();
      if (actual === codigo && cajon.open) pintarCajon();
    }
    function restaurar() {
      card.classList.remove('saliendo');
      pintarFila(card);
      pintarEtapa(card, antes);
      if (sig && sig.parentNode === padre) padre.insertBefore(card, sig); else insertar(card, antes);
      if (RESULTADOS.indexOf(antes) >= 0) verResultado(antes);
      if (aviso) $('.tarjeta-pie', card).insertAdjacentElement('afterend', aviso);
      destacar(card);
      recalcular();
      filtrar();
      if (actual === codigo && cajon.open) pintarCajon();
    }

    aplicar();
    enviar(codigo, { seguimiento: etapa }).then(function (r) {
      if (!r.ok) {
        restaurar();
        toast(r.error || 'No se pudo mover la tarjeta.', true);
        return;
      }
      sincronizar(codigo, r.decision);
      Pipeline.reiniciarDias([card, fila(codigo)]);
      Pipeline.contarEstancadas(tablero);
      if (silencio) return;
      var texto = etapa === 'descartada' ? 'Archivada: ya no aparece en el tablero.'
        : etapa === 'nueva' ? 'Dejaste de seguirla.'
        : etapa === 'ganada' ? '¡Felicitaciones! Quedó como ganada.'
        : 'Movida a ' + datos.etapas[etapa] + '.';
      toast(texto, false, {
        texto: 'Deshacer',
        fn: function () {
          restaurar();
          enviar(codigo, { seguimiento: antes }).then(function (r2) {
            if (!r2.ok) { toast(r2.error || 'No se pudo deshacer. Recarga la página.', true); return; }
            sincronizar(codigo, r2.decision);
            Pipeline.reiniciarDias([card, fila(codigo)]);
            Pipeline.contarEstancadas(tablero);
            toast('Listo, volvió a ' + datos.etapas[antes] + '.');
          });
        }
      });
    });
  }

  function sincronizar(codigo, decision) {
    var d = datos.tarjetas[codigo];
    if (!d || !decision) return;
    d.preparacion = decision.preparacion || [];
    d.responsable_id = decision.responsable_id;
    d.nota = decision.nota || '';
    var card = tarjeta(codigo);
    if (card) pintarDatos(card, d);
  }

  // ---------------------------------------------------------------- panel lateral
  function poner_c(clave, texto) { var el = $('[data-c="' + clave + '"]', cajon); if (el) el.textContent = texto; }

  function abrir(codigo) {
    var d = datos.tarjetas[codigo];
    if (!d || !tarjeta(codigo)) return;
    actual = codigo;
    notaCampo.value = d.nota;
    notaGuardada = d.nota;
    poner_c('nota-estado', '');
    pintarCajon();
    if (!cajon.open) cajon.showModal();
  }

  function pintarCajon() {
    var d = datos.tarjetas[actual], card = tarjeta(actual);
    if (!d || !card) return;
    poner_c('codigo', actual);
    poner_c('estado', d.estado || 'Sin estado');
    poner_c('nombre', d.nombre);
    poner_c('meta', d.meta);
    poner_c('cierre', d.cierre);
    poner_c('monto', d.monto);
    poner_c('score', d.score === null ? 'Sin calcular' : d.score + ' de 100');
    poner_c('actividad', d.actividad);
    $('[data-c="ficha"]', cajon).href = d.ficha;
    $('[data-c="oferta"]', cajon).href = d.oferta;
    var mp = $('[data-c="link"]', cajon);
    mp.hidden = !d.link;
    if (d.link) mp.href = d.link;
    $$('.selector-etapa [data-etapa]', cajon).forEach(function (b) {
      b.setAttribute('aria-checked', String(b.dataset.etapa === card.dataset.etapa));
    });
    $('#cajon-responsable').value = d.responsable_id ? String(d.responsable_id) : '';
    $$('.pasos-oferta input', cajon).forEach(function (i) { i.checked = d.preparacion.indexOf(i.value) >= 0; });
    poner_c('progreso', d.preparacion.length + ' de ' + datos.pasos);
    $('[data-c="barra"]', cajon).style.width = Math.round(100 * d.preparacion.length / datos.pasos) + '%';
  }

  function guardar(cambios, mensaje) {
    var codigo = actual;
    return enviar(codigo, cambios).then(function (r) {
      if (!r.ok) {
        toast(r.error || 'No se pudo guardar.', true);
        if (actual === codigo) pintarCajon();
        return r;
      }
      sincronizar(codigo, r.decision);
      if (actual === codigo && cajon.open) pintarCajon();
      if (mensaje) toast(mensaje);
      return r;
    });
  }

  function guardarNota(alCerrar) {
    var codigo = actual, texto = notaCampo.value;
    if (texto.trim() === notaGuardada.trim()) return;
    notaGuardada = texto;
    poner_c('nota-estado', 'Guardando…');
    enviar(codigo, { nota: texto }).then(function (r) {
      if (!r.ok) { notaGuardada = ''; poner_c('nota-estado', ''); toast(r.error || 'No se pudo guardar la nota.', true); return; }
      sincronizar(codigo, r.decision);
      poner_c('nota-estado', 'Guardada');
      if (alCerrar) toast('Nota guardada.');
    });
  }

  cajon.addEventListener('click', function (ev) {
    if (ev.target === cajon || ev.target.closest('[data-cerrar]')) { cajon.close(); return; }
    var etapa = ev.target.closest('.selector-etapa [data-etapa]');
    if (etapa) { mover(actual, etapa.dataset.etapa); return; }
    if (ev.target.closest('[data-guardar-nota]')) { guardarNota(false); return; }
    if (ev.target.closest('[data-dejar]')) { mover(actual, 'nueva'); }
  });
  cajon.addEventListener('change', function (ev) {
    if (ev.target.id === 'cajon-responsable') {
      guardar({ responsable_id: ev.target.value ? Number(ev.target.value) : null },
        ev.target.value ? 'Responsable: ' + ev.target.selectedOptions[0].textContent + '.' : 'Quedó sin responsable.');
    } else if (ev.target.closest('.pasos-oferta')) {
      var lista = $$('.pasos-oferta input:checked', cajon).map(function (i) { return i.value; });
      datos.tarjetas[actual].preparacion = lista;
      pintarCajon();
      guardar({ preparacion: lista }, lista.length === datos.pasos ? '¡Oferta lista! Completaste todos los pasos.' : null);
    }
  });
  cajon.addEventListener('close', function () { guardarNota(true); actual = null; });
  cajon.addEventListener('keydown', function (ev) {
    if ((ev.metaKey || ev.ctrlKey) && ev.key === 'Enter' && ev.target === notaCampo) guardarNota(false);
  });

  // ---------------------------------------------------------------- clics, teclado y arrastre
  document.addEventListener('click', function (ev) {
    var abrirEn = ev.target.closest('[data-abrir]');
    if (abrirEn) {
      if (ev.metaKey || ev.ctrlKey || ev.shiftKey) return; // nueva pestaña: deja abrir la ficha
      ev.preventDefault();
      abrir(abrirEn.dataset.abrir);
      return;
    }
    var etapaEn = ev.target.closest('[data-ir-etapa]');
    if (etapaEn) { irAEtapa(etapaEn.dataset.irEtapa); return; }
    var f = ev.target.closest('.fila-pipeline');
    if (f && !ev.target.closest('a, select, label, button')) { abrir(f.dataset.codigo); return; }
    var pestana = ev.target.closest('[data-ver-resultado]');
    if (pestana) { verResultado(pestana.dataset.verResultado); return; }
    var card = ev.target.closest('.tarjeta');
    if (!card || !tablero.contains(card)) return;
    var boton = ev.target.closest('[data-mover]');
    if (boton) { mover(card.dataset.codigo, boton.dataset.mover); return; }
    if (!ev.target.closest('a')) abrir(card.dataset.codigo);
  });
  tablero.addEventListener('keydown', function (ev) {
    if (ev.target.classList && ev.target.classList.contains('tarjeta') && (ev.key === 'Enter' || ev.key === ' ')) {
      ev.preventDefault();
      abrir(ev.target.dataset.codigo);
    }
  });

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

  // ---------------------------------------------------------------- resultados: una lista a la vez
  function verResultado(etapa) {
    $$('[data-ver-resultado]', tablero).forEach(function (b) { b.setAttribute('aria-selected', String(b.dataset.verResultado === etapa)); });
    RESULTADOS.forEach(function (e) { $('[data-lista="' + e + '"]', tablero).hidden = e !== etapa; });
  }

  // ---------------------------------------------------------------- filtros
  var filtroTexto = document.getElementById('filtro-texto');
  var filtroResponsable = document.getElementById('filtro-responsable');
  var filtroSemana = document.getElementById('filtro-semana');
  var filtroEtapa = document.getElementById('filtro-etapa');
  var totalVisible = document.getElementById('pipeline-total');
  var avisoFiltro = document.getElementById('tablero-filtrado');
  function filtrar() {
    var texto = normalizar(filtroTexto.value.trim()), resp = filtroResponsable.value, semana = filtroSemana.checked, etapa = filtroEtapa.value;
    var total = 0, visibles = 0, valor = 0;
    // Las señales (aún sin licitación) se filtran por texto y responsable; nunca "cierran en 7 días".
    $$('.tarjeta:not(.saliendo), .senal', tablero).forEach(function (c) {
      var dias = c.dataset.dias === '' ? null : Number(c.dataset.dias);
      var ok = (!texto || normalizar(c.dataset.busqueda).indexOf(texto) >= 0)
        && (!resp || (resp === 'sin' ? !c.dataset.responsable : c.dataset.responsable === resp))
        && (!semana || (abierta(c.dataset.etapa) && c.dataset.activa === '1' && dias !== null && dias >= 0 && dias <= 7))
        && (!etapa || c.dataset.etapa === etapa);
      c.hidden = !ok;
      var f = c.dataset.codigo && fila(c.dataset.codigo);
      if (f) f.hidden = !ok;
      if (!c.classList.contains('tarjeta')) return;
      total++;
      if (ok) { visibles++; valor += Number(c.dataset.monto) || 0; }
    });
    var activo = texto || resp || semana || etapa;
    guardarFiltrosEnUrl();
    Pipeline.contarEstancadas(tablero);
    totalVisible.textContent = (activo ? visibles + ' de ' + total : total) + (total === 1 ? ' licitación' : ' licitaciones') + ' · ' + montoCorto(valor);
    $$('.pipeline-etapas [data-ir-etapa]').forEach(function (b) { b.setAttribute('aria-pressed', String(b.dataset.irEtapa === etapa)); });
    var vacia = $('.lista-vacia');
    if (vacia) {
      vacia.hidden = !!$('.fila-pipeline:not([hidden]):not(.saliendo)', listaFilas);
      $('[data-lista-vacia-titulo]', vacia).textContent = total ? 'Ninguna licitación coincide con los filtros' : 'Aún no sigues licitaciones';
      $('[data-lista-vacia-texto]', vacia).textContent = total ? 'Prueba con otro responsable, etapa o texto.' : 'Marca una oportunidad como Interesa para verla aquí.';
    }
    tablero.classList.toggle('filtrado', !!activo);
    avisoFiltro.hidden = !activo;
    if (activo) {
      avisoFiltro.innerHTML = '';
      avisoFiltro.appendChild(document.createTextNode('Mostrando ' + visibles + ' de ' + total + ' tarjetas. '));
      var limpiar = document.createElement('button');
      limpiar.type = 'button';
      limpiar.className = 'btn-enlace';
      limpiar.textContent = 'Quitar filtros';
      limpiar.addEventListener('click', function () { filtroTexto.value = ''; filtroResponsable.value = ''; filtroSemana.checked = false; filtroEtapa.value = ''; filtrar(); });
      avisoFiltro.appendChild(limpiar);
    }
  }
  filtroTexto.addEventListener('input', filtrar);
  filtroResponsable.addEventListener('change', filtrar);
  filtroSemana.addEventListener('change', filtrar);
  filtroEtapa.addEventListener('change', filtrar);

  // ---------------------------------------------------------------- vistas: tablero o lista (pipeline.js)
  var raizVista = $('.vista-seguimiento');
  var vistas = Pipeline.vistas({ raiz: raizVista, clave: 'licitapp:seguimiento-vista' });

  // Clic en una etapa del resumen: en el tablero lleva a su columna; en la lista, filtra (otro clic lo quita).
  function irAEtapa(etapa) {
    if (vistas.actual() === 'lista') {
      filtroEtapa.value = filtroEtapa.value === etapa ? '' : etapa;
      filtrar();
      return;
    }
    var clave = CARRIL[etapa];
    if (RESULTADOS.indexOf(etapa) >= 0) verResultado(etapa);
    verCarril(clave);
    Pipeline.irAColumna(tablero, $('.carril[data-carril="' + clave + '"]', tablero));
  }

  // ---------------------------------------------------------------- lista: ordenar por columna (pipeline.js)
  // Montos, afinidad y avance parten de mayor a menor; sin responsable o sin cierre, al final.
  if (listaFilas) {
    Pipeline.orden({
      tbody: listaFilas,
      inicial: { clave: 'etapa', dir: 1 },
      descendentes: ['monto', 'score', 'pasos'],
      desempate: 'cierre',
      valor: function (f, clave) {
        if (clave === 'monto') return Number(f.dataset.monto) || 0;
        if (clave === 'cierre') return f.dataset.cierre === '' ? Infinity : Number(f.dataset.cierre);
        // Por etapa y, dentro de cada una, lo que lleva más días primero.
        if (clave === 'etapa') return (Number(f.dataset.ordenEtapa) || 0) * 1e5 - (Number(f.dataset.ordenDias) || 0);
        if (clave === 'pasos') return Number(f.dataset.ordenPasos) || 0;
        if (clave === 'score') return f.dataset.ordenScore === '' ? -1 : Number(f.dataset.ordenScore);
        return (clave === 'nombre' ? f.dataset.ordenNombre : f.dataset.ordenResponsable) || '\uffff';
      }
    });
  }
  if (listaFilas) {
    listaFilas.addEventListener('change', function (ev) {
      var sel = ev.target.closest('[data-cambiar-etapa]');
      if (sel) mover(sel.dataset.cambiarEtapa, sel.value);
    });
  }

  // Etapas: en celular muestra una columna; en escritorio permite llegar a las que quedan fuera de vista.
  var botonesCarril = $$('[data-ver-carril]');
  function verCarril(clave) {
    Pipeline.columnaMovil(tablero, clave);
    botonesCarril.forEach(function (b) { b.setAttribute('aria-pressed', String(b.dataset.verCarril === clave)); });
  }
  botonesCarril.forEach(function (b) { b.addEventListener('click', function () {
    verCarril(b.dataset.verCarril);
    if (window.matchMedia('(min-width: 701px)').matches) {
      var carril = $('.carril[data-carril="' + b.dataset.verCarril + '"]', tablero);
      tablero.scrollTo({ left: tablero.scrollLeft + carril.getBoundingClientRect().left - tablero.getBoundingClientRect().left,
        behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' });
    }
  }); });
  var primero = $$('.carril', tablero).filter(function (c) { return $('.tarjeta, .senal', c); })[0];
  verCarril(primero ? primero.dataset.carril : 'interesa');

  // Filtros en la URL (?q=…&responsable=…&etapa=…&cierran=7): sobreviven a recargar y se pueden compartir.
  // Un valor que no existe en el selector (p. ej. un usuario que ya no está) se ignora.
  function guardarFiltrosEnUrl() {
    var url = new URL(location.href);
    var valores = { q: filtroTexto.value.trim(), responsable: filtroResponsable.value, etapa: filtroEtapa.value, cierran: filtroSemana.checked ? '7' : '' };
    Object.keys(valores).forEach(function (k) { if (valores[k]) url.searchParams.set(k, valores[k]); else url.searchParams.delete(k); });
    if (url.href !== location.href) history.replaceState(null, '', url);
  }
  function opcionValida(select, valor) { return Array.prototype.some.call(select.options, function (o) { return o.value === valor; }); }
  var params = new URLSearchParams(location.search);
  filtroTexto.value = (params.get('q') || '').slice(0, 80);
  if (opcionValida(filtroResponsable, params.get('responsable') || '')) filtroResponsable.value = params.get('responsable') || '';
  if (opcionValida(filtroEtapa, params.get('etapa') || '')) filtroEtapa.value = params.get('etapa') || '';
  filtroSemana.checked = params.get('cierran') === '7';
  filtrar();
  if (params.get('abrir')) abrir(params.get('abrir'));
})();
