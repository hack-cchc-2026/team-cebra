/**
 * Texto compacto (markdown) para el modelo. Los datos completos van en structuredContent;
 * aquí solo lo necesario para responder con fuente y fechas a la vista.
 */

type Obj = Record<string, any>;

const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

export function fecha(valor: string | null | undefined, conHora = true): string {
  if (!valor) return 's/i';
  const [d, h] = valor.split(' ');
  const [a, m, dia] = d.split('-');
  const base = `${Number(dia)} ${MESES[Number(m) - 1]} ${a}`;
  return conHora && h && h !== '00:00:00' ? `${base} ${h.slice(0, 5)}` : base;
}

export function pesos(n: number): string {
  return '$' + Math.round(n).toLocaleString('es-CL');
}

export function monto(m: Obj | undefined): string {
  if (!m || m.valor === null || m.valor === undefined) {
    const tramo = m?.tramo_utm_por_tipo as [number, number | null] | null;
    return tramo ? `monto no publicado (tramo ${tramo[0]}–${tramo[1] ?? '∞'} UTM por tipo)` : 'monto no publicado';
  }
  if (m.moneda === 'CLP' || !m.moneda) return pesos(m.valor);
  return `${m.valor} ${m.moneda}` + (m.clp_aprox ? ` (≈ ${pesos(m.clp_aprox)})` : '');
}

function cierre(l: Obj): string {
  return l.cierre_con_hora ? fecha(l.fecha_cierre) : `${fecha(l.fecha_cierre, false)} (hora no informada)`;
}

export function lineaLicitacion(l: Obj, n: number): string {
  const lugar = [l.organismo, l.region].filter(Boolean).join(' · ');
  return [
    `${n}. **${l.nombre}** — \`${l.codigo}\``,
    `   ${lugar}`,
    `   ${l.estado ?? 's/i'} · tipo ${l.tipo ?? 's/i'} · ${monto(l.monto)} · cierre ${cierre(l)}`,
  ].join('\n');
}

export function frescura(meta: Obj): string {
  const f = meta.frescura as Obj | undefined;
  if (!f) return '';
  const zip = f.ultimo_corte_masivo as Obj | null;
  const partes = [];
  if (zip) partes.push(`descarga masiva ${String(zip.fuente).replace('zip:', '')} procesada ${fecha(zip.fin)}`);
  partes.push(f.ultima_llamada_api_ok ? `última consulta API ${fecha(f.ultima_llamada_api_ok)}` : 'sin consultas recientes a la API');
  return `_Índice local: ${partes.join('; ')}._`;
}

export function pie(meta: Obj): string {
  return `Fuente: ${meta.fuente ?? 'Dirección ChileCompra – Mercado Público'}`;
}

export function siguiente(meta: Obj): string {
  return meta.next_cursor ? `Hay más resultados: repetir con cursor="${meta.next_cursor}".` : '';
}

export function textoBusqueda(data: Obj, meta: Obj): string {
  const r = data.resultados as Obj[];
  if (!r.length) {
    const sinActivas = (data.filtros?.estado ?? 'activas') === 'activas';
    return [
      'Sin resultados en el índice local.',
      sinActivas ? 'Nota: las licitaciones abiertas llegan desde la API oficial; si el índice aún no tiene activas, probar con estado="todas" para ver histórico.' : '',
      frescura(meta),
      pie(meta),
    ].filter(Boolean).join('\n');
  }
  return [r.map((l, i) => lineaLicitacion(l, i + 1)).join('\n'), siguiente(meta), frescura(meta), pie(meta)].filter(Boolean).join('\n\n');
}

