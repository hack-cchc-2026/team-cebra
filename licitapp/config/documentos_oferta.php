<?php
/**
 * Carga y validación documental de la carpeta de oferta (journey del oferente, paso 13).
 *
 * Extiende el expediente (config/expediente.php: guardarDocumento, almacenamiento privado por sha256, descarga con
 * sesión) con:
 *   · Seguridad del archivo y texto extraído (config/documentos_seguridad.php).
 *   · Lo DECLARADO por el oferente al subir (vencimiento, emisión) y el requisito del checklist que acredita.
 *   · VALIDACIÓN DE NEGOCIO determinista (validarDocumentoOferta, regla DOCUMENTOS_REGLA_VERSION):
 *       - vigencia: vencido / por vencer respecto del CIERRE (o de la vigencia mínima que pidan las bases), o
 *         emitido con más antigüedad de la permitida;
 *       - coherencia: lo declarado vs. lo que dice el documento (fechas) y el RUT de la empresa;
 *       - cobertura: si el contenido cubre el requisito al que se asocia (palabras clave del requisito y familias
 *         conocidas: garantía, declaración jurada, vigencia de la sociedad, antecedentes laborales…).
 *     Resultado: estado (valido / por_vencer / revisar / vencido / no_cubre) con motivos citados (fragmento del texto).
 *   · Trazabilidad: documento_validaciones es append-only (versión de regla, huella, insumos); solo se agrega una fila
 *     si el resultado cambia.
 *   · Estado documental de la carpeta (estadoDocumentalCarpeta): por requisito, si está cubierto, vencido, por vencer,
 *     por revisar o sin documento. Lo consumen el checklist (panel), la viabilidad (eje documental), la auditoría de
 *     inadmisibilidad y el agente de WhatsApp (API documentos_oferta.php).
 *
 * Tolerante a la migración 044 sin aplicar: validacionDocumentalDisponible() = false y todo funciona como antes.
 */

require_once __DIR__ . '/ofertas.php';
require_once __DIR__ . '/documentos_seguridad.php';

/** Versión de la regla de validación documental. Súbela si cambia la lógica. */
const DOCUMENTOS_REGLA_VERSION = 'v1';
/** Un documento que vence dentro de estos días después del cierre queda "por vencer" (las ofertas se evalúan después). */
const DOCUMENTOS_DIAS_POR_VENCER = 30;
/** Puntaje de cobertura (0–1) desde el que el documento cubre el requisito, y desde el que lo cubre parcialmente. */
const DOCUMENTOS_COBERTURA_CUBRE = 0.5;
const DOCUMENTOS_COBERTURA_PARCIAL = 0.25;

const ESTADOS_VALIDACION_DOC = [
    'valido' => 'Válido', 'por_vencer' => 'Por vencer', 'revisar' => 'Revisar', 'vencido' => 'Vencido', 'no_cubre' => 'No cubre el requisito',
];
/** Situación de un requisito según su documento (y su estado manual). */
const SITUACIONES_REQUISITO = [
    'cubierto' => 'Cubierto por documento válido', 'por_vencer' => 'Cubierto, pero el documento vence pronto', 'listo_sin_documento' => 'Marcado listo (sin documento)',
    'no_aplica' => 'No aplica', 'revisar' => 'Documento por verificar', 'vencido' => 'Documento vencido', 'no_cubre' => 'El documento no lo cubre',
    'sin_documento' => 'Falta el documento',
];
const SITUACIONES_CUBREN = ['cubierto', 'por_vencer', 'listo_sin_documento', 'no_aplica'];

/** Familias de requisitos frecuentes: patrón en el requisito => evidencia que debe aparecer en el documento. */
const FAMILIAS_DOCUMENTO = [
    'garantia' => ['requisito' => '/garantia|boleta de garantia|poliza|seriedad|fiel cumplimiento/', 'documento' => '/garantia|boleta|poliza|vale vista|certificado de fianza|seriedad|fiel cumplimiento/', 'nombre' => 'garantía'],
    'declaracion_jurada' => ['requisito' => '/declaracion jurada/', 'documento' => '/declaracion jurada|declaro bajo juramento|declara bajo juramento|bajo fe de juramento/', 'nombre' => 'declaración jurada'],
    'vigencia_sociedad' => ['requisito' => '/vigencia (de la )?(sociedad|empresa|persona juridica)|certificado de vigencia/', 'documento' => '/certificado de vigencia|vigencia de la sociedad|registro de comercio|conservador de bienes raices|registro de empresas y sociedades/', 'nombre' => 'certificado de vigencia'],
    'laboral' => ['requisito' => '/antecedentes laborales|f30|obligaciones laborales|cumplimiento laboral/', 'documento' => '/antecedentes laborales|f ?30|direccion del trabajo|obligaciones laborales y previsionales/', 'nombre' => 'certificado de antecedentes laborales'],
    'tributario' => ['requisito' => '/deuda tributaria|situacion tributaria|tesoreria|sii/', 'documento' => '/tesoreria|servicio de impuestos internos|sii|deuda/', 'nombre' => 'certificado tributario'],
    'registro_proveedores' => ['requisito' => '/registro de proveedores|chileproveedores|habilidad|habil/', 'documento' => '/registro de proveedores|chileproveedores|habil/', 'nombre' => 'certificado de habilidad'],
    'experiencia' => ['requisito' => '/experiencia|obras similares|contratos anteriores|referencias/', 'documento' => '/experiencia|contrato|obra|recepcion|certificado|mandante|cliente/', 'nombre' => 'acreditación de experiencia'],
];
const STOPWORDS_DOCUMENTO = ['para', 'por', 'con', 'del', 'las', 'los', 'una', 'uno', 'que', 'sus', 'debe', 'deben', 'deberan', 'debera', 'segun', 'como', 'entre', 'sobre',
    'cada', 'esta', 'este', 'estos', 'estas', 'todo', 'toda', 'todos', 'todas', 'otro', 'otra', 'oferente', 'oferentes', 'documento', 'documentos', 'presentar',
    'adjuntar', 'acompanar', 'copia', 'original', 'simple', 'anexo', 'formato', 'bases', 'licitacion', 'propuesta', 'oferta', 'requisito', 'cuando',
    'corresponda', 'caso', 'parte', 'mismo', 'misma', 'dias', 'habiles', 'corridos', 'fecha', 'plazo', 'desde', 'hasta', 'emitido', 'emitida', 'menos', 'mas'];
