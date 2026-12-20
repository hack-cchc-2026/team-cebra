<?php
/**
 * Lado Licitapp del agente de WhatsApp (Fase 1).
 *
 * El canal de WhatsApp lo opera el PUENTE (SocialShop): aquí no se reimplementa. Este módulo resuelve
 * el número entrante a un usuario del panel (y con él a su cuenta y rol), entrega la configuración del
 * agente de esa cuenta y guarda la conversación para memoria/auditoría.
 *
 * Autenticación de servicio (no por cuenta): la resolución es por naturaleza cruzada entre cuentas
 * (un número puede pertenecer a cualquier cuenta), así que NO pasa por el modelo de api key por empresa
 * (api_auth/api_permisos, donde la cuenta sale siempre de la key). En su lugar usa un token de servicio
 * compartido con el puente/agente: env AGENTE_WA_TOKEN. Sin ese token no se expone ningún dato.
 */

/**
 * Normaliza un número a E.164 solo dígitos (sin + ni espacios ni signos). Devuelve null si no parece
 * un número válido (8 a 15 dígitos, como E.164). Idempotente: normalizar un número ya normalizado lo
 * devuelve igual. WhatsApp entrega el remitente como "569XXXXXXXX@c.us" o "+569 XXXX XXXX"; ambos quedan
 * en "569XXXXXXXX".
 */
function normalizarWhatsapp(?string $numero): ?string
{
    if ($numero === null) {
        return null;
    }
    // Corta cualquier sufijo de WhatsApp ("@c.us", "@s.whatsapp.net") y deja solo dígitos.
    $numero = preg_replace('/@.*$/', '', $numero);
    $soloDigitos = preg_replace('/\D+/', '', (string) $numero);
    if ($soloDigitos === '' || strlen($soloDigitos) < 8 || strlen($soloDigitos) > 15) {
        return null;
    }
    return $soloDigitos;
}

/** Token de servicio del agente, o null si no está configurado (en ese caso el endpoint responde 503). */
function agenteWaToken(): ?string
{
    $token = env('AGENTE_WA_TOKEN');
    return $token !== null && $token !== '' ? $token : null;
}

/**
 * Exige el token de servicio del agente (Bearer) o corta con 401/503. Reutiliza leerBearer() y el
 * rate limit de api_auth.php. No identifica una cuenta: solo autoriza al puente/agente a usar el servicio.
 */
function autenticarAgenteWa(): void
{
    $esperado = agenteWaToken();
    if ($esperado === null) {
        jsonError(503, 'agente_no_configurado', 'El servicio del agente de WhatsApp no está configurado (falta AGENTE_WA_TOKEN).');
    }
    $recibido = leerBearer();
    if ($recibido === null) {
        header('WWW-Authenticate: Bearer');
        jsonError(401, 'sin_credenciales', 'Falta el header Authorization: Bearer <token del agente>.');
    }
    if (!hash_equals($esperado, $recibido)) {
        header('WWW-Authenticate: Bearer error="invalid_token"');
        jsonError(401, 'credenciales_invalidas', 'Token del agente inválido.');
    }
    // Un solo origen (el puente), pero acotamos ráfagas por si el token se filtra.
    if (!rateLimit('agente_wa', (int) env('AGENTE_WA_RATE_LIMIT_MINUTO', '300'), 60)) {
        header('Retry-After: 60');
        jsonError(429, 'demasiadas_solicitudes', 'Límite de solicitudes por minuto alcanzado; reintentar en un minuto.');
    }
}

/**
 * Resuelve un número de WhatsApp (ya normalizado) al usuario activo del panel que lo tiene asignado y
 * con el agente encendido (whatsapp_activo = 1), de una cuenta activa. Devuelve [account_id, usuario] o
 * null si no hay coincidencia (el agente debe IGNORAR en ese caso: no responder nada).
 */