export function textoFicha(l: Obj, meta: Obj): string {
  const items = (l.items as Obj[]).slice(0, 8).map((i) => `- ${i.nombre_producto ?? 's/i'}${i.descripcion ? `: ${String(i.descripcion).slice(0, 160)}` : ''}${i.codigo_producto_onu ? ` (UNSPSC ${i.codigo_producto_onu})` : ''}`);
  const cambios = (l.cambios as Obj[]).map((c) => `- v${c.version} (${fecha(c.created_at)}): ${Object.keys(c.cambios).join(', ')}`);
  return [
    `**${l.nombre}** — \`${l.codigo}\``,
    `${l.organismo ?? ''}${l.unidad_compra ? ` (${l.unidad_compra})` : ''} · ${l.region ?? 's/i'}${l.sector ? ` · sector ${l.sector}` : ''}`,
    `Estado: ${l.estado}${l.activa ? ' (abierta)' : ''} · tipo ${l.tipo ?? 's/i'} · ${monto(l.monto)}`,
    `Publicación: ${fecha(l.fecha_publicacion, false)} · Cierre: ${cierre(l)}${l.fecha_adjudicacion ? ` · Adjudicación: ${fecha(l.fecha_adjudicacion, false)}` : ''}`,
    l.numero_oferentes !== null && l.numero_oferentes !== undefined ? `Oferentes: ${l.numero_oferentes}` : '',
    l.descripcion ? `\n${String(l.descripcion).slice(0, 1200)}` : '',
    l.criterios_evaluacion ? `\nCriterios de evaluación: ${l.criterios_evaluacion}` : '',
    items.length ? `\nLíneas (${l.items.length}):\n${items.join('\n')}` : '',
    cambios.length ? `\nCambios registrados:\n${cambios.join('\n')}` : '',
    `\nFicha oficial: ${l.link ?? 's/i'}`,
    `_Datos de ${l.frescura.fuente_ultima === 'api' ? 'la API oficial' : 'la descarga masiva'}, actualizados hace ${l.frescura.antiguedad_horas ?? '?'} h._`,
    pie(meta),
  ].filter(Boolean).join('\n');
}

function evidencia(factores: Obj): string {
  return Object.entries(factores)
    .map(([nombre, f]) => `${nombre} ${f.puntos}/${f.max}: ${(f.evidencia as string[]).join('; ')}`)
    .join('\n   ');
}

export function textoOportunidades(data: Obj, meta: Obj): string {
  const r = data.resultados as Obj[];
  const cabecera = `Oportunidades abiertas para **${data.cuenta}** (umbral ${data.umbral}/100):`;
  if (!r.length) {
    return [cabecera, 'No hay licitaciones abiertas sobre el umbral en el índice local.', frescura(meta), pie(meta)].join('\n');
  }
  const lineas = r.map((o, i) => {
    const a = o.afinidad as Obj;
    const faltan = (a.faltantes as string[]).length ? `\n   Falta: ${(a.faltantes as string[]).join('; ')}` : '';
    const d = o.decision as Obj | null | undefined;
    const decision = d ? `\n   Decisión del equipo: ${[d.relevancia === 'relevante' ? 'marcada relevante' : d.relevancia === 'no_relevante' ? 'marcada NO relevante' : null, d.seguimiento && d.seguimiento !== 'nueva' ? `seguimiento: ${d.seguimiento}` : null].filter(Boolean).join(' · ') || 'sin marcar'}` : '';
    return `${lineaLicitacion(o, i + 1)}\n   **Afinidad ${a.score}/100** (cobertura de datos ${a.cobertura}%)${a.desactualizada ? ' — recalculando' : ''}\n   ${evidencia(a.factores)}${faltan}${decision}`;
  });
  return [cabecera, lineas.join('\n\n'), siguiente(meta), String(meta.aviso ?? ''), frescura(meta), pie(meta)].filter(Boolean).join('\n\n');
}

export function textoAnalisis(data: Obj, meta: Obj): string {
  const l = data.licitacion as Obj;
  const a = data.afinidad as Obj | null;
  return [
    `**${l.nombre}** — \`${l.codigo}\``,
    `Decisión: **${data.decision}** — ${data.fundamento}`,
    a ? `Afinidad ${a.score}/100 · cobertura de datos ${a.cobertura}%\n   ${evidencia(a.desglose)}` : '',
    a && a.faltantes.length ? `Datos faltantes: ${a.faltantes.join('; ')}` : '',
    lineaPrecioGanar(data.precio_para_ganar),
    `Checklist:\n${(data.checklist as string[]).map((c) => `- ${c}`).join('\n')}`,
    String(data.aviso ?? ''),
    pie(meta),
  ].filter(Boolean).join('\n\n');
}

