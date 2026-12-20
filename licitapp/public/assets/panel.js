// Interacciones del panel. Las decisiones se confirman solo al guardarse en el servidor.
(function () {
  'use strict';
  var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  var accionUrl = (document.body.dataset.base || '') + 'accion.php';
  var toastTimer;
  function toast(texto, error) {
    var t = document.getElementById('toast');
    if (!t) return;
    t.setAttribute('role', error ? 'alert' : 'status');
    t.textContent = texto;
    t.classList.add('visible');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { t.classList.remove('visible'); }, error ? 6000 : 3500);
  }
  window.licitappToast = toast;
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
  function ocupado(caja, valor) {
    caja.setAttribute('aria-busy', String(valor));
    caja.querySelectorAll('button, select').forEach(function (el) { el.disabled = valor; });
  }
  function pintar(caja, d) {
    caja.querySelectorAll('[data-relevancia]').forEach(function (b) { b.setAttribute('aria-pressed', String(d.relevancia === b.dataset.relevancia)); });
    var motivo = caja.querySelector('.decision-motivo');
    if (motivo) {
      motivo.hidden = d.relevancia !== 'no_relevante';
      var sel = motivo.querySelector('select');
      if (sel) { sel.value = d.motivo || ''; if (!motivo.hidden && !d.motivo) sel.focus(); }
    }
    var seg = caja.querySelector('[data-campo="seguimiento"]');
    if (seg && d.seguimiento) seg.value = d.seguimiento;
    caja.querySelectorAll('select').forEach(function (el) { el.dataset.guardado = el.value; });
    var tarjeta = caja.closest('.op');
    if (tarjeta) tarjeta.classList.toggle('atenuada', d.relevancia === 'no_relevante' || d.seguimiento === 'descartada');
  }
  document.querySelectorAll('.decision select').forEach(function (el) { el.dataset.guardado = el.value; });
  document.addEventListener('click', function (ev) {
    var boton = ev.target.closest('[data-relevancia]');
    if (boton) {
      var caja = boton.closest('.decision');
      if (caja.getAttribute('aria-busy') === 'true') return;
      var valor = boton.getAttribute('aria-pressed') === 'true' ? '' : boton.dataset.relevancia;
      ocupado(caja, true);
      enviar(caja.dataset.codigo, { relevancia: valor }).then(function (r) {
        ocupado(caja, false);
        if (!r.ok) { toast(r.error || 'No se pudo guardar', true); return; }
        pintar(caja, r.decision);
        toast(valor === 'relevante' ? 'Guardado: esta licitación te sirve.' : valor === 'no_relevante' ? 'Guardado: no aplica. Indica el motivo para mejorar tus coincidencias.' : 'Marca quitada.');
      });
      return;
    }
    var alternar = ev.target.closest('[data-alternar]');
    if (alternar) {
      var abierto = alternar.getAttribute('aria-expanded') !== 'true';
      alternar.setAttribute('aria-expanded', String(abierto));
      document.getElementById(alternar.getAttribute('aria-controls')).classList.toggle('abierto', abierto);
      return;
    }
    var copiar = ev.target.closest('[data-copiar]');
    if (copiar) {
      var objetivo = document.querySelector(copiar.dataset.copiar);
      if (objetivo && navigator.clipboard) navigator.clipboard.writeText(objetivo.textContent.trim()).then(function () { toast('Copiado'); }).catch(function () { toast('No se pudo copiar. Selecciona y copia el texto manualmente.', true); });
    }
    var ver = ev.target.closest('[data-ver-clave]');
    if (ver) {
      var campo = document.getElementById(ver.dataset.verClave);
      var visible = campo.type === 'password';
      campo.type = visible ? 'text' : 'password';
      ver.textContent = visible ? 'Ocultar' : 'Mostrar';
      ver.setAttribute('aria-pressed', String(visible));
      ver.setAttribute('aria-label', visible ? 'Ocultar contraseña' : 'Mostrar contraseña');
    }
  });
  document.addEventListener('change', function (ev) {
    var sel = ev.target.closest('.decision select[data-campo]');
    if (!sel) return;
    var caja = sel.closest('.decision');
    var anterior = sel.dataset.guardado;
    var cambios = {}; cambios[sel.dataset.campo] = sel.value;
    ocupado(caja, true);
    enviar(caja.dataset.codigo, cambios).then(function (r) {
      ocupado(caja, false);
      if (!r.ok) { sel.value = anterior; toast(r.error || 'No se pudo guardar', true); return; }
      pintar(caja, r.decision);
      toast(sel.dataset.campo === 'motivo' ? 'Motivo guardado. Nos ayuda a mejorar tus coincidencias.' : 'Estado de seguimiento actualizado.');
    });
  });
  document.addEventListener('click', function (ev) {
    document.querySelectorAll('details.menu-usuario[open]').forEach(function (d) { if (!d.contains(ev.target)) d.open = false; });
  });

  // Ventanas (<dialog class="modal">): [data-abrir-modal="#id"] abre, [data-cerrar-modal] o un clic fuera cierra.
  // data-abrir-al-cargar las abre al cargar (p. ej. un formulario que volvió con error o un dato que se muestra una vez).
  function abrirModal(d) {
    if (!d || d.open) return;
    d.showModal();
    var foco = d.querySelector('[autofocus], input:not([type=hidden]):not([type=radio]), textarea, select');
    if (foco) foco.focus();
  }
  document.addEventListener('click', function (ev) {
    var abrir = ev.target.closest('[data-abrir-modal]');
    if (abrir) { abrirModal(document.querySelector(abrir.dataset.abrirModal)); return; }
    var cerrar = ev.target.closest('[data-cerrar-modal]');
    if (cerrar) { cerrar.closest('dialog').close(); return; }
    if (ev.target.matches && ev.target.matches('dialog.modal')) ev.target.close();
    // Menús de acciones por fila (<details class="menu-acciones-usuario">): uno abierto a la vez.
    document.querySelectorAll('details.menu-acciones-usuario[open]').forEach(function (d) { if (!d.contains(ev.target)) d.open = false; });
  });
  document.querySelectorAll('dialog.modal[data-abrir-al-cargar]').forEach(abrirModal);

  // Actualización de datos en marcha (menú lateral y página Sistema): el texto se refresca cada 15 s hasta que termina.
  var avances = document.querySelectorAll('[data-estado-actualizacion][data-actualizando]');
  var avance = avances[0];
  if (avance) {
    var consultar = function () {
      fetch(avance.dataset.estadoActualizacion, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (d) {
          if (!d) return;
          avances.forEach(function (el) { el.textContent = d.texto; });
          if (d.abierta) { setTimeout(consultar, 15000); return; }
          avances.forEach(function (el) { el.removeAttribute('data-actualizando'); });
          toast(d.estado === 'completada' ? 'Datos actualizados. Recarga la página para ver lo nuevo.' : 'La actualización terminó con errores; revisa los registros.', d.estado !== 'completada');
        }).catch(function () { setTimeout(consultar, 30000); });
    };
    setTimeout(consultar, 15000);
  }
  // Formularios con data-confirmar piden confirmación antes de enviarse.
  document.addEventListener('submit', function (ev) {
    var msg = ev.target.dataset && ev.target.dataset.confirmar;
    if (msg && !window.confirm(msg)) ev.preventDefault();
  });

  // Con mouse, el menú de la cuenta se abre al pasar encima y se cierra al salir (con margen para cruzar hasta la tarjeta).
  // En táctil y con teclado sigue el clic, Enter y Escape de <details>.
  var conHover = window.matchMedia('(hover: hover) and (pointer: fine)');
  document.querySelectorAll('details.menu-usuario').forEach(function (d) {
    var abrirT = null, cerrarT = null, porHover = false;
    d.addEventListener('pointerenter', function (ev) {
      if (ev.pointerType !== 'mouse' || !conHover.matches) return;
      clearTimeout(cerrarT);
      if (d.open) return;
      abrirT = setTimeout(function () { d.open = true; porHover = true; }, 80);
    });
    d.addEventListener('pointerleave', function (ev) {
      if (ev.pointerType !== 'mouse' || !conHover.matches) return;
      clearTimeout(abrirT);
      if (d.contains(document.activeElement) && document.activeElement.matches(':focus-visible')) return;
      cerrarT = setTimeout(function () { d.open = false; porHover = false; }, 300);
    });
    // Un clic sobre el avatar ya abierto por hover no lo cierra de golpe: lo deja abierto.
    d.querySelector('summary').addEventListener('click', function (ev) {
      if (porHover && d.open) { ev.preventDefault(); porHover = false; }
    });
    d.addEventListener('toggle', function () { if (!d.open) porHover = false; });
  });

  // Filtros que se aplican al elegir una opción; los campos vacíos no se escriben en la URL.
  // Conteos que la página no esperó (por ejemplo, las pestañas del histórico en Buscar).
  document.querySelectorAll('[data-conteos-url]').forEach(function (nav) {
    fetch(nav.dataset.conteosUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (conteos) {
        if (!conteos) return;
        Object.keys(conteos).forEach(function (clave) {
          var span = nav.querySelector('[data-conteo="' + clave + '"]');
          if (span) span.textContent = Number(conteos[clave]).toLocaleString('es-CL');
        });
      })
      .catch(function () {});
  });

  // Los controles vacíos o en su valor por defecto (data-defecto) no se escriben en la URL. form.elements incluye los
  // asociados con el atributo form aunque estén fuera del formulario (p. ej. el orden, junto a los resultados).
  document.querySelectorAll('form[data-autoenvio]').forEach(function (form) {
    form.addEventListener('change', function (ev) {
      if (ev.target.tagName === 'SELECT') form.requestSubmit();
    });
    form.addEventListener('submit', function () {
      Array.prototype.forEach.call(form.elements, function (el) {
        if (!el.name || el.type === 'submit') return;
        if (el.value === '' || (el.dataset.defecto !== undefined && el.value === el.dataset.defecto)) el.disabled = true;
      });
    });
  });
  // Región → comuna, al instante y sin esperar al servidor (que tarda en recalcular los conteos): al cambiar la región,
  // el selector de comuna se repuebla con las comunas oficiales de esa región (catálogo CUT incrustado en #geo-catalogo,
  // por provincia), se descarta la comuna de la región anterior, se preselecciona la comuna homónima (Metropolitana de
  // Santiago → Santiago, Valparaíso → Valparaíso; ubic=auto para que la página lo explique) y el aviso cambia en el acto.
  // Con «Todo Chile» la comuna se limpia y vuelve a listar las 346. Luego sigue el envío automático, que recalcula los
  // conteos. Corre en captura para quedar antes de ese envío.
  var geoCatalogo = null;
  function catalogoGeo() {
    if (geoCatalogo === null) {
      var nodo = document.getElementById('geo-catalogo');
      try { geoCatalogo = nodo ? JSON.parse(nodo.textContent) : []; } catch (e) { geoCatalogo = []; }
    }
    return geoCatalogo;
  }
  function opcionComuna(valor, texto, elegida) {
    var o = document.createElement('option');
    o.value = valor;
    o.textContent = texto;
    if (elegida) o.selected = true;
    return o;
  }
  function repoblarComunas(selComuna, region, elegida) {
    var regiones = catalogoGeo();
    var reg = null;
    regiones.forEach(function (r) { if (r.n === region) reg = r; });
    selComuna.textContent = '';
    selComuna.appendChild(opcionComuna('', reg ? 'Todas las comunas de ' + reg.c : 'Todas las comunas', !elegida));
    var grupos = reg ? reg.p : regiones.map(function (r) { return [r.c, [].concat.apply([], r.p.map(function (p) { return p[1]; })).sort(function (a, b) { return a.localeCompare(b, 'es'); })]; });
    grupos.forEach(function (g) {
      var og = document.createElement('optgroup');
      og.label = g[0];
      g[1].forEach(function (c) { og.appendChild(opcionComuna(c, c, c === elegida)); });
      selComuna.appendChild(og);
    });
    selComuna.value = elegida || '';
    var campo = selComuna.closest('.filtro-campo');
    if (campo) campo.classList.toggle('activo', !!elegida);
    return reg;
  }
  function avisoUbicacionNavegador(reg, comuna) {
    var aviso = document.querySelector('.aviso-ubicacion');
    if (!aviso) return;
    var texto = aviso.querySelector('div');
    if (!reg) { aviso.hidden = true; return; }
    aviso.hidden = false;
    var n = reg.p.reduce(function (s, p) { return s + p[1].length; }, 0);
    texto.textContent = comuna
      ? 'Al elegir la región se seleccionó su comuna homónima: solo la comuna de ' + comuna + ', no toda la región ' + reg.c + '. Actualizando resultados…'
      : 'Estás viendo las ' + n + ' comunas de la región ' + reg.c + '. Actualizando resultados…';
  }
  document.addEventListener('change', function (ev) {
    var sel = ev.target;
    if (!sel.matches || !sel.matches('select[name="region"][data-homonimas]') || !sel.form) return;
    var form = sel.form;
    var comuna = form.elements.namedItem('comuna');
    var mapa = {};
    try { mapa = JSON.parse(sel.dataset.homonimas || '{}'); } catch (e) { mapa = {}; }
    var homonima = mapa[sel.value] || '';
    var reg = null;
    if (comuna && comuna.tagName === 'SELECT' && catalogoGeo().length) {
      reg = repoblarComunas(comuna, sel.value, homonima);
    } else if (comuna && comuna.tagName === 'SELECT') {
      comuna.value = '';
    }
    avisoUbicacionNavegador(reg, homonima);
    // ubic=auto solo cuando la comuna la puso la página (para el aviso «se seleccionó su comuna homónima»).
    var ubic = form.querySelector('input[type="hidden"][name="ubic"]');
    if (homonima) {
      if (!ubic) {
        ubic = document.createElement('input');
        ubic.type = 'hidden';
        ubic.name = 'ubic';
        form.appendChild(ubic);
      }
      ubic.value = 'auto';
    } else if (ubic) {
      ubic.remove();
    }
  }, true);
  // Elegir la comuna a mano quita la marca de «preseleccionada».
  document.addEventListener('change', function (ev) {
    var sel = ev.target;
    if (!sel.matches || !sel.matches('select[name="comuna"]') || !sel.form) return;
    var ubic = sel.form.querySelector('input[type="hidden"][name="ubic"]');
    if (ubic) ubic.remove();
  }, true);
  document.addEventListener('change', function (ev) {
    var sel = ev.target;
    if (sel.matches && sel.matches('select[data-enviar]') && sel.form) sel.form.requestSubmit();
  });
  window.addEventListener('pageshow', function () {
    document.querySelectorAll('form[data-autoenvio]').forEach(function (form) {
      Array.prototype.forEach.call(form.elements, function (el) { el.disabled = false; });
    });
  });

  // Buscador: la tecla "/" (o Ctrl/⌘ + K) lo enfoca desde cualquier página; en Buscar, el campo grande.
  document.addEventListener('keydown', function (ev) {
    var t = ev.target;
    var escribiendo = t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName));
    var atajo = (ev.key === '/' && !escribiendo && !ev.metaKey && !ev.ctrlKey && !ev.altKey)
      || ((ev.metaKey || ev.ctrlKey) && (ev.key === 'k' || ev.key === 'K'));
    if (!atajo) return;
    var campo = document.querySelector('[data-busqueda-principal]') || document.querySelector('[data-busqueda-global]');
    if (!campo || campo.offsetParent === null) return;
    ev.preventDefault();
    campo.focus();
    campo.select();
  });

  // Búsquedas recientes: solo en este navegador. Se guardan al buscar y se ofrecen al volver, con opción de borrarlas.
  var RELOJ = '<span class="ico" style="font-size:18px" aria-hidden="true">&#xbb36;</span>';
  function recientes(alcance, lista) {
    var clave = 'licitapp:recientes:' + alcance;
    try {
      if (lista) { localStorage.setItem(clave, JSON.stringify(lista)); return lista; }
      var guardadas = JSON.parse(localStorage.getItem(clave) || '[]');
      return Array.isArray(guardadas) ? guardadas.filter(function (x) { return typeof x === 'string' && x; }) : [];
    } catch (e) { return []; }
  }
  document.querySelectorAll('[data-recientes]').forEach(function (caja) {
    var alcance = caja.dataset.recientes;
    var form = caja.closest('form');
    var campo = form && form.querySelector('[data-busqueda-principal]');
    if (!campo) return;
    form.addEventListener('submit', function () {
      var q = campo.value.trim();
      if (!q) return;
      var lista = recientes(alcance).filter(function (x) { return x.toLowerCase() !== q.toLowerCase(); });
      lista.unshift(q);
      recientes(alcance, lista.slice(0, 6));
    });
    var fila = caja.querySelector('[data-fila-recientes]');
    var lista = recientes(alcance).slice(0, 4);
    if (!fila || !lista.length || campo.value.trim()) return;
    var rotulo = document.createElement('span');
    rotulo.className = 'sugerencias-rotulo';
    rotulo.textContent = 'Tus búsquedas recientes:';
    fila.appendChild(rotulo);
    lista.forEach(function (q) {
      var a = document.createElement('a');
      a.className = 'sugerencia reciente';
      a.href = caja.dataset.pagina + '?q=' + encodeURIComponent(q);
      a.innerHTML = RELOJ;
      a.appendChild(document.createTextNode(q));
      fila.appendChild(a);
    });
    var borrar = document.createElement('button');
    borrar.type = 'button';
    borrar.className = 'sugerencias-borrar';
    borrar.textContent = 'Borrar';
    borrar.setAttribute('aria-label', 'Borrar las búsquedas recientes de este navegador');
    borrar.addEventListener('click', function () { recientes(alcance, []); fila.hidden = true; campo.focus(); });
    fila.appendChild(borrar);
    fila.hidden = false;
  });

  // Formularios con data-cargando: el botón muestra que se está enviando y no acepta un segundo clic.
  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (!form.matches || !form.matches('form[data-cargando]') || ev.defaultPrevented) return;
    if (form.dataset.enviando) { ev.preventDefault(); return; }
    form.dataset.enviando = '1';
    var boton = ev.submitter || form.querySelector('[type=submit], button:not([type])');
    if (!boton) return;
    boton.classList.add('cargando');
    boton.setAttribute('aria-disabled', 'true');
    if (boton.dataset.textoCargando) {
      Array.prototype.forEach.call(boton.childNodes, function (n) { if (n.nodeType === 3 && n.textContent.trim()) n.textContent = boton.dataset.textoCargando + ' '; });
    }
  });
  window.addEventListener('pageshow', function (ev) {
    if (!ev.persisted) return;
    document.querySelectorAll('form[data-enviando]').forEach(function (form) {
      delete form.dataset.enviando;
      form.querySelectorAll('.cargando').forEach(function (b) { b.classList.remove('cargando'); b.removeAttribute('aria-disabled'); });
    });
  });

  // Contraseñas: avisa si Bloq Mayús está activado (data-mayus apunta al aviso).
  function revisarMayus(ev) {
    var campo = ev.target;
    if (!campo.dataset || !campo.dataset.mayus || !ev.getModifierState) return;
    var aviso = document.getElementById(campo.dataset.mayus);
    if (aviso) aviso.hidden = !ev.getModifierState('CapsLock');
  }
  document.addEventListener('keydown', revisarMayus);
  document.addEventListener('keyup', revisarMayus);
  document.addEventListener('focusout', function (ev) {
    var aviso = ev.target.dataset && ev.target.dataset.mayus && document.getElementById(ev.target.dataset.mayus);
    if (aviso) aviso.hidden = true;
  });

  // Menú lateral: en escritorio el botón lo contrae a solo íconos (se recuerda en este navegador); en móvil lo abre como cajón,
  // con el foco contenido y cierre por Escape. La barra superior también queda inerte mientras el cajón está abierto.
  var raiz = document.documentElement;
  var abrir = document.querySelector('.abrir-nav');
  var alternarRiel = document.querySelector('.alternar-riel');
  var riel = document.querySelector('.riel');
  var fondo = document.querySelector('.nav-fondo');
  var espacio = document.querySelector('.espacio');
  var barra = document.querySelector('.barra');
  var movil = window.matchMedia('(max-width: 900px)');
  // Preferencias del menú por persona y espacio, sin consultas ni cambios en la cuenta.
  var gruposNav = riel ? Array.from(riel.querySelectorAll('[data-grupo-nav]')) : [];
  var claveGrupos = 'licitapp:nav-grupos:' + (riel ? riel.dataset.preferenciaNav : '');
  var preferenciasNav = {};
  try {
    var guardadoNav = JSON.parse(localStorage.getItem(claveGrupos));
    if (guardadoNav && typeof guardadoNav === 'object' && !Array.isArray(guardadoNav)) preferenciasNav = guardadoNav;
  } catch (e) {}
  function presentarGrupos() {
    var soloIconos = !movil.matches && raiz.classList.contains('riel-compacto');
    gruposNav.forEach(function (grupo) {
      var expandido = soloIconos || grupo.dataset.plegado !== 'true';
      grupo.querySelector('.nav-grupo-enlaces').hidden = !expandido;
      grupo.querySelector('.nav-grupo-boton').setAttribute('aria-expanded', String(expandido));
    });
  }
  gruposNav.forEach(function (grupo) {
    var clave = grupo.dataset.grupoNav;
    var activo = !!grupo.querySelector('[aria-current="page"]');
    var plegado = typeof preferenciasNav[clave] === 'boolean' ? preferenciasNav[clave] : grupo.hasAttribute('data-plegado-inicial');
    grupo.dataset.plegado = String(plegado && !activo);
    grupo.classList.toggle('contiene-activo', activo);
    grupo.querySelector('.nav-grupo-titulo').hidden = true;
    var botonGrupo = grupo.querySelector('.nav-grupo-boton');
    botonGrupo.hidden = false;
    botonGrupo.addEventListener('click', function () {
      var cerrar = grupo.dataset.plegado !== 'true';
      grupo.dataset.plegado = String(cerrar);
      preferenciasNav[clave] = cerrar;
      try { localStorage.setItem(claveGrupos, JSON.stringify(preferenciasNav)); } catch (e) {}
      presentarGrupos();
    });
  });
  presentarGrupos();
  function revelarSeccion() {
    var navScroll = riel && riel.querySelector('nav');
    var navActivo = navScroll && navScroll.querySelector('[aria-current="page"]');
    if (!navActivo) return;
    var rectNav = navScroll.getBoundingClientRect(), rectActivo = navActivo.getBoundingClientRect();
    if (rectActivo.bottom > rectNav.bottom || rectActivo.top < rectNav.top) navScroll.scrollTop += rectActivo.top - rectNav.top - 16;
  }
  function estadoBoton() {
    var expandido = movil.matches ? document.body.classList.contains('nav-abierta') : !raiz.classList.contains('riel-compacto');
    var etiqueta = movil.matches ? (expandido ? 'Cerrar menú' : 'Abrir menú') : (expandido ? 'Contraer menú' : 'Expandir menú');
    if (abrir) { abrir.setAttribute('aria-expanded', String(expandido)); abrir.setAttribute('aria-label', etiqueta); }
    if (alternarRiel) {
      alternarRiel.setAttribute('aria-expanded', String(expandido));
      alternarRiel.setAttribute('aria-label', etiqueta);
      alternarRiel.dataset.tooltip = etiqueta;
      alternarRiel.querySelector('span:not(.ico)').textContent = etiqueta;
    }
  }
  function menu(mostrar, devolverFoco) {
    if (!abrir) return;
    document.body.classList.toggle('nav-abierta', mostrar);
    fondo.hidden = !mostrar;
    espacio.inert = mostrar;
    if (barra) barra.inert = mostrar;
    riel.inert = movil.matches && !mostrar;
    if (!mostrar) riel.querySelectorAll('.sidebar-datos[open]').forEach(function (d) { d.open = false; });
    estadoBoton();
    if (mostrar) { revelarSeccion(); riel.querySelector('.cerrar-nav').focus(); }
    else if (devolverFoco) abrir.focus();
  }
  function compacto(activar) {
    riel.querySelectorAll('.sidebar-datos[open]').forEach(function (d) { d.open = false; });
    raiz.classList.toggle('riel-compacto', activar);
    try { localStorage.setItem('licitapp:riel', activar ? 'compacto' : ''); } catch (e) {}
    presentarGrupos();
    estadoBoton();
    revelarSeccion();
  }
  if (abrir) {
    menu(false, false);
    abrir.addEventListener('click', function () {
      if (movil.matches) menu(true, false);
      else compacto(!raiz.classList.contains('riel-compacto'));
    });
    riel.querySelector('.cerrar-nav').addEventListener('click', function () { menu(false, true); });
    if (alternarRiel) alternarRiel.addEventListener('click', function () { compacto(!raiz.classList.contains('riel-compacto')); });
    fondo.addEventListener('click', function () { menu(false, true); });
    movil.addEventListener('change', function () {
      presentarGrupos();
      menu(false, riel.contains(document.activeElement));
      if (!movil.matches) revelarSeccion();
    });
    riel.addEventListener('click', function (ev) {
      if (movil.matches && ev.target.closest('a[href]') && !ev.ctrlKey && !ev.metaKey && !ev.shiftKey && !ev.altKey) menu(false, true);
    });
    // Mantiene a la vista la sección activa al entrar a una página cuyo enlace queda más abajo.
    if (!movil.matches) revelarSeccion();
  }
  document.addEventListener('click', function (ev) {
    document.querySelectorAll('.sidebar-datos[open]').forEach(function (d) { if (!d.contains(ev.target)) d.open = false; });
  });

  // La barra superior se separa del contenido con una sombra al desplazarse.
  function marcarDesplazado() { raiz.classList.toggle('desplazado', window.scrollY > 4); }
  window.addEventListener('scroll', marcarDesplazado, { passive: true });
  marcarDesplazado();

  // Barra de carga al navegar: las páginas se arman en el servidor y algunas tardan unos segundos.
  var cargaTimer;
  function navegando() {
    raiz.classList.add('navegando');
    clearTimeout(cargaTimer);
    cargaTimer = setTimeout(function () { raiz.classList.remove('navegando'); }, 12000);
  }
  document.addEventListener('click', function (ev) {
    if (ev.defaultPrevented || ev.button !== 0 || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
    var a = ev.target.closest && ev.target.closest('a[href]');
    if (!a || (a.target && a.target !== '_self') || a.hasAttribute('download')) return;
    var href = a.getAttribute('href');
    if (!href || href.charAt(0) === '#' || /^(mailto|tel|javascript):/i.test(href)) return;
    var url = new URL(a.href, location.href);
    if (url.origin !== location.origin || (url.pathname === location.pathname && url.search === location.search)) return;
    navegando();
  });
  document.addEventListener('submit', function (ev) {
    if (!ev.defaultPrevented && !(ev.target.target && ev.target.target !== '_self')) navegando();
  });
  window.addEventListener('pageshow', function () { raiz.classList.remove('navegando'); });

  // Onda de Material al presionar botones, pestañas, chips y elementos de menú.
  var ONDA = '.btn, .btn-icono, .riel nav a, .pestanas a, .alcance a, .sugerencia, .pastilla, .filtro-activo, .paso, a.kpi, .menu-grupo a, .menu-grupo button, '
    + '.fuente-enlace, .volver, .selector-etapa button, .tarjeta-avanzar';
  var sinMovimiento = window.matchMedia('(prefers-reduced-motion: reduce)');
  document.addEventListener('pointerdown', function (ev) {
    if (ev.button !== 0 || sinMovimiento.matches) return;
    var el = ev.target.closest && ev.target.closest(ONDA);
    if (!el || el.disabled || el.getAttribute('aria-disabled') === 'true') return;
    var r = el.getBoundingClientRect();
    var d = Math.ceil(Math.hypot(r.width, r.height) * 2);
    var onda = document.createElement('span');
    onda.className = 'onda';
    onda.setAttribute('aria-hidden', 'true');
    onda.style.width = onda.style.height = d + 'px';
    onda.style.left = (ev.clientX - r.left - d / 2) + 'px';
    onda.style.top = (ev.clientY - r.top - d / 2) + 'px';
    el.appendChild(onda);
    setTimeout(function () { onda.remove(); }, 600);
  });

  // Descripciones del menú compacto: nombre completo, contador y grupo sin ampliar el riel.
  var tip = document.createElement('div');
  tip.id = 'tooltip';
  tip.setAttribute('role', 'tooltip');
  tip.hidden = true;
  document.body.appendChild(tip);
  var CON_TIP = '[data-tooltip], .btn-icono[aria-label], .riel nav a';
  var tipEl = null, tipTimer = null;
  function textoTip(el) {
    if (el.dataset.tooltip) return el.dataset.tooltip;
    if (el.matches('.riel nav a')) return raiz.classList.contains('riel-compacto') && !movil.matches ? el.getAttribute('aria-label') : '';
    return el.getAttribute('aria-label') || '';
  }
  function ocultarTip() { clearTimeout(tipTimer); tip.hidden = true; tipEl = null; }
  function mostrarTip(el, inmediato) {
    var texto = textoTip(el);
    clearTimeout(tipTimer);
    tip.hidden = true;
    if (!texto) return;
    tipEl = el;
    tipTimer = setTimeout(function () {
      if (!document.body.contains(el)) return;
      tip.textContent = texto;
      var enlaceRiel = el.matches('.riel nav a') && raiz.classList.contains('riel-compacto') && !movil.matches;
      tip.classList.toggle('tooltip-riel', enlaceRiel);
      if (enlaceRiel) {
        var grupoTip = el.closest('.sidebar-grupo').querySelector('.nav-grupo-titulo');
        var contextoTip = document.createElement('small');
        contextoTip.textContent = grupoTip.textContent;
        tip.appendChild(contextoTip);
      }
      tip.hidden = false;
      var r = el.getBoundingClientRect(), w = tip.offsetWidth, h = tip.offsetHeight, x, y;
      if (el.closest('.riel')) { x = r.right + 8; y = r.top + (r.height - h) / 2; }
      else { x = r.left + (r.width - w) / 2; y = r.bottom + 6; if (y + h > window.innerHeight - 4) y = r.top - h - 6; }
      tip.style.left = Math.max(6, Math.min(x, window.innerWidth - w - 6)) + 'px';
      tip.style.top = Math.max(6, Math.min(y, window.innerHeight - h - 6)) + 'px';
    }, inmediato ? 0 : (el.closest('.riel') ? 180 : 450));
  }
  document.addEventListener('pointerover', function (ev) {
    var el = ev.target.closest && ev.target.closest(CON_TIP);
    if (el === tipEl) return;
    if (el) mostrarTip(el); else ocultarTip();
  });
  document.addEventListener('focusin', function (ev) {
    var el = ev.target.closest && ev.target.closest(CON_TIP);
    if (el && el.matches(':focus-visible')) mostrarTip(el, true); else ocultarTip();
  });
  document.addEventListener('pointerdown', ocultarTip);
  window.addEventListener('scroll', ocultarTip, { passive: true, capture: true });

  // Buscador de la barra: sugerencias como las de Google (búsquedas recientes y la misma búsqueda en Compras Ágiles).
  var global = document.querySelector('[data-busqueda-global]');
  var listaG = global && document.getElementById(global.getAttribute('aria-controls'));
  if (global && listaG) {
    var formG = global.form;
    var baseG = document.body.dataset.base || '';
    var activaG = -1;
    var guardarReciente = function (q) {
      var l = recientes('licitaciones').filter(function (x) { return x.toLowerCase() !== q.toLowerCase(); });
      l.unshift(q);
      recientes('licitaciones', l.slice(0, 6));
    };
    var cerrarG = function () {
      listaG.hidden = true;
      formG.classList.remove('abierta');
      global.setAttribute('aria-expanded', 'false');
      global.removeAttribute('aria-activedescendant');
      activaG = -1;
    };
    var armarG = function () {
      var q = global.value.trim();
      var recs = recientes('licitaciones');
      var opciones = [];
      if (q) {
        opciones.push({ ico: '\ub911', texto: q, url: 'buscar.php?q=' + encodeURIComponent(q), extra: 'en licitaciones' });
        opciones.push({ ico: '\ub93f', texto: q, url: 'compra_agil_buscar.php?q=' + encodeURIComponent(q), extra: 'en Compras Ágiles' });
        recs.filter(function (r) { return r.toLowerCase() !== q.toLowerCase() && r.toLowerCase().indexOf(q.toLowerCase()) !== -1; }).slice(0, 4)
          .forEach(function (r) { opciones.push({ ico: '\ubb36', texto: r, url: 'buscar.php?q=' + encodeURIComponent(r) }); });
      } else {
        recs.slice(0, 6).forEach(function (r) { opciones.push({ ico: '\ubb36', texto: r, url: 'buscar.php?q=' + encodeURIComponent(r) }); });
      }
      listaG.textContent = '';
      if (!opciones.length) { cerrarG(); return; }
      if (!q) {
        var titulo = document.createElement('div');
        titulo.className = 'titulo-lista';
        titulo.textContent = 'Búsquedas recientes';
        listaG.appendChild(titulo);
      }
      opciones.forEach(function (o, i) {
        var fila = document.createElement('div');
        fila.className = 'busca-opcion';
        fila.id = 'busca-opcion-' + i;
        fila.setAttribute('role', 'option');
        fila.setAttribute('aria-selected', 'false');
        fila.dataset.url = baseG + o.url;
        fila.dataset.q = o.texto;
        fila.innerHTML = '<span class="ico" aria-hidden="true">' + o.ico + '</span>';
        var texto = document.createElement('span');
        texto.textContent = o.texto;
        fila.appendChild(texto);
        if (o.extra) { var extra = document.createElement('small'); extra.textContent = o.extra; fila.appendChild(extra); }
        listaG.appendChild(fila);
      });
      if (!q) {
        var borrar = document.createElement('button');
        borrar.type = 'button';
        borrar.className = 'busca-global-borrar';
        borrar.textContent = 'Borrar búsquedas recientes';
        listaG.appendChild(borrar);
      }
      activaG = -1;
      global.removeAttribute('aria-activedescendant');
      listaG.hidden = false;
      formG.classList.add('abierta');
      global.setAttribute('aria-expanded', 'true');
    };
    var marcarG = function (i) {
      var items = listaG.querySelectorAll('[role=option]');
      activaG = i;
      items.forEach(function (it, j) { it.setAttribute('aria-selected', String(j === i)); });
      if (i >= 0 && items[i]) global.setAttribute('aria-activedescendant', items[i].id); else global.removeAttribute('aria-activedescendant');
    };
    var irG = function (fila) { guardarReciente(fila.dataset.q); cerrarG(); navegando(); window.location.href = fila.dataset.url; };
    global.addEventListener('focus', armarG);
    global.addEventListener('input', armarG);
    global.addEventListener('blur', function () { setTimeout(cerrarG, 150); });
    global.addEventListener('keydown', function (ev) {
      var items = listaG.querySelectorAll('[role=option]');
      if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
        if (listaG.hidden) armarG();
        items = listaG.querySelectorAll('[role=option]');
        if (!items.length) return;
        ev.preventDefault();
        marcarG(ev.key === 'ArrowDown' ? (activaG + 1) % items.length : (activaG <= 0 ? items.length - 1 : activaG - 1));
      } else if (ev.key === 'Enter' && activaG >= 0 && items[activaG]) {
        ev.preventDefault();
        irG(items[activaG]);
      } else if (ev.key === 'Escape' && !listaG.hidden) {
        ev.stopPropagation();
        cerrarG();
      }
    });
    listaG.addEventListener('mousedown', function (ev) { ev.preventDefault(); });
    listaG.addEventListener('click', function (ev) {
      if (ev.target.closest('.busca-global-borrar')) { recientes('licitaciones', []); armarG(); global.focus(); return; }
      var fila = ev.target.closest('[role=option]');
      if (fila) irG(fila);
    });
    formG.addEventListener('submit', function () {
      var q = global.value.trim();
      if (q) guardarReciente(q);
      cerrarG();
    });
  }

  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape') {
      document.querySelectorAll('.sidebar-datos[open]').forEach(function (d) { d.open = false; d.querySelector('summary').focus(); });
      if (document.body.classList.contains('nav-abierta')) menu(false, true);
      document.querySelectorAll('details.menu-usuario[open]').forEach(function (d) { d.open = false; d.querySelector('summary').focus(); });
      ocultarTip();
    }
    if (ev.key === 'Tab' && document.body.classList.contains('nav-abierta')) {
      var focos = Array.from(riel.querySelectorAll('a[href], button:not([disabled]), summary')).filter(function (el) { return el.getClientRects().length > 0; });
      if (!focos.length) return;
      var primero = focos[0], ultimo = focos[focos.length - 1];
      if (ev.shiftKey && document.activeElement === primero) { ev.preventDefault(); ultimo.focus(); }
      if (!ev.shiftKey && document.activeElement === ultimo) { ev.preventDefault(); primero.focus(); }
    }
  });
})();