function resolverUsuarioPorWhatsapp(string $numero): ?array
{
    $stmt = getDB()->prepare("SELECT u.id, u.account_id, u.nombre, u.rol, u.es_superadmin, a.nombre AS cuenta, a.tipo
        FROM usuarios u JOIN accounts a ON a.id = u.account_id
        WHERE u.whatsapp_phone = ? AND u.whatsapp_activo = 1 AND u.activo = 1 AND a.estado = 'activa'
        LIMIT 1");
    $stmt->execute([$numero]);
    $fila = $stmt->fetch();
    if (!$fila) {
        return null;
    }
    return [
        'account_id' => (int) $fila['account_id'],
        'cuenta' => $fila['cuenta'],
        'tipo' => $fila['tipo'] ?? 'ofertante',
        'usuario' => [
            'id' => (int) $fila['id'],
            'nombre' => $fila['nombre'],
            'rol' => $fila['rol'],
            'es_superadmin' => (bool) $fila['es_superadmin'],
        ],
    ];
}

/** Configuración del agente de una cuenta: contexto_empresa y comportamiento (ambos pueden ser null). */
function agenteConfig(int $accountId): array
{
    $stmt = getDB()->prepare('SELECT contexto_empresa, comportamiento FROM agente_config WHERE account_id = ?');
    $stmt->execute([$accountId]);
    $fila = $stmt->fetch();
    return [
        'contexto_empresa' => $fila['contexto_empresa'] ?? null,
        'comportamiento' => $fila['comportamiento'] ?? null,
    ];
}

/** Guarda (o reemplaza) la configuración del agente de una cuenta. Texto libre, se recorta a un tope razonable. */
function guardarAgenteConfig(int $accountId, ?string $contextoEmpresa, ?string $comportamiento): void
{
    $recortar = static fn (?string $t): ?string => $t === null || trim($t) === '' ? null : mb_substr(trim($t), 0, 5000);
    getDB()->prepare('INSERT INTO agente_config (account_id, contexto_empresa, comportamiento) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE contexto_empresa = VALUES(contexto_empresa), comportamiento = VALUES(comportamiento)')
        ->execute([$accountId, $recortar($contextoEmpresa), $recortar($comportamiento)]);
}

/** Registra un mensaje de la conversación (entrante u saliente). Nunca rompe el flujo si la tabla no existe aún. */
function registrarConversacionWa(int $accountId, ?int $usuarioId, string $numero, string $direccion, string $texto): void
{
    if (!in_array($direccion, ['in', 'out'], true)) {
        return;
    }
    try {
        getDB()->prepare('INSERT INTO agente_conversacion (account_id, usuario_id, numero, direccion, texto) VALUES (?, ?, ?, ?, ?)')
            ->execute([$accountId, $usuarioId, mb_substr($numero, 0, 20), $direccion, mb_substr($texto, 0, 8000)]);
    } catch (Throwable) {
        // La auditoría nunca debe romper la respuesta al usuario.
    }
}

/** Últimos N mensajes de un número (orden cronológico), para darle memoria de conversación al agente. */
function historialConversacionWa(int $accountId, string $numero, int $limite = 10): array
{
    $limite = max(1, min(40, $limite));
    $stmt = getDB()->prepare('SELECT direccion, texto, created_at FROM agente_conversacion
        WHERE account_id = ? AND numero = ? ORDER BY id DESC LIMIT ' . $limite);
    $stmt->execute([$accountId, $numero]);
    return array_reverse($stmt->fetchAll() ?: []);
}

// ------------------------------------------------------------------------------------------------
//  Consentimiento explícito de WhatsApp (journey del oferente, paso 2).
//  Registro append-only de opt-in/opt-out por número y cuenta (fecha, origen, estado, versión del texto).
//  El consentimiento VIGENTE de un número es el último evento de (account_id, numero). El agente solo manda
//  notificaciones proactivas a números con opt-in vigente (lo aplica revisarAlertasWa, abajo).
// ------------------------------------------------------------------------------------------------

/** Versión del texto de consentimiento vigente (para dejar rastro de qué aceptó la persona). */
const CONSENTIMIENTO_WA_VERSION = '2026-12';

/**
 * Deja un evento de consentimiento (opt_in / opt_out) para un número de una cuenta. Append-only: no actualiza
 * filas previas, agrega una nueva; así queda el historial con fecha. No rompe si la tabla aún no existe (una
 * instalación sin la migración 040 sigue funcionando, solo sin registro de consentimiento).
 */
function registrarConsentimientoWa(int $accountId, ?int $usuarioId, string $numero, string $estado,
    string $origen = 'panel', ?string $textoVersion = CONSENTIMIENTO_WA_VERSION, ?int $creadoPor = null): void
{
    if (!in_array($estado, ['opt_in', 'opt_out'], true)) {
        throw new InvalidArgumentException('El estado de consentimiento debe ser opt_in u opt_out.');
    }
    $numero = normalizarWhatsapp($numero);
    if ($numero === null) {
        return; // sin número válido no hay consentimiento que registrar.
    }
    try {
        getDB()->prepare('INSERT INTO whatsapp_consentimiento (account_id, usuario_id, numero, estado, origen, texto_version, creado_por)
                VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$accountId, $usuarioId, $numero, $estado, mb_substr($origen, 0, 40), $textoVersion, $creadoPor]);
    } catch (Throwable) {
        // El registro de consentimiento nunca debe romper el alta/edición de un número.
    }
}

/**
 * Último evento de consentimiento de un número en una cuenta, o null si nunca se registró. Devuelve
 * [estado, origen, texto_version, created_at, usuario_id].
 */
function consentimientoWaVigente(int $accountId, string $numero): ?array
{
    $numero = normalizarWhatsapp($numero);
    if ($numero === null) {
        return null;
    }
    try {
        $stmt = getDB()->prepare('SELECT estado, origen, texto_version, created_at, usuario_id
            FROM whatsapp_consentimiento WHERE account_id = ? AND numero = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$accountId, $numero]);
    } catch (Throwable) {
        return null;
    }
    $f = $stmt->fetch();
    if (!$f) {
        return null;
    }
    $f['usuario_id'] = $f['usuario_id'] !== null ? (int) $f['usuario_id'] : null;
    return $f;
}