/** Defensa adicional durante despliegues: no reenviar diagnósticos de una API anterior ni en structuredContent. */
export function estadoParaCliente(data: Obj): Obj {
  const i = data.indice ?? {};
  const propias = data.oportunidades_cuenta ?? {};
  const salida: Obj = {
    indice: {
      licitaciones: i.licitaciones ?? 0,
      activas: i.activas ?? 0,
      ultima_escritura: i.ultima_escritura ?? null,
      ultimo_refresco_api: i.ultimo_refresco_api ?? null,
      antiguedad_horas: i.antiguedad_horas ?? null,
    },
    oportunidades_cuenta: { total: propias.total ?? null, ultimo_calculo: propias.ultimo_calculo ?? null },
  };
  if (data.licitacion) {
    const l = data.licitacion;
    const f = l.frescura;
    salida.licitacion = {
      codigo: l.codigo,
      indexada: l.indexada,
      estado: l.estado ?? null,
      cambios_registrados: l.cambios_registrados ?? 0,
      frescura: f ? {
        fuente_ultima: f.fuente_ultima,
        source_updated_at: f.source_updated_at ?? null,
        ingested_at: f.ingested_at ?? null,
        refreshed_at: f.refreshed_at ?? null,
        antiguedad_horas: f.antiguedad_horas ?? null,
      } : null,
    };
  }
  return salida;
}

export function textoEstado(data: Obj, meta: Obj): string {
  const i = data.indice as Obj;
  const propias = data.oportunidades_cuenta as Obj;
  const lineas = [
    `Índice público: ${i.licitaciones} licitaciones, ${i.activas} abiertas · actualizado ${fecha(i.ultima_escritura)} (hace ${i.antiguedad_horas ?? '?'} h)`,
    `Último refresco de licitaciones desde la API: ${i.ultimo_refresco_api ? fecha(i.ultimo_refresco_api) : 'sin fecha disponible'}`,
  ];
  if (propias?.total !== null && propias?.total !== undefined) {
    lineas.push(`Oportunidades de tu empresa: ${propias.total} · último cálculo ${fecha(propias.ultimo_calculo)}`);
  }
  if (data.licitacion) {
    const l = data.licitacion as Obj;
    lineas.push(l.indexada
      ? `\`${l.codigo}\`: ${l.estado}, datos de ${l.frescura?.fuente_ultima ?? 'fuente no informada'} hace ${l.frescura?.antiguedad_horas ?? '?'} h, ${l.cambios_registrados} cambios`
      : `\`${l.codigo}\`: no indexada`);
  }
  lineas.push('Datos del índice local; no son consultas en tiempo real a ChileCompra.', pie(meta));
  return lineas.join('\n');
}

/* ------------------------------------------------------------------ mercado del rubro */

function millones(n: number | null | undefined): string {
  if (n === null || n === undefined) return 's/i';
  return n >= 1_000_000 ? `$${Math.round(n / 1_000_000).toLocaleString('es-CL')} M` : pesos(n);
}

function signo(n: number | null | undefined): string {
  return n === null || n === undefined ? 's/i' : `${n > 0 ? '+' : ''}${n} %`;
}

function pct(n: number | null | undefined): string {
  return n === null || n === undefined ? 's/i' : `${String(n).replace('.', ',')} %`;
}

function filtrosTexto(f: Obj | undefined): string {
  const partes = [f?.region, f?.tipo_comprador].filter(Boolean);
  return partes.length ? ` (filtro: ${partes.join(' · ')})` : '';
}

function avisoMercado(meta: Obj): string {
  return meta.aviso ? `_${meta.aviso}_` : '';
}

export function textoPanorama(data: Obj, meta: Obj): string {
  const u = data.ultimos_12_meses as Obj;
  const c = data.cuota_mercado as Obj;
  const mesesOrden = Object.entries(data.publicaciones_por_mes as Record<string, number>).sort((a, b) => b[1] - a[1]);
  const tu = c.tu_empresa as Obj | null;
  return [
    `Panorama del rubro de **${data.cuenta}**${filtrosTexto(data.filtros)}:`,
    `- Adjudicado en 12 meses: ${millones(u.monto_adjudicado_clp)} (${signo(u.variacion_monto_pct)} frente a los 12 anteriores, ${millones(u.monto_adjudicado_12_anteriores_clp)})`,
    `- Licitaciones publicadas en 12 meses: ${u.licitaciones_publicadas} (antes ${u.licitaciones_12_anteriores}) · ${data.compradores} compradores · ${String(data.oferentes_promedio ?? 's/i').replace('.', ',')} oferentes por licitación`,
    `- Por año: ${(data.por_anio as Obj[]).map((a) => `${a.anio} ${millones(a.monto_clp)}`).join(' · ')} (el primero y el último pueden estar incompletos)`,
    mesesOrden.length ? `- Meses con más publicaciones: ${mesesOrden.slice(0, 2).map(([m, n]) => `${m} (${n})`).join(', ')}; con menos: ${mesesOrden.at(-1)![0]} (${mesesOrden.at(-1)![1]})` : '',
    `- Regiones: ${(data.regiones as Obj[]).slice(0, 5).map((r) => `${r.region} ${pct(r.pct_monto)}`).join(' · ')}`,
    `- Tipos de comprador: ${(data.tipos_comprador as Obj[]).slice(0, 5).map((t) => `${t.tipo_comprador} ${pct(t.pct_monto)}`).join(' · ')}`,
    `\nCuota de mercado (${millones(c.monto_adjudicado_clp)} adjudicados a ${c.proveedores_que_ganaron} proveedores; los 10 primeros concentran ${c.concentracion_top10_pct} %):`,
    (c.top10 as Obj[]).map((p, i) => `${i + 1}. ${p.proveedor} — ${millones(p.monto_clp)} (${pct(p.pct)}), ${p.adjudicaciones} adjudicaciones en ${p.compradores} compradores`).join('\n'),
    tu === null ? 'Tu empresa: sin RUT en el perfil, no se puede calcular su posición.'
      : tu.posicion ? `Tu empresa: puesto ${tu.posicion}, ${pct(tu.pct)} del rubro (${millones(tu.monto_clp)} en ${tu.adjudicaciones} adjudicaciones).`
        : 'Tu empresa: sin adjudicaciones en el rubro en el período.',
    avisoMercado(meta),
    pie(meta),
  ].filter(Boolean).join('\n');
}

