/**
 * Texto (markdown) de las herramientas de trabajo del equipo: seguimiento, carpetas de oferta, tareas y cuentas.
 * Los ids van a la vista ([#12]) porque el agente los necesita para actualizar ítems y tareas.
 */

import { fecha, pesos } from './format.js';

type Obj = Record<string, any>;

function nota(meta: Obj): string {
  return meta.nota ? `_${meta.nota}_` : '';
}

function quien(x: Obj): string {
  return x.responsable ? ` · ${x.responsable}` : ' · sin responsable';
}

function fuente(f: Obj | undefined): string {
  if (!f) return ' · _sin fuente_';
  const donde = [f.archivo, f.pagina ? `p. ${f.pagina}` : null].filter(Boolean).join(', ');
  return ` · fuente: ${donde || 's/i'}${f.cita ? ` «${f.cita}»` : ''}`;
}

function equipo(data: Obj): string {
  return data.equipo?.length ? `Equipo: ${(data.equipo as string[]).join(', ')}` : '';
}

const ESTADO_ITEM: Record<string, string> = { pendiente: '[ ]', listo: '[x]', no_aplica: '[–]' };

export function lineaTarea(t: Obj): string {
  const donde = [t.licitacion ? `licitación \`${t.licitacion}\`` : null, t.cuenta ? `cuenta ${t.cuenta}` : null].filter(Boolean).join(' · ');
  const estado = t.estado && t.estado !== 'pendiente' ? ` · ${t.estado}` : '';
  const pausa = t.en_pausa || t.en_pausa_por_silencio ? ' · EN PAUSA (ventana de silencio: solo foro)' : '';
  return `- [#${t.id}] ${t.titulo} — ${t.fecha ? fecha(t.fecha, false) : 'sin fecha'}${quien(t)}${donde ? ` · ${donde}` : ''}${estado}${pausa}`
    + `${t.creada_por_claude ? ' · (creada por Claude)' : ''}${t.resultado ? `\n  Resultado: ${t.resultado}` : ''}`;
}

/* ------------------------------------------------------------------ seguimiento y carpeta de oferta */

export function textoSeguimiento(data: Obj, meta: Obj): string {
  const filas = data.licitaciones as Obj[];
  if (!filas.length) {
    return ['No hay licitaciones en seguimiento (Interesa, Preparando oferta o Postulada).', 'Para sumar una: cambiar_estado_licitacion con estado "interesa".', nota(meta)].filter(Boolean).join('\n\n');
  }
  const lineas = filas.map((l, i) => {
    const carpeta = l.requisitos
      ? `requisitos ${l.requisitos_listos}/${l.requisitos} listos${l.excluyentes_pendientes ? ` (${l.excluyentes_pendientes} excluyentes pendientes)` : ''}`
      : 'carpeta sin requisitos';
    return [
      `${i + 1}. **${l.nombre}** — \`${l.codigo}\``,
      `   ${l.comprador} · **${l.estado_nombre}** · cierre ${fecha(l.cierre)}${quien(l)}`,
      `   ${carpeta}${l.puntaje_estimado !== null ? ` · puntaje estimado ${l.puntaje_estimado}` : ''}${l.recomendacion ? ` · recomendación: ${l.recomendacion}` : ''}`
        + `${l.proxima_fecha ? ` · próxima fecha: ${l.proxima_fecha.titulo} (${fecha(l.proxima_fecha.fecha)})` : ''} · ${l.tareas_pendientes} tareas pendientes`,
    ].join('\n');
  });
  return [`${data.total} licitaciones en seguimiento:`, lineas.join('\n\n'), equipo(data), nota(meta)].filter(Boolean).join('\n\n');
}

function bloqueItems(nombre: string, items: Obj[], linea: (i: Obj) => string): string {
  return items.length ? `**${nombre}** (${items.length})\n${items.map(linea).join('\n')}` : `**${nombre}**: ninguno aún.`;
}