const MESES_ES = ['enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6, 'julio' => 7, 'agosto' => 8,
    'septiembre' => 9, 'setiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12];

/** ¿Está aplicada la migración 044? (cacheado por proceso). */
function validacionDocumentalDisponible(bool $refrescar = false): bool
{
    static $ok = null;
    if ($ok === null || $refrescar) {
        try {
            $ok = (int) getDB()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('documento_validaciones', 'documento_textos')")->fetchColumn() === 2;
        } catch (Throwable) {
            $ok = false;
        }
    }
    return $ok;
}

/* ------------------------------------------------------------------ fechas y RUT en el texto */

/** Minúsculas y sin tildes, conservando dígitos y puntuación (para fechas y RUT). */
function textoPlanoDoc(string $t): string
{
    return strtr(mb_strtolower($t), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
}

/** Fechas del texto con su posición: [['fecha' => 'Y-m-d', 'pos' => int, 'crudo' => string]]. */
function fechasEnTexto(string $plano): array
{
    $r = [];
    $valida = static function (int $a, int $m, int $d): ?string {
        if ($a < 100) {
            $a += 2000;
        }
        return $a >= 1990 && $a <= 2100 && checkdate($m, $d, $a) ? sprintf('%04d-%02d-%02d', $a, $m, $d) : null;
    };
    if (preg_match_all('/\b(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4}|\d{2})\b/', $plano, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($m as $x) {
            if ($f = $valida((int) $x[3][0], (int) $x[2][0], (int) $x[1][0])) {
                $r[] = ['fecha' => $f, 'pos' => $x[0][1], 'crudo' => $x[0][0]];
            }
        }
    }
    if (preg_match_all('/\b(\d{4})-(\d{2})-(\d{2})\b/', $plano, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($m as $x) {
            if ($f = $valida((int) $x[1][0], (int) $x[2][0], (int) $x[3][0])) {
                $r[] = ['fecha' => $f, 'pos' => $x[0][1], 'crudo' => $x[0][0]];
            }
        }
    }
    $meses = implode('|', array_keys(MESES_ES));
    if (preg_match_all('/\b(\d{1,2})\s+de\s+(' . $meses . ')\s+(?:de|del)?\s*(\d{4})\b/', $plano, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($m as $x) {
            if ($f = $valida((int) $x[3][0], MESES_ES[$x[2][0]], (int) $x[1][0])) {
                $r[] = ['fecha' => $f, 'pos' => $x[0][1], 'crudo' => $x[0][0]];
            }
        }
    }
    usort($r, static fn (array $a, array $b): int => $a['pos'] <=> $b['pos']);
    return $r;
}

/** Primera fecha que aparece hasta 80 caracteres después de alguna de las palabras clave. */
function fechaTrasClave(string $plano, array $fechas, string $patronClave): ?array
{
    if (!preg_match_all($patronClave, $plano, $m, PREG_OFFSET_CAPTURE)) {
        return null;
    }
    foreach ($m[0] as [$clave, $pos]) {
        foreach ($fechas as $f) {
            if ($f['pos'] >= $pos && $f['pos'] - ($pos + strlen($clave)) <= 80) {
                return $f + ['cita' => trim(preg_replace('/\s+/', ' ', mb_strcut($plano, $pos, $f['pos'] - $pos + strlen($f['crudo']))))];
            }
        }
    }
    return null;
}

/** Vencimiento y emisión que dice el texto: ['vence' => ?array, 'emitido' => ?array] (cada uno con fecha y cita). */
function fechasClaveDocumento(string $texto): array
{
    $plano = textoPlanoDoc($texto);
    $fechas = fechasEnTexto($plano);
    if (!$fechas) {
        return ['vence' => null, 'emitido' => null];
    }
    return [
        'vence' => fechaTrasClave($plano, $fechas, '/fecha de (vencimiento|expiracion|termino)|vencimiento|vence el|vence|vigente hasta|vigencia hasta|valid[oa] hasta|expira|hasta el/'),
        'emitido' => fechaTrasClave($plano, $fechas, '/fecha de emision|emitid[oa] el|emitid[oa] con fecha|emision|expedid[oa]|otorgad[oa] el|fecha de otorgamiento/'),
    ];
}

/** RUT válidos que aparecen en el texto (normalizados "12345678-K"). */
function rutsEnTexto(string $texto): array
{
    require_once __DIR__ . '/inteligencia.php';
    $r = [];
    if (preg_match_all('/\b(\d{1,2}\.?\d{3}\.?\d{3})\s?-\s?([\dkK])\b/', $texto, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            $rut = normalizarRut($x[1] . '-' . $x[2]);
            if ($rut !== null && rutValido($rut)) {
                $r[$rut] = true;
            }
        }
    }
    return array_keys($r);
}

/** Días que piden las bases en el texto del requisito: vigencia mínima tras el cierre y antigüedad máxima de emisión. */
function plazosDelRequisito(string $textoRequisito): array
{
    $t = normalizarTexto($textoRequisito);
    $vig = preg_match('/vigencia (minima )?(de |no inferior a |por al menos |de al menos )?(\d{1,3}) dias/', $t, $m) ? (int) $m[3] : null;
    $ant = preg_match('/(antiguedad|emitid[oa]s?|emision|fecha de emision)( no)? (superior|mayor) a (\d{1,3}) dias/', $t, $m2) ? (int) $m2[4]
        : (preg_match('/(con|de) (no mas|menos) de (\d{1,3}) dias de (antiguedad|emision|emitido)/', $t, $m3) ? (int) $m3[3] : null);
    return ['vigencia_minima_dias' => $vig, 'antiguedad_maxima_dias' => $ant,
        'exige_vigencia' => (bool) preg_match('/vigen|vencimiento|garantia|poliza|boleta/', $t)];
}

/* ------------------------------------------------------------------ cobertura del requisito */

/** Palabras significativas de un texto (normalizado, sin stopwords, 4+ letras). */
function palabrasClaveDoc(string $texto): array
{
    $r = [];
    foreach (explode(' ', normalizarTexto($texto)) as $p) {
        if (mb_strlen($p) >= 4 && !ctype_digit($p) && !in_array($p, STOPWORDS_DOCUMENTO, true)) {
            $r[$p] = true;
        }
    }
    return array_keys($r);
}

/** ¿Aparece la palabra (o su raíz de 5+ letras, para plural/singular) en el texto normalizado? */
function palabraEnTexto(string $palabra, string $normal): bool
{
    $raiz = mb_strlen($palabra) > 6 ? mb_substr($palabra, 0, max(5, mb_strlen($palabra) - 2)) : $palabra;
    return (bool) preg_match('/\b' . preg_quote($raiz, '/') . '/', $normal);
}

/** Fragmento del texto original alrededor de la primera aparición de una palabra (para citar). */
function citaDocumento(string $texto, string $palabra, int $ancho = 140): ?string
{
    $plano = textoPlanoDoc($texto);
    $pos = mb_strpos($plano, $palabra);
    if ($pos === false) {
        return null;
    }
    $desde = max(0, $pos - intdiv($ancho, 3));
    $frag = trim(preg_replace('/\s+/u', ' ', mb_substr($texto, $desde, $ancho)));
    return ($desde > 0 ? '…' : '') . $frag . '…';
}

/**
 * Cobertura de un requisito por el contenido del documento. Devuelve ['cobertura','puntaje','encontradas','faltantes',
 * 'familia','cita'].
 */
function coberturaRequisito(array $item, string $nombreDoc, ?string $texto): array
{
    $textoReq = (string) $item['titulo'];
    $claves = palabrasClaveDoc($textoReq);
    if (count($claves) < 2 && !empty($item['detalle'])) {
        $claves = array_values(array_unique(array_merge($claves, array_slice(palabrasClaveDoc((string) $item['detalle']), 0, 8))));
    }
    $reqNormal = normalizarTexto($textoReq . ' ' . ($item['detalle'] ?? ''));
    $familia = null;
    foreach (FAMILIAS_DOCUMENTO as $clave => $f) {
        if (preg_match($f['requisito'], $reqNormal)) {
            $familia = $clave;
            break;
        }
    }
    $hayTexto = $texto !== null && trim($texto) !== '';
    $normal = normalizarTexto(($hayTexto ? $texto : '') . ' ' . $nombreDoc);
    $encontradas = array_values(array_filter($claves, static fn (string $p): bool => palabraEnTexto($p, $normal)));
    $faltantes = array_values(array_diff($claves, $encontradas));
    $puntaje = $claves ? count($encontradas) / count($claves) : 0.0;
    $familiaOk = null;
    if ($familia !== null) {
        $familiaOk = (bool) preg_match(FAMILIAS_DOCUMENTO[$familia]['documento'], $normal);
        $puntaje = $familiaOk ? max($puntaje, 0.6) : min($puntaje, 0.3);
    }
    $cita = null;
    if ($hayTexto) {
        foreach ($encontradas as $p) {
            if ($cita = citaDocumento($texto, mb_substr($p, 0, max(5, mb_strlen($p) - 2)))) {
                break;
            }
        }
    }
    $cobertura = !$hayTexto ? 'no_verificable'
        : ($puntaje >= DOCUMENTOS_COBERTURA_CUBRE ? 'cubre' : ($puntaje >= DOCUMENTOS_COBERTURA_PARCIAL ? 'parcial' : 'no_cubre'));
    return ['cobertura' => $cobertura, 'puntaje' => round($puntaje, 2), 'encontradas' => $encontradas, 'faltantes' => $faltantes,
        'familia' => $familia, 'familia_ok' => $familiaOk, 'cita' => $cita];
}

/* ------------------------------------------------------------------ validación de negocio (pura) */

/**
 * Valida un documento contra el requisito al que se asocia (o solo su vigencia si no hay requisito). PURA y
 * determinista: no toca la base. $ctx: ['fecha_cierre' => ?string, 'rut_empresa' => ?string, 'hoy' => ?'Y-m-d'].
 * $extraccion: fila de documento_textos (estado, texto) o null.
 * Devuelve ['estado','estado_nombre','vigencia','vence','vence_fuente','emitido','cobertura','cobertura_puntaje',
 * 'coherencia','motivos'=>[['clave','severidad'=>ok|revisar|bloquea,'texto','cita']],'regla_version','huella','inputs'].
 */
function validarDocumentoOferta(array $doc, ?array $item, ?array $extraccion, array $ctx): array
{
    $motivos = [];
    $mot = static function (string $clave, string $severidad, string $texto, ?string $cita = null) use (&$motivos): void {
        $motivos[] = ['clave' => $clave, 'severidad' => $severidad, 'texto' => $texto, 'cita' => $cita];
    };
    $texto = ($extraccion['estado'] ?? null) === 'ok' ? (string) $extraccion['texto'] : null;
    $hoy = $ctx['hoy'] ?? date('Y-m-d');
    $cierre = !empty($ctx['fecha_cierre']) ? substr((string) $ctx['fecha_cierre'], 0, 10) : null;
    $referencia = $cierre ?? $hoy;
    $refTxt = $cierre ? "el cierre ($cierre)" : "hoy ($hoy)";
    $plazos = $item ? plazosDelRequisito($item['titulo'] . ' ' . ($item['detalle'] ?? '')) : ['vigencia_minima_dias' => null, 'antiguedad_maxima_dias' => null, 'exige_vigencia' => false];
    $claves = $texto !== null ? fechasClaveDocumento($texto) : ['vence' => null, 'emitido' => null];

    // Lectura del contenido.
    if ($texto === null) {
        $mot('sin_texto', 'revisar', $extraccion['detalle'] ?? 'No se pudo leer el contenido del documento: revísalo a mano.');
    }

    // ---- Coherencia: lo declarado vs. lo que dice el documento.
    $coherencia = $texto === null ? 'no_verificable' : 'ok';
    $venceDecl = $doc['vence_declarado'] ?? null;
    $emitDecl = $doc['emitido_declarado'] ?? null;
    $venceExt = $claves['vence']['fecha'] ?? null;
    $emitExt = $claves['emitido']['fecha'] ?? null;
    if ($venceDecl && $venceExt && abs(strtotime($venceDecl) - strtotime($venceExt)) > 86400) {
        $coherencia = 'alerta';
        $mot('vence_incoherente', 'revisar', "Declaraste que vence el $venceDecl, pero el documento dice $venceExt. Se usa la fecha más temprana.", $claves['vence']['cita']);
    }
    if ($emitDecl && $emitExt && abs(strtotime($emitDecl) - strtotime($emitExt)) > 86400) {
        $coherencia = 'alerta';
        $mot('emision_incoherente', 'revisar', "Declaraste emisión el $emitDecl, pero el documento dice $emitExt.", $claves['emitido']['cita']);
    }
    $rutEmpresa = $ctx['rut_empresa'] ?? null;
    if ($texto !== null && $rutEmpresa) {
        $ruts = rutsEnTexto($texto);
        if ($ruts && !in_array($rutEmpresa, $ruts, true)) {
            $coherencia = 'alerta';
            $mot('rut_distinto', 'revisar', sprintf('El documento menciona el RUT %s y no el de tu empresa (%s). Verifica que sea de tu empresa.',
                implode(', ', array_slice($ruts, 0, 3)), $rutEmpresa));
        } elseif ($ruts) {
            $mot('rut_ok', 'ok', "El documento menciona el RUT de tu empresa ($rutEmpresa).");
        }
    }

    // ---- Vigencia (respecto del cierre).
    $vence = null;
    $venceFuente = null;
    if ($venceDecl && $venceExt) {
        $vence = min($venceDecl, $venceExt);
        $venceFuente = $vence === $venceDecl ? 'declarada' : 'extraida';
    } elseif ($venceDecl) {
        [$vence, $venceFuente] = [$venceDecl, 'declarada'];
    } elseif ($venceExt) {
        [$vence, $venceFuente] = [$venceExt, 'extraida'];
    }
    $emitido = $emitDecl ?: $emitExt;
    $vigencia = 'sin_fecha';
    $citaVence = $venceFuente === 'extraida' ? ($claves['vence']['cita'] ?? null) : null;
    $origenVence = $venceFuente === 'declarada' ? 'declarado al subir' : 'según el documento';
    if ($vence !== null) {
        $minimo = $plazos['vigencia_minima_dias'];
        $exigido = $minimo ? date('Y-m-d', strtotime("$referencia +$minimo days")) : $referencia;
        if ($vence < $referencia) {
            $vigencia = 'vencido';
            $mot('vencido', 'bloquea', "Vence el $vence ($origenVence), antes de $refTxt: no estará vigente al presentar.", $citaVence);
        } elseif ($minimo && $vence < $exigido) {
            $vigencia = 'vencido';
            $mot('vigencia_insuficiente', 'bloquea', "Las bases piden vigencia de $minimo días desde $refTxt (hasta $exigido) y el documento vence el $vence ($origenVence).", $citaVence);
        } elseif ($vence < date('Y-m-d', strtotime("$exigido +" . DOCUMENTOS_DIAS_POR_VENCER . ' days'))) {
            $vigencia = 'por_vencer';
            $mot('por_vencer', 'revisar', sprintf('Vence el %s (%s), menos de %d días después de %s: puede vencer durante la evaluación.',
                $vence, $origenVence, DOCUMENTOS_DIAS_POR_VENCER, $minimo ? "la vigencia mínima exigida ($exigido)" : $refTxt), $citaVence);
        } else {
            $vigencia = 'vigente';
            $mot('vigente', 'ok', "Vigente hasta el $vence ($origenVence).", $citaVence);
        }
    }
    if ($vigencia !== 'vencido' && $plazos['antiguedad_maxima_dias'] !== null) {
        $max = $plazos['antiguedad_maxima_dias'];
        if ($emitido === null) {
            $mot('sin_emision', 'revisar', "Las bases piden una antigüedad máxima de $max días y no se encontró la fecha de emisión: decláralas al subir.");
        } elseif ($emitido < date('Y-m-d', strtotime("$referencia -$max days"))) {
            $vigencia = 'antiguo';
            $mot('antiguo', 'bloquea', "Emitido el $emitido: supera la antigüedad máxima de $max días respecto de $refTxt que piden las bases.",
                $emitDecl ? null : ($claves['emitido']['cita'] ?? null));
        } elseif ($vigencia === 'sin_fecha') {
            $vigencia = 'vigente';
            $mot('emision_ok', 'ok', "Emitido el $emitido, dentro de los $max días que piden las bases.");
        }
    }
    if ($vigencia === 'sin_fecha' && $plazos['exige_vigencia']) {
        $mot('sin_vencimiento', 'revisar', 'El requisito exige vigencia y no se encontró la fecha de vencimiento en el documento: declárala al subirlo.');
    }

    // ---- Cobertura del requisito.
    $cob = ['cobertura' => 'sin_requisito', 'puntaje' => null];
    if ($item !== null) {
        $cob = coberturaRequisito($item, (string) $doc['nombre'], $texto);
        $req = '«' . mb_strimwidth((string) $item['titulo'], 0, 90, '…') . '»';
        $fam = $cob['familia'] !== null ? FAMILIAS_DOCUMENTO[$cob['familia']]['nombre'] : null;
        $palabras = $cob['encontradas'] ? ' Coinciden: ' . implode(', ', array_slice($cob['encontradas'], 0, 6)) . '.' : '';
        match ($cob['cobertura']) {
            'cubre' => $mot('cubre', 'ok', "El contenido cubre el requisito $req." . $palabras, $cob['cita']),
            'parcial' => $mot('cubre_parcial', 'revisar', "El contenido cubre solo en parte el requisito $req." . $palabras
                . ($cob['faltantes'] ? ' No aparecen: ' . implode(', ', array_slice($cob['faltantes'], 0, 6)) . '.' : ''), $cob['cita']),
            'no_cubre' => $mot('no_cubre', 'bloquea', "El contenido no corresponde al requisito $req"
                . ($fam !== null && !$cob['familia_ok'] ? ": no parece un(a) $fam." : '.')
                . ($cob['faltantes'] ? ' No aparecen: ' . implode(', ', array_slice($cob['faltantes'], 0, 6)) . '.' : '')),
            default => $mot('cobertura_no_verificable', 'revisar', "No se pudo verificar que el documento cubra el requisito $req (sin texto legible): revísalo a mano."),
        };
    }

    // ---- Estado final.
    $estado = match (true) {
        in_array($vigencia, ['vencido', 'antiguo'], true) => 'vencido',
        $cob['cobertura'] === 'no_cubre' => 'no_cubre',
        (bool) array_filter($motivos, static fn (array $m): bool => $m['severidad'] === 'revisar' && $m['clave'] !== 'por_vencer') => 'revisar',
        $vigencia === 'por_vencer' => 'por_vencer',
        default => 'valido',
    };
    $base = ['estado' => $estado, 'vigencia' => $vigencia, 'vence' => $vence, 'cobertura' => $cob['cobertura'], 'coherencia' => $coherencia,
        'motivos' => array_map(static fn (array $m): string => $m['clave'] . ':' . $m['texto'], $motivos), 'item_id' => $item['id'] ?? null, 'regla' => DOCUMENTOS_REGLA_VERSION];
    return [
        'estado' => $estado,
        'estado_nombre' => ESTADOS_VALIDACION_DOC[$estado],
        'vigencia' => $vigencia,
        'vence' => $vence,
        'vence_fuente' => $venceFuente,
        'emitido' => $emitido,
        'cobertura' => $cob['cobertura'],
        'cobertura_puntaje' => $cob['puntaje'],
        'coherencia' => $coherencia,
        'motivos' => $motivos,
        'regla_version' => DOCUMENTOS_REGLA_VERSION,
        'huella' => hash('sha256', json_encode($base, JSON_UNESCAPED_UNICODE)),
        'inputs' => [
            'regla_version' => DOCUMENTOS_REGLA_VERSION, 'referencia' => $referencia, 'fecha_cierre' => $cierre,
            'documento' => ['id' => $doc['id'] ?? null, 'nombre' => $doc['nombre'], 'mime' => $doc['mime'] ?? null, 'sha256' => $doc['sha256'] ?? null],
            'requisito' => $item ? ['id' => $item['id'], 'titulo' => $item['titulo'], 'excluyente' => (bool) $item['excluyente'], 'tipo' => $item['tipo']] : null,
            'declarado' => ['vence' => $venceDecl, 'emitido' => $emitDecl], 'extraido' => ['vence' => $venceExt, 'emitido' => $emitExt],
            'plazos_bases' => $plazos, 'texto' => ['estado' => $extraccion['estado'] ?? null, 'caracteres' => $extraccion['caracteres'] ?? null],
            'rut_empresa' => $rutEmpresa, 'cobertura' => $cob,
        ],
    ];
}

/* ------------------------------------------------------------------ persistencia */

function textoDocumento(int $accountId, int $documentoId): ?array
{
    if (!validacionDocumentalDisponible()) {
        return null;
    }
    $stmt = getDB()->prepare('SELECT * FROM documento_textos WHERE documento_id = ? AND account_id = ?');
    $stmt->execute([$documentoId, $accountId]);
    return $stmt->fetch() ?: null;
}

function guardarTextoDocumento(int $accountId, int $documentoId, array $ext): void
{
    getDB()->prepare('INSERT INTO documento_textos (documento_id, account_id, estado, metodo, texto, caracteres, paginas, detalle) VALUES (?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE estado = VALUES(estado), metodo = VALUES(metodo), texto = VALUES(texto), caracteres = VALUES(caracteres),
            paginas = VALUES(paginas), detalle = VALUES(detalle), created_at = NOW()')
        ->execute([$documentoId, $accountId, $ext['estado'], $ext['metodo'], $ext['texto'], mb_strlen((string) $ext['texto']), $ext['paginas'],
            $ext['detalle'] !== null ? mb_substr((string) $ext['detalle'], 0, 300) : null]);
}

/** Extrae (de nuevo) el texto del archivo guardado y lo persiste. */
function extraerYGuardarTexto(int $accountId, array $doc): array
{
    $ruta = rutaDocumento($doc);
    $ext = array_search($doc['mime'], array_map(static fn (array $m): string => $m[0], FORMATOS_DOCUMENTO), true) ?: '';
    if ($ext === '' && in_array($doc['mime'], ['application/zip'], true)) {
        $ext = strtolower(pathinfo((string) ($doc['nombre_original'] ?? $doc['nombre']), PATHINFO_EXTENSION));
    }
    $r = is_file($ruta) ? extraerTextoDocumento($ruta, $ext)
        : ['estado' => 'error', 'metodo' => 'ninguno', 'texto' => null, 'paginas' => null, 'detalle' => 'El archivo no está en el almacenamiento.'];
    guardarTextoDocumento($accountId, (int) $doc['id'], $r);
    return textoDocumento($accountId, (int) $doc['id']) ?? $r;
}

function rutEmpresaCuenta(int $accountId): ?string
{
    $stmt = getDB()->prepare('SELECT rut_empresa FROM perfiles WHERE account_id = ?');
    $stmt->execute([$accountId]);
    $r = $stmt->fetchColumn();
    return $r ? (string) $r : null;
}

/** Última validación guardada de un documento (para un requisito, o sin requisito). */
function ultimaValidacionDocumento(int $accountId, int $documentoId, ?int $itemId): ?array
{
    if (!validacionDocumentalDisponible()) {
        return null;
    }
    $stmt = getDB()->prepare('SELECT * FROM documento_validaciones WHERE account_id = ? AND documento_id = ? AND ' . ($itemId === null ? 'item_id IS NULL' : 'item_id = ?')
        . ' ORDER BY id DESC LIMIT 1');
    $stmt->execute($itemId === null ? [$accountId, $documentoId] : [$accountId, $documentoId, $itemId]);
    $v = $stmt->fetch();
    if (!$v) {
        return null;
    }
    $v['motivos'] = json_decode((string) $v['motivos'], true) ?: [];
    $v['inputs'] = json_decode((string) $v['inputs'], true);
    return $v;
}

/** Historial (append-only) de validaciones de un documento. */
function historialValidacionesDocumento(int $accountId, int $documentoId): array
{
    if (!validacionDocumentalDisponible()) {
        return [];
    }
    $stmt = getDB()->prepare('SELECT id, item_id, estado, vigencia, vence, cobertura, coherencia, regla_version, origen, validado_por, created_at
        FROM documento_validaciones WHERE account_id = ? AND documento_id = ? ORDER BY id');
    $stmt->execute([$accountId, $documentoId]);
    return $stmt->fetchAll();
}

/** Contexto de la licitación para validar: fecha de cierre y RUT de la empresa. */
function contextoValidacion(int $accountId, int $licitacionId, ?string $hoy = null): array
{
    $stmt = getDB()->prepare('SELECT fecha_cierre FROM licitaciones WHERE id = ?');
    $stmt->execute([$licitacionId]);
    return ['fecha_cierre' => $stmt->fetchColumn() ?: null, 'rut_empresa' => rutEmpresaCuenta($accountId), 'hoy' => $hoy];
}

/**
 * Valida un documento (contra un requisito o solo su vigencia) y persiste el resultado si cambió respecto de la última
 * validación (append-only, con huella). Devuelve la validación calculada + 'guardada' (bool) + 'validacion_id'.
 */
function validarYGuardarDocumento(int $accountId, int $documentoId, ?int $itemId, array $autor, ?array $ctx = null): array
{
    $doc = documentoPorId($accountId, $documentoId) ?? throw new InvalidArgumentException('El documento no existe.');
    $item = null;
    if ($itemId !== null) {
        $item = itemOfertaPorId($accountId, $itemId);
        if ($item === null || $item['licitacion_id'] !== $doc['licitacion_id'] || $item['clase'] !== 'requisito') {
            throw new InvalidArgumentException('El requisito no es de la carpeta de este documento.');
        }
    }
    $ctx ??= contextoValidacion($accountId, (int) $doc['licitacion_id']);
    $texto = textoDocumento($accountId, $documentoId);
    if ($texto === null && validacionDocumentalDisponible()) {
        $texto = extraerYGuardarTexto($accountId, $doc);
    }
    $v = validarDocumentoOferta($doc, $item, $texto, $ctx);
    $ultima = ultimaValidacionDocumento($accountId, $documentoId, $itemId);
    $v['guardada'] = false;
    $v['validacion_id'] = $ultima['id'] ?? null;
    if (validacionDocumentalDisponible() && ($ultima === null || $ultima['huella'] !== $v['huella'])) {
        $db = getDB();
        $db->prepare('INSERT INTO documento_validaciones (account_id, documento_id, licitacion_id, item_id, estado, vigencia, vence, vence_fuente, emitido, cobertura,
                cobertura_puntaje, coherencia, motivos, huella, regla_version, inputs, validado_por, origen) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$accountId, $documentoId, $doc['licitacion_id'], $itemId, $v['estado'], $v['vigencia'], $v['vence'], $v['vence_fuente'], $v['emitido'],
                $v['cobertura'], $v['cobertura_puntaje'], $v['coherencia'], json_encode($v['motivos'], JSON_UNESCAPED_UNICODE), $v['huella'], $v['regla_version'],
                json_encode($v['inputs'], JSON_UNESCAPED_UNICODE), $autor['usuario_id'] ?? null, $autor['origen'] ?? 'sistema']);
        $v['guardada'] = true;
        $v['validacion_id'] = (int) $db->lastInsertId();
    }
    return $v;
}

/**
 * Sube un documento a la carpeta de oferta, lo valida y alimenta el checklist. $d: tipo, nombre, item_id (requisito
 * que acredita), vence, emitido (declarados). Si el documento queda válido (o por vencer) y el requisito estaba
 * pendiente, el requisito pasa a "listo" (queda en la bitácora y se puede deshacer). Devuelve ['documento',
 * 'validacion' (o null sin 044), 'requisito' (o null), 'requisito_marcado' (bool), 'avisos'].
 */
function subirDocumentoOferta(int $accountId, array $licitacion, string $rutaTemporal, string $nombreOriginal, array $d, array $autor, bool $esSubida = true): array
{
    $licId = (int) $licitacion['id'];
    $itemId = (int) ($d['item_id'] ?? 0) ?: null;
    $item = null;
    if ($itemId !== null) {
        $item = itemOfertaPorId($accountId, $itemId);
        if ($item === null || $item['licitacion_id'] !== $licId || $item['clase'] !== 'requisito' || $item['anulado']) {
            throw new InvalidArgumentException('El requisito elegido no es de esta carpeta.');
        }
    }
    $vence = isset($d['vence']) && trim((string) $d['vence']) !== '' ? fechaDocumentoDeclarada((string) $d['vence']) : null;
    $emitido = isset($d['emitido']) && trim((string) $d['emitido']) !== '' ? fechaDocumentoDeclarada((string) $d['emitido']) : null;
    if ($emitido !== null && $emitido > date('Y-m-d')) {
        throw new InvalidArgumentException('La fecha de emisión no puede ser futura.');
    }
    if ($vence !== null && $emitido !== null && $vence < $emitido) {
        throw new InvalidArgumentException('El vencimiento no puede ser anterior a la emisión.');
    }
    $doc = guardarDocumento($accountId, null, $rutaTemporal, $nombreOriginal, [
        'tipo' => $d['tipo'] ?? ($item ? 'anexo' : 'otro'), 'nombre' => $d['nombre'] ?? '', 'licitacion' => $licitacion['codigo_externo'],
        'vence_declarado' => $vence, 'emitido_declarado' => $emitido,
    ], $autor, $esSubida);
    $r = ['documento' => $doc, 'validacion' => null, 'requisito' => $item, 'requisito_marcado' => false, 'avisos' => $doc['avisos'] ?? [], 'presupuesto' => null];
    if ($item !== null) {
        guardarItemOferta($accountId, $licId, ['documento_id' => (string) $doc['id']], $autor, $item['id']);
    }
    // Incremento 4: un XLSX se revisa además como presupuesto (reglas económicas). No bloquea la subida si falla.
    require_once __DIR__ . '/presupuesto_oferta.php';
    $itemEconomico = $item !== null && ($item['tipo'] === 'economico' || preg_match('~presupuesto|itemizado|economic|precios? unitarios|apu~u', normalPresupuesto($item['titulo'])));
    if (esDocumentoXlsx($doc)) {
        try {
            // Un XLSX que no es itemizado (carta Gantt, evaluación) solo se registra como presupuesto si se asoció al anexo económico.
            $previa = validarPresupuestoDocumento($accountId, $doc);
            if ($previa['estado'] !== 'no_legible' || $itemEconomico) {
                $r['presupuesto'] = validarYGuardarPresupuesto($accountId, (int) $doc['id'], $autor);
            }
        } catch (Throwable $e) {
            logMsg('error', 'No se pudo revisar el presupuesto: ' . $e->getMessage(), ['documento' => $doc['id']]);
        }
    }
    if (!validacionDocumentalDisponible()) {
        return $r;
    }
    extraerYGuardarTexto($accountId, $doc);
    $r['validacion'] = validarYGuardarDocumento($accountId, (int) $doc['id'], $item['id'] ?? null, $autor);
    // El anexo económico no se da por listo si su presupuesto es incoherente o ilegible (lo señala la viabilidad).
    $presupuestoBloquea = $itemEconomico && $r['presupuesto'] !== null && in_array($r['presupuesto']['estado'], ['incoherente', 'no_legible'], true);
    if ($item !== null && $item['estado'] === 'pendiente' && !$presupuestoBloquea && in_array($r['validacion']['estado'], ['valido', 'por_vencer'], true)) {
        guardarItemOferta($accountId, $licId, ['estado' => 'listo'], $autor, $item['id']);
        $r['requisito_marcado'] = true;
    }
    if ($item !== null) {
        $r['requisito'] = itemOfertaPorId($accountId, $item['id']);
    }
    return $r;
}

/** "2026-12-31" o "31-12-2026" / "31/12/2026" → Y-m-d. */
function fechaDocumentoDeclarada(string $v): string
{
    $v = trim($v);
    foreach (['!Y-m-d', '!d-m-Y', '!d/m/Y'] as $f) {
        $d = DateTime::createFromFormat($f, $v);
        if ($d && $d->format(substr($f, 1)) === $v && $d->format('Y') >= 1990 && $d->format('Y') <= 2100) {
            return $d->format('Y-m-d');
        }
    }
    throw new InvalidArgumentException('Fecha declarada no válida (AAAA-MM-DD).');
}

/* ------------------------------------------------------------------ estado documental de la carpeta */

/**
 * Estado documental de la carpeta: por requisito, su documento y validación (recalculada al momento: las fechas se
 * mueven), y su situación (SITUACIONES_REQUISITO). También los documentos sin requisito (solo vigencia). $persistir:
 * guarda las validaciones que cambiaron (el panel lo hace al abrir la carpeta). Devuelve ['disponible','requisitos',
 * 'documentos_sueltos','resumen'=>[...], 'regla_version'].
 */
function estadoDocumentalCarpeta(int $accountId, int $licitacionId, bool $persistir = false, ?array $autor = null, ?string $hoy = null): array
{
    $items = array_values(array_filter(itemsOferta($accountId, $licitacionId, 'requisito')));
    $docs = [];
    foreach (documentosLicitacion($accountId, $licitacionId) as $d) {
        $docs[$d['id']] = $d;
    }
    $disponible = validacionDocumentalDisponible();
    $ctx = contextoValidacion($accountId, $licitacionId, $hoy);
    $autor ??= ['usuario_id' => null, 'api_key_id' => null, 'origen' => 'sistema'];
    $validar = static function (array $doc, ?array $item) use ($accountId, $ctx, $persistir, $autor): array {
        if ($persistir) {
            return validarYGuardarDocumento($accountId, $doc['id'], $item['id'] ?? null, $autor, $ctx);
        }
        return validarDocumentoOferta($doc, $item, textoDocumento($accountId, $doc['id']), $ctx);
    };
    $requisitos = [];
    $usados = [];
    foreach ($items as $i) {
        $doc = $i['documento_id'] !== null ? ($docs[$i['documento_id']] ?? null) : null;
        if ($doc !== null && $doc['anulado']) {
            $doc = null;
        }
        $val = null;
        if ($i['estado'] === 'no_aplica') {
            $sit = 'no_aplica';
        } elseif ($doc !== null && $disponible) {
            $usados[$doc['id']] = true;
            $val = $validar($doc, $i);
            $sit = match ($val['estado']) {
                'valido' => 'cubierto', 'por_vencer' => 'por_vencer', 'vencido' => 'vencido', 'no_cubre' => 'no_cubre', default => 'revisar',
            };
        } elseif ($i['estado'] === 'listo') {
            $sit = 'listo_sin_documento';
        } else {
            $sit = $doc !== null ? 'revisar' : 'sin_documento';
        }
        $requisitos[] = [
            'item_id' => $i['id'], 'titulo' => $i['titulo'], 'tipo' => $i['tipo'], 'excluyente' => $i['excluyente'], 'estado_item' => $i['estado'],
            'situacion' => $sit, 'situacion_nombre' => SITUACIONES_REQUISITO[$sit], 'cubre' => in_array($sit, SITUACIONES_CUBREN, true),
            'documento' => $doc ? ['id' => $doc['id'], 'nombre' => $doc['nombre'], 'mime' => $doc['mime'], 'bytes' => $doc['bytes'], 'sha256' => $doc['sha256'],
                'subido' => $doc['created_at'], 'subido_por' => $doc['subido_por_nombre'] ?? null] : null,
            'validacion' => $val,
            'fuente' => auditoriaFuenteItemDoc($i),
        ];
    }
    $sueltos = [];
    foreach ($docs as $doc) {
        if ($doc['anulado'] || isset($usados[$doc['id']])) {
            continue;
        }
        $sueltos[] = ['documento' => ['id' => $doc['id'], 'nombre' => $doc['nombre'], 'mime' => $doc['mime'], 'tipo' => $doc['tipo'], 'subido' => $doc['created_at']],
            'validacion' => $disponible && in_array($doc['tipo'], ['anexo', 'propuesta', 'otro'], true) ? $validar($doc, null) : null];
    }
    $cuenta = static fn (callable $f): int => count(array_filter($requisitos, $f));
    $resumen = [
        'requisitos' => count($requisitos),
        'cubiertos' => $cuenta(static fn (array $r): bool => $r['cubre']),
        'cubiertos_por_documento' => $cuenta(static fn (array $r): bool => in_array($r['situacion'], ['cubierto', 'por_vencer'], true)),
        'faltan' => $cuenta(static fn (array $r): bool => !$r['cubre']),
        'sin_documento' => $cuenta(static fn (array $r): bool => $r['situacion'] === 'sin_documento'),
        'vencidos' => $cuenta(static fn (array $r): bool => $r['situacion'] === 'vencido'),
        'por_vencer' => $cuenta(static fn (array $r): bool => $r['situacion'] === 'por_vencer'),
        'revisar' => $cuenta(static fn (array $r): bool => $r['situacion'] === 'revisar'),
        'no_cubre' => $cuenta(static fn (array $r): bool => $r['situacion'] === 'no_cubre'),
        'excluyentes_sin_cubrir' => $cuenta(static fn (array $r): bool => $r['excluyente'] && !$r['cubre']),
        'excluyentes_vencidos' => $cuenta(static fn (array $r): bool => $r['excluyente'] && $r['situacion'] === 'vencido'),
        'documentos_sueltos_vencidos' => count(array_filter($sueltos, static fn (array $s): bool => ($s['validacion']['estado'] ?? null) === 'vencido')),
    ];
    return ['disponible' => $disponible, 'requisitos' => $requisitos, 'documentos_sueltos' => $sueltos, 'resumen' => $resumen,
        'fecha_cierre' => $ctx['fecha_cierre'], 'regla_version' => DOCUMENTOS_REGLA_VERSION];
}

/** Cita de la fuente del requisito en las bases (igual que la auditoría). */
function auditoriaFuenteItemDoc(array $i): string
{
    $partes = array_filter([$i['fuente_archivo'] ?? null, !empty($i['fuente_pagina']) ? 'p. ' . $i['fuente_pagina'] : null]);
    return $partes ? 'Bases · ' . implode(' · ', $partes) : 'Checklist de la carpeta de oferta';
}

/** Forma para la API / el agente: qué falta, qué está vencido, qué está cubierto (sin texto extraído). */
function estadoDocumentalParaApi(array $e): array
{
    $motivos = static fn (?array $v): array => $v ? array_values(array_map(static fn (array $m): array => array_filter(['severidad' => $m['severidad'],
        'texto' => $m['texto'], 'cita' => $m['cita']], static fn ($x): bool => $x !== null),
        array_filter($v['motivos'], static fn (array $m): bool => $m['severidad'] !== 'ok' || in_array($m['clave'], ['cubre', 'vigente'], true)))) : [];
    $req = array_map(static fn (array $r): array => [
        'requisito' => $r['titulo'], 'excluyente' => $r['excluyente'], 'situacion' => $r['situacion'], 'situacion_nombre' => $r['situacion_nombre'], 'cubre' => $r['cubre'],
        'documento' => $r['documento']['nombre'] ?? null,
        'validacion' => $r['validacion'] ? ['estado' => $r['validacion']['estado'], 'vence' => $r['validacion']['vence'], 'cobertura' => $r['validacion']['cobertura'],
            'motivos' => $motivos($r['validacion'])] : null,
        'fuente' => $r['fuente'],
    ], $e['requisitos']);
    $nombres = static fn (array $sits): array => array_values(array_map(static fn (array $r): string => $r['requisito'],
        array_filter($req, static fn (array $r): bool => in_array($r['situacion'], $sits, true))));
    return [
        'validacion_disponible' => $e['disponible'],
        'resumen' => $e['resumen'],
        'faltan' => $nombres(['sin_documento', 'no_cubre', 'revisar', 'vencido']),
        'vencidos' => $nombres(['vencido']),
        'por_vencer' => $nombres(['por_vencer']),
        'cubiertos' => $nombres(['cubierto', 'por_vencer', 'listo_sin_documento', 'no_aplica']),
        'requisitos' => $req,
        'documentos_sin_requisito' => array_map(static fn (array $s): array => ['documento' => $s['documento']['nombre'],
            'estado' => $s['validacion']['estado'] ?? null, 'vence' => $s['validacion']['vence'] ?? null], $e['documentos_sueltos']),
        'fecha_cierre' => $e['fecha_cierre'],
        'regla_version' => $e['regla_version'],
    ];
}