export function textoCompetencia(data: Obj, meta: Obj): string {
  const r = data.resumen as Obj;
  const poca = (data.compradores_poca_competencia as Obj[]).map((c, i) => {
    const dom = c.proveedor_dominante as Obj | null;
    return `${i + 1}. **${c.organismo}** (${c.tipo_comprador}) — ${millones(c.monto_adjudicado_clp)} en el rubro · ${c.con_un_oferente_pct} % con un solo oferente · ${String(c.oferentes_promedio ?? 's/i').replace('.', ',')} oferentes promedio`
      + (dom ? ` · dominante: ${dom.proveedor} (${dom.pct_monto} %)` : ' · sin proveedor dominante')
      + (c.abiertas_ahora ? ` · ${c.abiertas_ahora} abiertas ahora` : '');
  });
  const desiertas = (data.desiertas as Obj[]).slice(0, 8).map((d) => {
    const v = d.volvio_a_publicarse as Obj | null;
    return `- \`${d.codigo}\` ${d.nombre} — ${d.organismo}, ${fecha(d.fecha_publicacion, false)}${d.monto_estimado_clp ? `, estimado ${millones(d.monto_estimado_clp)}` : ''}: `
      + (v ? `volvió a publicarse como \`${v.codigo}\`${v.abierta ? ' (abierta)' : ''}` : 'aún no vuelve a publicarse');
  });
  const contratos = (data.contratos_para_arrebatar as Obj[]).slice(0, 8).map((c) =>
    `- \`${c.codigo}\` ${c.nombre} — ${c.organismo}: lo tiene ${c.proveedor_actual ?? 's/i'} (${millones(c.monto_adjudicado_clp)}), termina ${fecha(c.fin_estimado, false)}`
    + (c.gano_sin_competencia ? ', lo ganó sin competencia' : '') + (c.posible_relicitacion ? `; posible re-licitación \`${c.posible_relicitacion}\`` : ''));
  return [
    `Dónde competir con ventaja — **${data.cuenta}**${filtrosTexto(data.filtros)}:`,
    `- ${pct(r.licitaciones_con_un_oferente_pct)} de las licitaciones del rubro tuvo un solo oferente (${r.licitaciones_con_un_oferente} de ${r.licitaciones_con_oferentes_conocidos})`,
    `- ${r.compradores_poca_competencia} compradores con poca competencia · ${r.desiertas_sin_volver_a_publicarse} de ${r.desiertas_12_meses} desiertas del año aún no vuelven · ${r.contratos_para_arrebatar} contratos para arrebatar en ${r.cuentas_objetivo} cuentas objetivo`,
    poca.length ? `\nCompradores con poca competencia (por gasto):\n${poca.join('\n')}` : '',
    desiertas.length ? `\nDesiertas o revocadas del último año:\n${desiertas.join('\n')}` : '',
    r.cuentas_objetivo ? (contratos.length ? `\nContratos de la competencia que vencen en tus cuentas objetivo:\n${contratos.join('\n')}` : '\nNingún contrato de la competencia vence pronto en tus cuentas objetivo.')
      : '\nSin cuentas objetivo: elígelas en el panel para ver contratos para arrebatar.',
    avisoMercado(meta),
    pie(meta),
  ].filter(Boolean).join('\n');
}