export function textoOferta(data: Obj, meta: Obj): string {
  const l = data.licitacion as Obj;
  const d = data.datos as Obj;
  const r = data.resumen_carpeta as Obj;
  const monto = l.monto_estimado !== null ? (l.moneda === 'CLP' || !l.moneda ? pesos(l.monto_estimado) : `${l.monto_estimado} ${l.moneda}`) : 'no publicado';
  const resumen = d.resumen ? (d.resumen.length > 1500 ? `${d.resumen.slice(0, 1500)}…` : d.resumen) : 'sin resumen (complétalo al leer las bases)';
  const avisos = [
    data.en_silencio ? '⚠ Ventana de silencio: consultas al organismo solo por el foro de Mercado Público.' : '',
    r.excluyentes_pendientes ? `⚠ ${r.excluyentes_pendientes} requisitos excluyentes pendientes.` : '',
    r.riesgos_altos ? `⚠ ${r.riesgos_altos} riesgos altos sin resolver.` : '',
  ].filter(Boolean);
  return [
    `**${l.nombre}** — \`${l.codigo}\``,
    `${l.comprador}${data.es_cuenta_objetivo ? ' (cuenta objetivo)' : ''} · estado oficial ${l.estado_oficial ?? 's/i'} · cierre ${fecha(l.cierre)} · monto estimado ${monto}`,
    `Seguimiento: **${data.estado_nombre ?? 'sin seguimiento'}**${quien(data)}`,
    avisos.join('\n'),
    `Resumen de las bases: ${resumen}`,
    `Recomendación: ${d.recomendacion ?? 'sin definir'}${d.recomendacion_motivo ? ` — ${d.recomendacion_motivo}` : ''}`,
    `Monto a ofertar: ${d.monto_oferta !== null ? pesos(d.monto_oferta) : 'sin definir'} · garantía de seriedad: ${d.garantia_seriedad_monto !== null ? pesos(d.garantia_seriedad_monto) : 'sin definir'}`
      + `${d.garantia_seriedad_vence ? ` (vence ${fecha(d.garantia_seriedad_vence, false)})` : ''}`,
    `Carpeta: requisitos ${r.listos}/${r.requisitos} listos · ${r.criterios} criterios (ponderación ${r.ponderacion_total} %)`
      + `${r.puntaje_estimado !== null ? ` · puntaje estimado ${r.puntaje_estimado}/100` : ''}${r.proxima_fecha ? ` · próxima fecha: ${r.proxima_fecha.titulo} (${fecha(r.proxima_fecha.fecha)})` : ''}`,
    bloqueItems('Requisitos', data.requisitos, (i) => `- ${ESTADO_ITEM[i.estado] ?? '[ ]'} [#${i.id}] ${i.titulo}${i.tipo ? ` (${i.tipo})` : ''}${i.excluyente ? ' · EXCLUYENTE' : ''}`
      + `${i.responsable ? ` · ${i.responsable}` : ''}${i.documento ? ` · respaldo: ${i.documento}` : ''}${i.tarea ? ` · tarea #${i.tarea.id} ${i.tarea.estado}` : ''}${fuente(i.fuente)}`),
    bloqueItems('Criterios de evaluación', data.criterios, (i) => `- [#${i.id}] ${i.titulo} · ponderación ${i.ponderacion ?? 's/i'} %`
      + `${i.autoevaluacion !== undefined ? ` · autoevaluación ${i.autoevaluacion}/100` : ''}${fuente(i.fuente)}`),
    bloqueItems('Fechas clave', data.fechas, (i) => `- [#${i.id}] ${i.titulo} — ${fecha(i.fecha)}${fuente(i.fuente)}`),
    bloqueItems('Riesgos', data.riesgos, (i) => `- ${ESTADO_ITEM[i.estado] ?? '[ ]'} [#${i.id}] ${i.titulo}${i.tipo ? ` (${i.tipo})` : ''}${i.detalle ? `: ${i.detalle}` : ''}${fuente(i.fuente)}`),
    data.documentos.length ? `**Documentos subidos**: ${(data.documentos as Obj[]).map((x) => `${x.nombre} (${x.tipo})`).join('; ')}` : '**Documentos subidos**: ninguno (la persona los sube en la carpeta del panel).',
    data.tareas_pendientes.length ? `**Tareas pendientes**\n${(data.tareas_pendientes as Obj[]).map(lineaTarea).join('\n')}` : '**Tareas pendientes**: ninguna.',
    equipo(data),
    data.ultimos_cambios.length ? `**Últimos cambios**\n${(data.ultimos_cambios as Obj[]).slice(0, 8).map((c) => `- ${fecha(c.cuando)} · ${c.quien}: ${c.que}`).join('\n')}` : '',
    nota(meta),
  ].filter(Boolean).join('\n\n');
}

export function textoCompletarOferta(data: Obj, meta: Obj): string {
  const r = data.resultado as Obj;
  const c = data.carpeta as Obj;
  const hecho = [
    r.datos ? `${r.datos} datos actualizados` : null,
    r.creados ? `${r.creados} ítems nuevos` : null,
    r.actualizados ? `${r.actualizados} ítems actualizados` : null,
    r.tareas ? `${r.tareas} tareas creadas` : null,
  ].filter(Boolean);
  const rc = c.resumen_carpeta as Obj;
  return [
    `Carpeta de \`${c.licitacion.codigo}\`: ${hecho.length ? hecho.join(', ') : 'sin cambios'}.`,
    `Ahora: requisitos ${rc.listos}/${rc.requisitos} listos${rc.excluyentes_pendientes ? ` (${rc.excluyentes_pendientes} excluyentes pendientes)` : ''} · ${rc.criterios} criterios`
      + ` (ponderación ${rc.ponderacion_total} %)${rc.puntaje_estimado !== null ? ` · puntaje estimado ${rc.puntaje_estimado}/100` : ''}.`,
    rc.criterios && Math.round(rc.ponderacion_total) !== 100 ? `⚠ Las ponderaciones suman ${rc.ponderacion_total} %, no 100 %: revisa los criterios en las bases.` : '',
    'Usa ver_oferta para ver la carpeta con los ids.',
    nota(meta),
  ].filter(Boolean).join('\n\n');
}

export function textoItem(data: Obj, meta: Obj): string {
  if (data.quitado) return `Quitado de la carpeta: «${data.quitado}». ${meta.nota ?? ''}`.trim();
  const i = data.item as Obj;
  const estado = i.estado ? ` · ${i.estado}` : '';
  return [`Ítem [#${i.id}] ${i.titulo} actualizado${estado}${i.responsable ? ` · ${i.responsable}` : ''}${i.tarea ? ` · tarea #${i.tarea.id} ${i.tarea.estado}` : ''}.`, nota(meta)]
    .filter(Boolean).join('\n\n');
}

export function textoEstadoLicitacion(data: Obj, meta: Obj): string {
  return [`\`${data.codigo}\` pasó de «${data.antes}» a **${data.estado_nombre}**.`, nota(meta)].filter(Boolean).join('\n\n');
}

/* ------------------------------------------------------------------ tareas */

export function textoTareas(data: Obj, meta: Obj): string {
  const r = data.resumen as Obj;
  const tareas = data.tareas as Obj[];
  return [
    `Pendientes: ${r.atrasadas} atrasadas · ${r.hoy} para hoy · ${r.semana} en los próximos 7 días · ${r.despues} más adelante · ${r.sin_fecha} sin fecha. Hechas en 30 días: ${r.hechas}.`,
    tareas.length ? tareas.map(lineaTarea).join('\n') : 'No hay tareas con ese filtro.',
    equipo(data),
    nota(meta),
  ].filter(Boolean).join('\n\n');
}

export function textoTarea(data: Obj, meta: Obj): string {
  const t = data.tarea as Obj;
  return [`${data.creada ? 'Tarea creada' : 'Tarea guardada'}:`, lineaTarea(t), nota(meta)].filter(Boolean).join('\n');
}

/* ------------------------------------------------------------------ cuentas objetivo */

export function textoCuentas(data: Obj, meta: Obj): string {
  const cuentas = data.cuentas as Obj[];
  if (!cuentas.length) return ['No hay cuentas objetivo con ese filtro.', nota(meta)].filter(Boolean).join('\n\n');
  const lineas = cuentas.map((c, i) => [
    `${i + 1}. **${c.nombre}** — código \`${c.codigo}\`${c.tipo_comprador ? ` (${c.tipo_comprador})` : ''}`,
    `   ${c.etapa_nombre}${quien(c)}${c.puntaje !== null ? ` · puntaje ${c.puntaje}` : ''}${c.en_silencio ? ' · EN VENTANA DE SILENCIO' : ''}`,
    `   próxima tarea: ${c.proxima_tarea ? `${c.proxima_tarea.titulo} (${fecha(c.proxima_tarea.fecha, false)})` : 'ninguna'}`
      + `${c.tareas_atrasadas ? ` · ${c.tareas_atrasadas} atrasadas` : ''} · última interacción: ${c.ultima_interaccion ? fecha(c.ultima_interaccion, false) : 'nunca'}`,
  ].join('\n'));
  return [`${data.total} cuentas objetivo de ${data.cuenta}:`, lineas.join('\n\n'), nota(meta)].filter(Boolean).join('\n\n');
}

export function textoCuenta(data: Obj, meta: Obj): string {
  const c = data.cuenta as Obj;
  const ev = data.como_evalua as Obj | null;
  const familias = ev?.licitaciones ? Object.values(ev.familias as Obj).map((x: Obj) => `${x.nombre} ${x.pct} %`).join(' · ') : '';
  return [
    `**${c.nombre}** — código \`${c.codigo}\`${c.tipo_comprador ? ` (${c.tipo_comprador})` : ''}`,
    `${c.etapa_nombre}${quien(c)}${c.objetivo ? ` · objetivo: ${c.objetivo}` : ''}${c.meta_12_meses ? ` · meta 12 meses ${pesos(c.meta_12_meses)} (avance ${c.avance_meta_pct ?? 0} %)` : ''}`,
    data.ventana_silencio ? `⚠ ${data.ventana_silencio.mensaje}` : '',
    familias ? `Cómo evalúa (criterios publicados en ${ev!.licitaciones} licitaciones): ${familias}. Los pesos están en las bases.` : '',
    data.contactos.length ? `**Contactos**\n${(data.contactos as Obj[]).map((k) => `- ${k.nombre}${k.cargo ? `, ${k.cargo}` : ''} (${k.rol})${k.email ? ` · ${k.email}` : ''}`).join('\n')}` : '',
    data.tareas_pendientes.length ? `**Tareas pendientes**\n${(data.tareas_pendientes as Obj[]).map(lineaTarea).join('\n')}` : '**Tareas pendientes**: ninguna.',
    data.tareas_sugeridas.length ? `**Sugeridas por reglas** (no creadas)\n${(data.tareas_sugeridas as Obj[]).map((s) => `- ${s.titulo} (${fecha(s.fecha, false)}): ${s.motivo}`).join('\n')}` : '',
    data.registros_recientes.length ? `**Registros recientes**\n${(data.registros_recientes as Obj[]).slice(0, 8).map((x) => `- ${fecha(x.ocurrido_at)} · ${x.tipo}: ${x.titulo} (${x.autor})`).join('\n')}` : '',
    data.licitaciones_en_seguimiento.length ? `**En seguimiento**\n${(data.licitaciones_en_seguimiento as Obj[]).map((l) => `- \`${l.codigo}\` ${l.nombre} · ${l.etapa} · cierre ${fecha(l.cierre)}`).join('\n')}` : '',
    data.contratos_por_vencer.length ? `**Contratos por vencer**\n${(data.contratos_por_vencer as Obj[]).map((v) => `- \`${v.codigo}\` ${v.nombre} · lo tiene ${v.proveedor_actual ?? 's/i'} · fin estimado ${fecha(v.fin_estimado, false)}`).join('\n')}` : '',
    nota(meta),
  ].filter(Boolean).join('\n\n');
}

export function textoNota(data: Obj, meta: Obj): string {
  const r = data.registro as Obj;
  return [
    data.repetido ? `Ya estaba registrado (no se duplicó): ${r.tipo} «${r.titulo}».` : `Registrado: ${r.tipo} «${r.titulo}» (${fecha(r.ocurrido_at)}).`,
    data.cuenta_paso_a_primer_contacto ? 'La cuenta pasó a la etapa de primer contacto.' : '',
    nota(meta),
  ].filter(Boolean).join('\n\n');
}