/** ¿El número tiene consentimiento (opt-in) vigente para recibir notificaciones proactivas por WhatsApp? */
function tieneConsentimientoWaVigente(int $accountId, string $numero): bool
{
    $v = consentimientoWaVigente($accountId, $numero);
    return $v !== null && $v['estado'] === 'opt_in';
}

/** Historial de consentimiento de un número (lo más reciente primero), para mostrarlo/auditarlo. */
function historialConsentimientoWa(int $accountId, string $numero, int $limite = 20): array
{
    $numero = normalizarWhatsapp($numero);
    if ($numero === null) {
        return [];
    }
    try {
        $stmt = getDB()->prepare('SELECT * FROM whatsapp_consentimiento WHERE account_id = ? AND numero = ? ORDER BY id DESC LIMIT ' . max(1, min(100, $limite)));
        $stmt->execute([$accountId, $numero]);
        return $stmt->fetchAll() ?: [];
    } catch (Throwable) {
        return [];
    }
}

// ------------------------------------------------------------------------------------------------
//  Alertas proactivas (Fase 2): el usuario se suscribe por chat y un poller del agente Node avisa.
// ------------------------------------------------------------------------------------------------

/** Ventana (horas) para avisar que un cierre "se acerca". Configurable por env. */
function alertaCierreHoras(): int
{
    return max(1, (int) env('AGENTE_WA_ALERTA_CIERRE_HORAS', '48'));
}