function bloquePrecio(nombre: string, publicado: string, r: Obj | undefined): string {
  if (!r) return '';
  if (!r.casos) return `**${nombre}**: sin casos suficientes.`;
  const p = r.precio_ganador_pct as Obj;
  const tramos = Object.entries(r.por_competencia as Record<string, Obj>)
    .filter(([, t]) => t.mediana_pct !== null).map(([k, t]) => `${k}: ${pct(t.mediana_pct)}`).join(' · ');
  const pesosR = r.rango_en_pesos as Obj | null;
  return [
    `**${nombre}** (${r.casos} casos): el ganador cobró en mediana el ${pct(p.mediana)} del ${publicado} (rango típico ${pct(p.p25)}–${pct(p.p75)}).`,
    `  La más barata ganó el ${pct(r.gano_la_mas_barata_pct)} de las veces (${r.casos_comparables} comparables).`,
    tramos ? `  Según competidores — ${tramos}.` : '',
    pesosR ? `  Para el monto indicado: se suele ganar entre ${pesos(pesosR.p25)} y ${pesos(pesosR.p75)} (mediana ${pesos(pesosR.mediana)}).` : '',
  ].filter(Boolean).join('\n');
}

export function textoPrecios(data: Obj, meta: Obj): string {
  return [
    `Precios para ganar en el rubro de **${data.cuenta}**${filtrosTexto(data.filtros)}:`,
    bloquePrecio('Licitación', 'monto estimado', data.licitacion),
    bloquePrecio('Compra Ágil', 'monto disponible', data.compra_agil),
    meta.nota ? `_${meta.nota}_` : '',
    avisoMercado(meta),
    pie(meta),
  ].filter(Boolean).join('\n\n');
}

/** Línea del precio para ganar en el análisis de una licitación. */
export function lineaPrecioGanar(p: Obj | null | undefined): string {
  if (!p) return '';
  const base = p.base === 'comprador' ? 'este comprador' : p.base === 'tipo' ? String(p.base_rotulo).toLowerCase() : 'el rubro';
  const rango = p.montos ? `${pesos(p.montos.p25)} – ${pesos(p.montos.p75)} (mediana ${pesos(p.montos.mediana)})` : '';
  const pcts = `${Math.round(p.p25 * 100)}–${Math.round(p.p75 * 100)} % del monto estimado`;
  return `Precio para ganar: ${rango ? `${rango}, ` : ''}${pcts}, según ${p.casos} licitaciones adjudicadas de ${base}`
    + (p.competidores_tipicos ? `; ahí suelen competir ${p.competidores_tipicos} oferentes` : '')
    + (p.pct_mas_barato !== null ? `; la oferta más barata ganó el ${p.pct_mas_barato} % de las veces` : '') + '. Es referencia histórica, no probabilidad de ganar.';
}

/* ------------------------------------------------------------------ calibración del perfil */

function lista(nombre: string, valores: unknown[] | undefined): string {
  return `- ${nombre} (${valores?.length ?? 0}): ${valores?.length ? valores.join('; ') : '—'}`;
}

