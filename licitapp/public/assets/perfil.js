// licitapp — perfil: editor de etiquetas (sin JS queda el textarea), vista previa en vivo y aviso de cambios.
(function () {
  'use strict';

  var form = document.getElementById('form-perfil');
  if (!form) return;
  var sucio = false;
  var temporizador = null;
  var pedido = 0;

  function marcarCambio() {
    sucio = true;
    var estado = form.querySelector('[data-estado-cambios]');
    if (estado) { estado.textContent = 'Cambios sin guardar'; estado.classList.add('sin-guardar'); }
    clearTimeout(temporizador);
    temporizador = setTimeout(actualizarVistaPrevia, 700);
  }

  /* ---------- editor de etiquetas ---------- */
  form.querySelectorAll('[data-editor]').forEach(function (editor) {
    var campo = editor.dataset.editor;
    var fuente = form.querySelector('[data-fuente="' + campo + '"]');
    var entrada = editor.querySelector('input');
    var editable = editor.dataset.editable === '1';
    if (!fuente) return;

    var valores = fuente.value.split(/\n/).map(function (v) { return v.trim(); }).filter(Boolean);
    editor.hidden = false;
    fuente.classList.add('sr');
    fuente.setAttribute('aria-hidden', 'true');
    fuente.tabIndex = -1;

    function sincronizar() {
      fuente.value = valores.join('\n');
      editor.querySelectorAll('.chip').forEach(function (c) { c.remove(); });
      valores.forEach(function (v, i) {
        var chip = document.createElement('span');
        chip.className = 'chip';
        chip.appendChild(document.createTextNode(v));
        if (editable) {
          var quitar = document.createElement('button');
          quitar.type = 'button';
          quitar.setAttribute('aria-label', 'Quitar ' + v);
          quitar.textContent = '×';
          quitar.addEventListener('click', function () { valores.splice(i, 1); sincronizar(); marcarCambio(); entrada.focus(); });
          chip.appendChild(quitar);
        }
        editor.insertBefore(chip, entrada);
      });
    }

    function agregar(texto) {
      var nuevos = texto.split(/[\n,;]/).map(function (v) { return v.trim(); }).filter(Boolean);
      var agregados = 0;
      nuevos.forEach(function (v) {
        if (campo === 'rubros_unspsc' && !/^\d+$/.test(v)) { (window.licitappToast || alert)('Los rubros son códigos numéricos, p. ej. 8210'); return; }
        var existe = valores.some(function (x) { return x.toLowerCase() === v.toLowerCase(); });
        if (!existe) { valores.push(v); agregados++; }
      });
      if (agregados) { sincronizar(); marcarCambio(); }
    }

    editor.addEventListener('click', function (ev) { if (ev.target === editor) entrada.focus(); });
    if (editable) {
      entrada.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter' || ev.key === ',' || ev.key === ';') {
          ev.preventDefault();
          if (entrada.value.trim()) { agregar(entrada.value); entrada.value = ''; }
        } else if (ev.key === 'Backspace' && entrada.value === '' && valores.length) {
          valores.pop(); sincronizar(); marcarCambio();
        }
      });
      entrada.addEventListener('paste', function (ev) {
        var texto = (ev.clipboardData || window.clipboardData).getData('text');
        if (/[\n,;]/.test(texto)) { ev.preventDefault(); agregar(texto); }
      });
      entrada.addEventListener('blur', function () { if (entrada.value.trim()) { agregar(entrada.value); entrada.value = ''; } });
    }
    sincronizar();
  });

  /* ---------- otros controles ---------- */
  var rango = form.querySelector('input[type=range][name=umbral]');
  if (rango) {
    var salida = rango.parentNode.querySelector('output');
    rango.addEventListener('input', function () { if (salida) salida.value = rango.value; marcarCambio(); });
  }
  form.querySelectorAll('input[type=checkbox]').forEach(function (c) { c.addEventListener('change', marcarCambio); });
  form.querySelectorAll('[data-miles]').forEach(function (inp) {
    inp.addEventListener('input', marcarCambio);
    inp.addEventListener('blur', function () {
      var n = inp.value.replace(/\D/g, '');
      inp.value = n ? Number(n).toLocaleString('es-CL') : '';
    });
  });

  /* ---------- vista previa ---------- */
  function actualizarVistaPrevia() {
    var panel = document.getElementById('vista-previa');
    var url = form.dataset.vistaPrevia;
    if (!panel || !url) return;
    var mio = ++pedido;
    panel.setAttribute('aria-busy', 'true');
    fetch(url, { method: 'POST', credentials: 'same-origin', body: new FormData(form) })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (mio !== pedido) return;
        panel.removeAttribute('aria-busy');
        var detalle = panel.querySelector('[data-vp="detalle"]');
        if (!d.ok) { if (detalle) detalle.textContent = d.error || 'No se pudo calcular'; return; }
        var cifra = panel.querySelector('[data-vp="sobre"]');
        if (cifra) cifra.textContent = d.sobre_umbral;
        var delta = panel.querySelector('[data-vp="delta"]');
        if (delta) {
          var dif = d.sobre_umbral - d.actual_sobre_umbral;
          delta.textContent = dif === 0 ? 'igual que ahora' : (dif > 0 ? '+' + dif : dif) + ' vs. ahora';
          delta.className = 'delta' + (dif > 0 ? ' sube' : dif < 0 ? ' baja' : '');
        }
        if (detalle) {
          detalle.textContent = 'sobre tu umbral · ' + d.coinciden + ' coinciden con tus servicios, de ' + d.abiertas.toLocaleString('es-CL') + ' abiertas'
            + (d.entran || d.salen ? ' · entran ' + d.entran + ', salen ' + d.salen : '');
        }
        var lista = panel.querySelector('[data-vp="top"]');
        if (lista) {
          lista.innerHTML = '';
          d.top.forEach(function (t) {
            var li = document.createElement('li');
            var a = document.createElement('a');
            a.href = 'licitacion.php?codigo=' + encodeURIComponent(t.codigo);
            a.textContent = t.titulo.length > 80 ? t.titulo.slice(0, 79) + '…' : t.titulo;
            li.appendChild(a);
            var extra = document.createElement('span');
            extra.className = 'tenue';
            extra.textContent = ' · ' + t.score + ' pts' + (t.nueva ? ' · nueva' : '');
            li.appendChild(extra);
            lista.appendChild(li);
          });
        }
      })
      .catch(function () { panel.removeAttribute('aria-busy'); });
  }

  form.addEventListener('submit', function () { sucio = false; });
  window.addEventListener('beforeunload', function (ev) {
    if (sucio) { ev.preventDefault(); ev.returnValue = ''; }
  });
})();