/**
 * Busca una licitación del índice por su código oficial. Devuelve [id, codigo, nombre, fecha_cierre, seguimiento]
 * donde seguimiento es el estado actual de la cuenta sobre esa licitación (o 'nueva' si no hay decisión), o null
 * si el código no está en el índice local.
 */
function licitacionAlertaWa(int $accountId, string $codigo): ?array
{
    // Visibilidad acotada a lo que la cuenta puede ver: públicas de ChileCompra + privadas propias.
    require_once __DIR__ . '/licitaciones_privadas.php';
    [$vis, $paramsVis] = sqlVisibleLicitaciones($accountId);
    $stmt = getDB()->prepare('SELECT id, codigo_externo, nombre, fecha_cierre FROM licitaciones l WHERE l.codigo_externo = ? AND ' . $vis . ' LIMIT 1');
    $stmt->execute(array_merge([strtoupper(trim($codigo))], $paramsVis));
    $l = $stmt->fetch();
    if (!$l) {
        return null;
    }
    $seg = getDB()->prepare('SELECT seguimiento FROM decisiones WHERE account_id = ? AND licitacion_id = ?');
    $seg->execute([$accountId, (int) $l['id']]);
    return [
        'id' => (int) $l['id'],
        'codigo' => $l['codigo_externo'],
        'nombre' => $l['nombre'],
        'fecha_cierre' => $l['fecha_cierre'],
        'seguimiento' => $seg->fetchColumn() ?: 'nueva',
    ];
}

/** Forma pública de una fila de suscripción (para devolver al agente). */
function alertaWaParaApi(array $f): array
{
    return [
        'id' => (int) $f['id'],
        'codigo' => $f['licitacion_codigo'],
        'tipo' => $f['tipo'],
        'estado_referencia' => $f['estado_referencia'],
        'fecha_referencia' => $f['fecha_referencia'],
        'activo' => (bool) $f['activo'],
        'created_at' => $f['created_at'],
    ];
}

/**
 * Crea (o reactiva/actualiza) una suscripción de alerta. Captura la referencia actual (estado de seguimiento
 * para tipo=estado; fecha de cierre para tipo=cierre) para no avisar por el estado con el que ya se suscribió.
 * Devuelve ['alerta' => ..., 'licitacion' => ['codigo','nombre']]. Lanza InvalidArgumentException si el tipo es
 * inválido o la licitación no está en el índice.
 */