export function textoPerfil(data: Obj, meta: Obj): string {
  const p = data.perfil as Obj;
  const c = data.calibracion as Obj;
  const tramos = Object.entries((c.precision_por_tramo ?? {}) as Record<string, Obj>)
    .map(([t, v]) => `${t} pts: ${v.precision ?? 's/i'} % sirve (${v.relevantes} sí / ${v.no_relevantes} no)`);
  const ejemplos = (titulo: string, filas: Obj[]) => filas.length
    ? `${titulo}:\n${filas.map((e) => `- \`${e.codigo}\` ${e.nombre} — ${e.organismo ?? 's/i'}${e.motivo ? ` (motivo: ${e.motivo})` : ''}${e.puntaje !== null && e.puntaje !== undefined ? ` · ${e.puntaje} pts` : ''}`).join('\n')}` : '';
  const m = data.mercado as Obj;
  return [
    `Perfil de **${data.cuenta}** (versión ${p.version}, umbral ${p.umbral}/100, montos ${p.monto_min_clp ? pesos(p.monto_min_clp) : 'sin mínimo'} a ${p.monto_max_clp ? pesos(p.monto_max_clp) : 'sin máximo'}):`,
    lista('Servicios', p.servicios), lista('Términos genéricos', p.terminos_genericos), lista('Rubros UNSPSC', p.rubros_unspsc),
    lista('Exclusiones', p.exclusiones), lista('Capacidades', p.capacidades), lista('Regiones', p.regiones), lista('Sectores', p.sectores),
    m?.licitaciones_36_meses !== null && m?.licitaciones_36_meses !== undefined ? `Mercado actual: ${m.licitaciones_36_meses} licitaciones del rubro en 36 meses${m.desactualizado ? ' (recalculándose)' : ''}.` : 'Mercado aún no calculado.',
    c.revisadas_por_el_equipo
      ? `\nCalibración (${c.revisadas_por_el_equipo} revisadas por el equipo): ${tramos.join(' · ') || 's/i'}`
        + ((c.motivos_no_aplica as Obj[]).length ? `\nMotivos de "no aplica": ${(c.motivos_no_aplica as Obj[]).map((x) => `${x.motivo ?? 'sin motivo'} (${x.n})`).join(', ')}` : '')
      : '\nEl equipo aún no marca licitaciones como "me sirve" o "no aplica": calibra con simular_perfil revisando los ejemplos.',
    ejemplos('Marcadas como "no aplica" (pistas para exclusiones)', c.ejemplos_no_aplica ?? []),
    ejemplos('Marcadas como "me sirve"', c.ejemplos_me_sirve ?? []),
    ejemplos('Omisiones (el equipo las agregó porque el sistema no las mostró)', c.omisiones?.map((o: Obj) => ({ codigo: o.codigo_externo, nombre: o.nombre, puntaje: o.score_al_decidir })) ?? []),
    String(meta.nota ?? ''),
    pie(meta),
  ].filter(Boolean).join('\n');
}

function ejemplosSimulacion(titulo: string, filas: Obj[]): string {
  return filas.length ? `${titulo}:\n${filas.map((e) => `- \`${e.codigo}\` ${e.nombre} — ${e.organismo ?? 's/i'} (${e.publicada})${e.por?.length ? ` ← ${e.por.join(', ')}` : ''}`).join('\n')}` : '';
}

export function textoSimulacion(data: Obj, meta: Obj): string {
  const a = data.abiertas as Obj;
  const m = data.mercado as Obj;
  const cambios = Object.entries(data.cambios as Record<string, unknown>).map(([k, v]) => `${k.replace('_', ' ')}: ${Array.isArray(v) ? v.join('; ') : v}`);
  const delta = (antes: number, despues: number) => `${antes} → ${despues} (${despues - antes >= 0 ? '+' : ''}${despues - antes})`;
  return [
    `**Simulación del perfil de ${data.cuenta}** — no se guardó nada.`,
    `Cambios: ${cambios.join(' · ')}`,
    `\nAbiertas sobre el umbral: ${delta(a.sobre_umbral_actual, a.sobre_umbral_borrador)} de ${a.total_abiertas} abiertas · entran ${a.entran}, salen ${a.salen}`,
    ejemplosSimulacion('Abiertas que entran', a.ejemplos_entran),
    ejemplosSimulacion('Abiertas que salen', a.ejemplos_salen),
    `\nMercado de ${m.ventana_meses} meses: ${delta(m.licitaciones_actual, m.licitaciones_borrador)} licitaciones del rubro · entran ${m.entran}, salen ${m.salen}${m.mercado_actual_desactualizado ? ' (el mercado actual corresponde a un perfil anterior)' : ''}`,
    ejemplosSimulacion('Ejemplos que entran (← término que las trae)', m.ejemplos_entran),
    ejemplosSimulacion('Ejemplos que salen (← por qué)', m.ejemplos_salen),
    (m.aporte_por_termino as Obj[]).length ? `Aporte por término (licitaciones que trae cada uno; un término con muchas ajenas al negocio es ruido):\n${(m.aporte_por_termino as Obj[]).map((t) => `${t.termino} ${t.licitaciones}`).join(' · ')}` : '',
    (m.competidores_borrador as Obj[]).length ? `Competidores que resultarían (por monto ganado):\n${(m.competidores_borrador as Obj[]).map((c, i) => `${i + 1}. ${c.proveedor} — ${c.adjudicaciones} adjudicaciones, ${millones(c.monto_clp)}`).join('\n')}` : '',
    `\n_${meta.aviso ?? data.aviso ?? 'Simulación sin guardar.'}_`,
    pie(meta),
  ].filter(Boolean).join('\n');
}