function crearAlertaWa(int $accountId, ?int $usuarioId, string $numero, string $codigo, string $tipo): array
{
    if (!in_array($tipo, ['estado', 'cierre'], true)) {
        throw new InvalidArgumentException('El tipo de alerta debe ser "estado" o "cierre".');
    }
    $lic = licitacionAlertaWa($accountId, $codigo);
    if ($lic === null) {
        throw new InvalidArgumentException('Esa licitación no está en el índice local; no puedo vigilarla todavía.');
    }
    $estadoRef = $tipo === 'estado' ? $lic['seguimiento'] : null;
    $fechaRef = $tipo === 'cierre' ? $lic['fecha_cierre'] : null;
    getDB()->prepare('INSERT INTO agente_wa_alertas (account_id, usuario_id, numero, licitacion_codigo, tipo, estado_referencia, fecha_referencia, aviso_cierre_enviado, activo)
        VALUES (?, ?, ?, ?, ?, ?, ?, 0, 1)
        ON DUPLICATE KEY UPDATE usuario_id = VALUES(usuario_id), estado_referencia = VALUES(estado_referencia),
            fecha_referencia = VALUES(fecha_referencia), aviso_cierre_enviado = 0, activo = 1')
        ->execute([$accountId, $usuarioId, mb_substr($numero, 0, 20), $lic['codigo'], $tipo, $estadoRef, $fechaRef]);
    $stmt = getDB()->prepare('SELECT * FROM agente_wa_alertas WHERE account_id = ? AND numero = ? AND licitacion_codigo = ? AND tipo = ?');
    $stmt->execute([$accountId, mb_substr($numero, 0, 20), $lic['codigo'], $tipo]);
    return ['alerta' => alertaWaParaApi($stmt->fetch()), 'licitacion' => ['codigo' => $lic['codigo'], 'nombre' => $lic['nombre']]];
}

/** Suscripciones activas de un número. */
function listarAlertasWa(int $accountId, string $numero): array
{
    $stmt = getDB()->prepare('SELECT * FROM agente_wa_alertas WHERE account_id = ? AND numero = ? AND activo = 1 ORDER BY id DESC');
    $stmt->execute([$accountId, mb_substr($numero, 0, 20)]);
    return array_map('alertaWaParaApi', $stmt->fetchAll() ?: []);
}

/**
 * Cancela una suscripción del número: por id, o por licitación (+tipo opcional). Devuelve cuántas canceló.
 * Acota siempre por account_id + numero para que un número no toque alertas de otro.
 */
function cancelarAlertaWa(int $accountId, string $numero, ?int $id = null, ?string $codigo = null, ?string $tipo = null): int
{
    $numero = mb_substr($numero, 0, 20);
    if ($id !== null) {
        $stmt = getDB()->prepare('UPDATE agente_wa_alertas SET activo = 0 WHERE id = ? AND account_id = ? AND numero = ? AND activo = 1');
        $stmt->execute([$id, $accountId, $numero]);
        return $stmt->rowCount();
    }
    if ($codigo !== null && $codigo !== '') {
        $sql = 'UPDATE agente_wa_alertas SET activo = 0 WHERE account_id = ? AND numero = ? AND licitacion_codigo = ? AND activo = 1';
        $params = [$accountId, $numero, strtoupper(trim($codigo))];
        if ($tipo !== null && in_array($tipo, ['estado', 'cierre'], true)) {
            $sql .= ' AND tipo = ?';
            $params[] = $tipo;
        }
        $stmt = getDB()->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }
    throw new InvalidArgumentException('Indica el id o el código de la alerta a cancelar.');
}

/**
 * Revisa TODAS las suscripciones activas y devuelve las que tienen un cambio pendiente de avisar, SIN tocar la
 * referencia (eso lo confirma el agente tras enviar el WhatsApp, para poder reintentar si el envío falla).
 * Cada cambio: {id, account_id, numero, codigo, nombre, tipo, motivo, antes, ahora, nueva_referencia}.
 *   tipo=estado -> motivo 'cambio_estado' si decisiones.seguimiento != estado_referencia.
 *   tipo=cierre -> motivo 'cambio_fecha' si fecha_cierre cambió; o 'proximo' si el cierre entra en la ventana.
 */
function revisarAlertasWa(?int $soloAccount = null): array
{
    $sql = 'SELECT * FROM agente_wa_alertas WHERE activo = 1';
    $params = [];
    if ($soloAccount !== null) {
        $sql .= ' AND account_id = ?';
        $params[] = $soloAccount;
    }
    $stmt = getDB()->prepare($sql);
    $stmt->execute($params);
    $cambios = [];
    $ventanaHoras = alertaCierreHoras();
    $consentidos = [];
    foreach ($stmt->fetchAll() ?: [] as $s) {
        // Consentimiento explícito (paso 2): sin opt-in vigente el agente NO envía notificaciones proactivas.
        // Se evalúa por (cuenta, número) y se cachea dentro del ciclo. Enforcement determinista, server-side.
        $claveConsent = (int) $s['account_id'] . '|' . $s['numero'];
        if (!array_key_exists($claveConsent, $consentidos)) {
            $consentidos[$claveConsent] = tieneConsentimientoWaVigente((int) $s['account_id'], $s['numero']);
        }
        if (!$consentidos[$claveConsent]) {
            continue;
        }
        $lic = licitacionAlertaWa((int) $s['account_id'], $s['licitacion_codigo']);
        if ($lic === null) {
            continue; // la licitación salió del índice; no podemos comparar.
        }
        $base = [
            'id' => (int) $s['id'],
            'account_id' => (int) $s['account_id'],
            'numero' => $s['numero'],
            'codigo' => $lic['codigo'],
            'nombre' => $lic['nombre'],
            'tipo' => $s['tipo'],
        ];
        if ($s['tipo'] === 'estado') {
            if ($lic['seguimiento'] !== ($s['estado_referencia'] ?? 'nueva')) {
                $cambios[] = $base + [
                    'motivo' => 'cambio_estado',
                    'antes' => $s['estado_referencia'] ?? 'nueva',
                    'ahora' => $lic['seguimiento'],
                    'nueva_referencia' => ['estado_referencia' => $lic['seguimiento']],
                ];
            }
            continue;
        }
        // tipo === 'cierre'
        $cierreActual = $lic['fecha_cierre'];
        if ($cierreActual !== null && (string) $cierreActual !== (string) ($s['fecha_referencia'] ?? '')) {
            $cambios[] = $base + [
                'motivo' => 'cambio_fecha',
                'antes' => $s['fecha_referencia'],
                'ahora' => $cierreActual,
                'nueva_referencia' => ['fecha_referencia' => $cierreActual, 'aviso_cierre_enviado' => 0],
            ];
            continue;
        }
        if (!((int) $s['aviso_cierre_enviado']) && $cierreActual !== null) {
            $ts = strtotime((string) $cierreActual);
            $ahora = time();
            if ($ts !== false && $ts > $ahora && ($ts - $ahora) <= $ventanaHoras * 3600) {
                $cambio = $base + [
                    'motivo' => 'proximo',
                    'antes' => null,
                    'ahora' => $cierreActual,
                    'nueva_referencia' => ['aviso_cierre_enviado' => 1],
                ];
                // Alerta FINAL antes del cierre (journey, paso 17): el aviso de cierre próximo lleva la auditoría de
                // inadmisibilidad (estado + causales que bloquean), y la persiste para que el panel la refleje. Nunca
                // rompe el aviso: si la auditoría falla, el cierre se avisa igual.
                try {
                    require_once __DIR__ . '/auditoria_inadmisibilidad.php';
                    $audit = auditarInadmisibilidad((int) $s['account_id'], $lic['codigo']);
                    if ($audit !== null) {
                        guardarAuditoria((int) $s['account_id'], (int) $lic['id'], $audit, ['usuario_id' => $s['usuario_id'] !== null ? (int) $s['usuario_id'] : null]);
                        $cambio['auditoria'] = auditoriaResumenAlerta($audit);
                    }
                } catch (Throwable) {
                    // El aviso de cierre no depende de la auditoría.
                }
                $cambios[] = $cambio;
            }
        }
    }
    return $cambios;
}

/**
 * Marca la referencia de una suscripción tras avisar (para no repetir). $referencia acepta las claves
 * estado_referencia, fecha_referencia y aviso_cierre_enviado. Acota por account_id + numero por seguridad.
 */
function confirmarAlertaWa(int $id, int $accountId, string $numero, array $referencia): bool
{
    $campos = [];
    $params = [];
    foreach (['estado_referencia', 'fecha_referencia', 'aviso_cierre_enviado'] as $c) {
        if (array_key_exists($c, $referencia)) {
            $campos[] = "$c = ?";
            $params[] = $referencia[$c];
        }
    }
    if (!$campos) {
        return false;
    }
    $params[] = $id;
    $params[] = $accountId;
    $params[] = mb_substr($numero, 0, 20);
    $stmt = getDB()->prepare('UPDATE agente_wa_alertas SET ' . implode(', ', $campos) . ' WHERE id = ? AND account_id = ? AND numero = ?');
    $stmt->execute($params);
    return $stmt->rowCount() > 0;
}
