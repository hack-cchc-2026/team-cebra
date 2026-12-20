<?php
/**
 * Galería de diseño: páginas estáticas con datos de ejemplo que usan el panel.css y panel.js reales, para revisar el
 * diseño sin iniciar sesión ni leer la base. Genera storage/galeria/ (fuera de git) con enlaces a los assets, así los
 * cambios de CSS se ven al recargar.
 *
 *   php bin/galeria_diseno.php
 *   php -S 127.0.0.1:8092 -t storage/galeria
 */

require __DIR__ . '/../config/env_loader.php';

/** En la galería las rutas son relativas a la carpeta generada (url() y e() vienen de web.php, que aquí no se carga). */
function url(string $ruta = ''): string
{
    return str_starts_with($ruta, 'assets/') ? substr($ruta, 7) : ltrim($ruta, '/');
}

function e(mixed $valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

require_once __DIR__ . '/../config/vistas.php';
require_once __DIR__ . '/../config/vistas_compra_agil.php';

$salida = dirname(__DIR__) . '/storage/galeria';
if (!is_dir($salida) && !mkdir($salida, 0775, true)) {
    fwrite(STDERR, "No se pudo crear $salida\n");
    exit(1);
}
foreach (['panel.css', 'panel.js', 'favicon.svg', 'licitadorapp-logo.png', 'img'] as $asset) {
    $destino = "$salida/$asset";
    $origen = dirname(__DIR__) . "/public/assets/$asset";
    if (!file_exists($destino) && !@symlink($origen, $destino) && is_file($origen)) {
        copy($origen, $destino);
    }
}

function cabeza(string $titulo): string
{
    return '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="theme-color" content="#002a84">'
        . '<title>' . e($titulo) . ' · Galería Licitador.app</title>' . enlacesFuentes() . '<link rel="stylesheet" href="' . e(versionAsset('panel.css')) . '">'
        . '<script>document.documentElement.classList.add("con-js");try{if(localStorage.getItem("licitapp:riel")==="compacto")document.documentElement.classList.add("riel-compacto")}catch(e){}</script></head>';
}

/** Copia del armazón de shellInicio()/shellFin() con datos de ejemplo. */
function armazon(string $activo, string $contenido, bool $buscador = true): string
{
    $nav = [
        'oportunidades' => ['Oportunidades', 'index.html', 'radar', 12], 'buscar' => ['Buscar', 'buscar-inicio.html', 'lupa', 0],
        'compra_agil' => ['Compra Ágil', 'buscar.html', 'rayo', 10], 'seguimiento' => ['Seguimiento', 'index.html', 'tablero', 0],
        'cuentas' => ['Cuentas objetivo', 'index.html', 'objetivo', 0], 'compradores' => ['Compradores', 'comprador.html', 'edificio', 0],
        'competidores' => ['Competidores', 'tabla.html', 'usuarios', 0], 'vencimientos' => ['Contratos por vencer', 'tabla.html', 'calendario', 0],
        'perfil' => ['Perfil de empresa', 'formulario.html', 'perfil', 0], 'alertas' => ['Alertas', 'formulario.html', 'campana', 0],
        'conexion' => ['Integración con Claude', 'index.html', 'enchufe', 0], 'usuarios' => ['Usuarios', 'index.html', 'usuarios', 0],
    ];
    ob_start(); ?>
<body data-base="">
<a class="saltar" href="#contenido">Saltar al contenido</a>
<header class="barra">
  <div class="barra-izq">
    <button class="abrir-nav btn-icono" type="button" aria-label="Menú principal" aria-controls="navegacion" aria-expanded="true"><?= icono('menu', 24) ?></button>
    <a class="marca" href="index.html" aria-label="Licitador.app, oportunidades"><?= logoLicitador() ?></a>
  </div>
  <?php if ($buscador): ?>
  <form class="busca-global" action="buscar.html" method="get" role="search" aria-label="Buscar en Mercado Público">
    <button class="busca-global-enviar btn-icono" type="submit" aria-label="Buscar"><?= icono('lupa', 22) ?></button>
    <input type="search" name="q" placeholder="Buscar licitaciones en Mercado Público" aria-label="Buscar licitaciones (atajo: tecla /)" autocomplete="off" enterkeyhint="search"
      role="combobox" aria-expanded="false" aria-controls="busca-global-lista" aria-autocomplete="list" data-busqueda-global><kbd aria-hidden="true">/</kbd>
    <div class="busca-global-lista" id="busca-global-lista" role="listbox" aria-label="Sugerencias de búsqueda" hidden></div>
  </form>
  <?php endif; ?>
  <div class="barra-der">
    <?php if ($buscador): ?><a class="btn-icono busca-global-movil" href="buscar-inicio.html" aria-label="Buscar licitaciones"><?= icono('lupa', 24) ?></a><?php endif; ?>
    <a class="btn-icono" href="formulario.html" aria-label="Alertas"><?= icono('campana', 24) ?></a>
    <details class="menu-usuario">
      <summary aria-label="Cuenta de Francisca Pérez"><span class="avatar">FP</span></summary>
      <div class="menu">
        <p class="menu-correo">francisca@ejemplo.test</p>
        <span class="avatar grande">FP</span>
        <p class="menu-saludo">¡Hola, Francisca!</p>
        <p class="menu-espacio">Empresa de ejemplo · Administrador</p>
        <a class="btn menu-cuenta" href="#">Administrar mi cuenta</a>
        <div class="menu-grupo"><a href="formulario.html"><?= icono('campana', 20) ?>Alertas</a><form><button type="button"><?= icono('salir', 20) ?>Cerrar sesión</button></form></div>
      </div>
    </details>
  </div>
</header>
<aside class="riel" id="navegacion" aria-label="Navegación principal">
  <div class="riel-cab">
    <div class="cuenta-nombre" title="Espacio de trabajo: Empresa de ejemplo"><span class="cuenta-icono"><?= icono('edificio', 20) ?></span><span><small>Espacio de trabajo</small><strong>Empresa de ejemplo</strong></span></div>
    <button class="cerrar-nav btn-icono" type="button" aria-label="Cerrar menú"><?= icono('no', 24) ?></button>
  </div>
  <nav aria-label="Secciones">
    <?php foreach ($nav as $clave => [$rotulo, $ruta, $ico, $n]):
        if ($clave === 'compradores'): ?><span class="nav-grupo">Inteligencia de mercado</span><?php endif;
        if ($clave === 'perfil'): ?><span class="nav-grupo">Tu espacio</span><?php endif; ?>
      <a href="<?= e($ruta) ?>" aria-label="<?= e($rotulo) ?>"<?= $clave === $activo ? ' class="activo" aria-current="page"' : '' ?>><?= icono($ico, 22) ?><span><?= e($rotulo) ?></span><?php if ($n): ?><span class="contador"><?= $n ?></span><?php endif; ?></a>
    <?php endforeach; ?>
  </nav>
  <div class="riel-estado" title="Datos al día · 8.412 abiertas">
    <span class="riel-fuente"><?= icono('edificio', 18) ?><span>Mercado Público</span></span>
    <span class="punto">Datos al día</span>
    <small>8.412 abiertas · actualizado hoy 20:45</small>
  </div>
</aside>
<button class="nav-fondo" type="button" aria-label="Cerrar menú" tabindex="-1" hidden></button>
<div class="espacio">
  <main id="contenido" tabindex="-1">
<?= $contenido ?>
  </main>
  <footer class="pie">Galería de diseño con datos de ejemplo. Datos oficiales de la Dirección ChileCompra – Mercado Público. El puntaje mide afinidad con tu perfil, no probabilidad de adjudicación.</footer>
</div>
<div id="toast" role="status" aria-live="polite"></div>
<script src="<?= e(versionAsset('panel.js')) ?>" defer></script>
</body></html>
<?php
    return (string) ob_get_clean();
}

function tarjeta(int $score, string $codigo, string $titulo, string $organismo, string $region, string $cierre, string $monto, array $chips, bool $meSirve = false): string
{
    $servicios = ['coincidencias' => ['nombre' => $chips, 'lineas' => [], 'descripcion' => ['difusión'], 'rubros' => [['codigo' => '82101500', 'nombre' => 'PUBLICIDAD IMPRESA']]]];
    ob_start(); ?>
  <article class="op">
    <div class="op-puntaje"><?= anillo($score) ?><small>Afinidad <?= nivelAfinidad($score) ?></small></div>
    <div class="op-cuerpo">
      <div class="op-identidad"><span><?= e($codigo) ?></span><span class="op-abierta">Abierta</span><span>Licitación L1</span></div>
      <h3><a href="#"><?= e($titulo) ?></a></h3>
      <div class="op-meta"><span><?= icono('edificio', 16) ?><a href="#"><?= e($organismo) ?></a></span><span><?= icono('mapa', 16) ?><?= e($region) ?></span><span><?= icono('calendario', 16) ?>Publicada el 2 oct 2026</span></div>
      <?= chipsCoincidencias($servicios, 4) ?>
      <div class="op-falta"><?= icono('info', 16) ?> Por confirmar: monto estimado</div>
    </div>
    <div class="op-lado">
      <?= pillCierre($cierre) ?>
      <div class="monto"><?= e($monto) ?><small>Monto estimado</small></div>
    </div>
    <div class="op-pie">
      <div class="decision" data-codigo="<?= e($codigo) ?>">
        <button type="button" class="btn chico si" aria-pressed="<?= $meSirve ? 'true' : 'false' ?>"><?= icono('si', 18) ?>Me sirve</button>
        <button type="button" class="btn chico no" aria-pressed="false"><?= icono('no', 18) ?>No aplica</button>
        <label>Estado <select><option>Nueva</option><option>Me interesa</option><option>Preparando oferta</option></select></label>
      </div>
      <div class="op-enlaces"><a class="btn chico texto" href="#">Ver detalle <?= icono('flecha', 18) ?></a><a class="btn chico texto" href="#">Mercado Público <?= icono('externo', 16) ?></a></div>
    </div>
  </article>
<?php
    return (string) ob_get_clean();
}

function heroBusqueda(bool $conConsulta): string
{
    ob_start(); ?>
<form class="hero-busqueda<?= $conConsulta ? ' con-consulta' : '' ?>" id="form-busqueda" action="buscar.html" method="get" role="search" aria-label="Buscar licitaciones">
  <nav class="alcance" aria-label="Qué quieres buscar"><a href="buscar-inicio.html" aria-current="page"><?= icono('lupa', 18) ?>Licitaciones</a><a href="#" title="8 abiertas con «pendones»"><?= icono('rayo', 18) ?>Compras Ágiles<span class="alcance-n">8</span></a></nav>
  <h1>¿Qué quieres venderle al Estado?</h1>
  <p class="hero-sub">Licitaciones abiertas y todo el histórico desde el 1 ene 2024, con la afinidad de cada una con tu perfil.</p>
  <div class="hero-campo">
    <label class="buscador"><?= icono('lupa', 22) ?><span class="sr">Qué buscas</span><input type="search" name="q" value="<?= $conConsulta ? 'pendones' : '' ?>" placeholder="Producto, servicio o palabra clave" autocomplete="off" data-busqueda-principal></label>
    <button class="btn primario" type="submit" aria-label="Buscar"><?= icono('lupa', 20) ?><span class="btn-texto">Buscar</span></button>
  </div>
  <?php if (!$conConsulta): ?>
  <div class="sugerencias" data-recientes="licitaciones" data-pagina="buscar.html"><div class="sugerencias-fila" data-fila-recientes hidden></div>
    <div class="sugerencias-fila"><span class="sugerencias-rotulo">Prueba con lo que vendes:</span><a class="sugerencia" href="buscar.html">marketing</a><a class="sugerencia" href="buscar.html">diseño gráfico</a><a class="sugerencia" href="buscar.html">capacitación</a><a class="sugerencia" href="buscar.html">desarrollo web</a></div></div>
  <?php endif; ?>
  <div class="filtros-barra" role="group" aria-label="Filtros">
    <label class="pastilla<?= $conConsulta ? ' activa' : '' ?>"><span>Región</span><select><option><?= $conConsulta ? 'Metropolitana' : 'Todo Chile' ?></option></select></label>
    <label class="pastilla"><span>Monto</span><select><option>Cualquiera</option></select></label>
    <label class="pastilla"><span>Cierra</span><select><option>Cuando sea</option></select></label>
    <label class="pastilla"><span>Publicada</span><select><option>Cuando sea</option></select></label>
    <label class="pastilla"><span>Organismo</span><input type="search" placeholder="Cualquiera"></label>
  </div>
</form>
<?php
    return (string) ob_get_clean();
}

$paginas = [];

/* ---------------- Oportunidades ---------------- */
ob_start(); ?>
<div class="cabecera hero-marca">
  <div>
    <span class="eyebrow">Tu próxima oportunidad empieza aquí</span>
    <h1>Encuentra dónde crecer<span class="titulo-punto">.</span></h1>
    <p>Licitaciones seleccionadas para Empresa de ejemplo. Menos búsqueda, mejores decisiones.</p>
    <div class="acciones">
      <a class="btn primario" href="buscar-inicio.html"><?= icono('lupa', 20) ?>Explorar licitaciones</a>
      <a class="btn" href="formulario.html"><?= icono('perfil', 20) ?>Ajustar mi perfil</a>
    </div>
  </div>
</div>
<section class="kpis" aria-label="Resumen">
  <a class="kpi" href="#"><span class="kpi-ico verde"><?= icono('pendiente', 21) ?></span><span class="kpi-txt"><small>Por revisar</small><strong>12</strong><span>Esperan tu primera revisión</span></span></a>
  <a class="kpi" href="#"><span class="kpi-ico ambar"><?= icono('reloj', 21) ?></span><span class="kpi-txt"><small>Cierran en 3 días</small><strong>4</strong><span>Prioriza las que cierran pronto</span></span></a>
  <a class="kpi" href="#"><span class="kpi-ico violeta"><?= icono('objetivo', 21) ?></span><span class="kpi-txt"><small>En seguimiento</small><strong>7</strong><span>Tu equipo ya está trabajando</span></span></a>
  <div class="kpi"><span class="kpi-ico agua"><?= icono('nuevo', 21) ?></span><span class="kpi-txt"><small>Recién publicadas</small><strong>23</strong><span>Publicadas desde ayer</span></span></div>
</section>
<details class="guia" open>
  <summary class="guia-cab"><span class="guia-icono"><?= icono('nuevo', 20) ?></span><span class="guia-titulo"><strong>Prepara tu espacio</strong><small>Completa estos pasos para recibir mejores oportunidades.</small></span>
    <div class="barra-avance"><div style="width:40%"></div></div><span class="suave" style="font-size:13px">2 de 5</span><span class="guia-chevron"><?= icono('abajo', 20) ?></span></summary>
  <div class="pasos">
    <a class="paso hecho" href="#"><span class="paso-marca"><?= icono('si', 14) ?></span><strong>Revisa tu perfil</strong><small>Qué vendes, dónde y por cuánto.</small></a>
    <a class="paso hecho" href="#"><span class="paso-marca"><?= icono('si', 14) ?></span><strong>Revisa 10 oportunidades</strong><small>Marca Me sirve o No aplica (10 de 10).</small></a>
    <a class="paso" href="#"><span class="paso-marca"><?= icono('si', 14) ?></span><strong>Activa alertas</strong><small>Correo diario o Google Chat.</small></a>
    <a class="paso" href="#"><span class="paso-marca"><?= icono('si', 14) ?></span><strong>Conecta Claude</strong><small>Pregúntale por tus oportunidades.</small></a>
    <a class="paso" href="#"><span class="paso-marca"><?= icono('si', 14) ?></span><strong>Suma a tu equipo</strong><small>Cada persona con su usuario.</small></a>
  </div>
</details>
<div class="aviso ok" role="status"><?= icono('ok', 20) ?><div>Perfil guardado. Recalculamos tus oportunidades con la versión 8.</div></div>
<section class="resultados">
  <div class="resultados-cab"><div><h2>Seleccionadas para <b>tu empresa</b></h2><p>Revisa la afinidad, compara los plazos y decide cuáles seguir.</p></div><span class="pill">12 resultados</span></div>
  <div class="lista-cab lista-filtros">
    <nav class="pestanas" aria-label="Filtrar por estado">
      <a href="#" class="activa" aria-current="true">Por revisar <span>12</span></a><a href="#">Me sirven <span>9</span></a><a href="#">En seguimiento <span>7</span></a><a href="#">Todas <span>31</span></a><a href="#">No aplican <span>3</span></a>
    </nav>
    <form class="herramientas" onsubmit="return false">
      <label class="buscador"><?= icono('lupa', 20) ?><span class="sr">Buscar</span><input type="search" placeholder="Buscar por nombre u organismo"></label>
      <select aria-label="Afinidad mínima"><option>Tu perfil (50+)</option><option>Alta afinidad (70+)</option></select>
      <select aria-label="Ordenar"><option>Mayor afinidad</option><option>Cierre más próximo</option></select>
      <label class="filtro-plazo"><input type="checkbox"> Cierran en 3 días</label>
      <button class="btn primario" type="submit">Aplicar</button>
    </form>
  </div>
  <div class="resultados-info"><span>1–12 de 12 licitaciones · Mayor afinidad primero</span><a href="#">Limpiar filtros</a></div>
  <div class="lista">
    <?= tarjeta(86, '9993-8-LE26', 'Servicio de diseño y producción de campaña comunicacional de verano 2027', 'Ilustre Municipalidad de Temuco', 'Araucanía', date('Y-m-d 15:00:00', strtotime('+1 day')), '$18 M', ['campaña comunicacional', 'diseño gráfico'], true) ?>
    <?= tarjeta(64, '2013-13-LE26', 'Adquisición de material de difusión y pendones para programa de salud', 'Servicio de Salud Metropolitano Sur', 'Metropolitana', date('Y-m-d 17:00:00', strtotime('+6 days')), '$4,5 M', ['pendones']) ?>
    <?= tarjeta(41, '4410-77-L126', 'Contratación de servicio de capacitación en herramientas digitales', 'Corporación de Fomento de la Producción', 'Valparaíso', date('Y-m-d 12:00:00', strtotime('+2 days')), '$2,7 M', ['capacitación']) ?>
  </div>
  <nav class="paginacion" aria-label="Paginación"><span>Página 1 de 1</span><span class="acciones"><a class="btn chico" href="#"><?= icono('atras', 18) ?>Anterior</a><a class="btn chico" href="#">Siguiente<?= icono('flecha', 18) ?></a></span></nav>
</section>
<?php
$paginas['index.html'] = cabeza('Oportunidades') . armazon('oportunidades', (string) ob_get_clean());

/* ---------------- Buscar: inicio (sin consulta) y resultados ---------------- */
ob_start(); ?>
<?= heroBusqueda(false) ?>
<section class="resultados" aria-labelledby="resultados-titulo">
  <h2 id="resultados-titulo" class="sr">Resultados</h2>
  <nav class="pestanas busqueda-estados" aria-label="Estado"><a href="#" class="activa" aria-current="true">Abiertas <span>8.412</span></a><a href="#">Cerradas <span>463.289</span></a><a href="#">Todas <span>471.701</span></a></nav>
  <div class="resultados-cab2"><p class="resultados-total"><strong>8.412</strong> licitaciones abiertas<span class="tenue"> · página 1 de 421</span></p>
    <label class="pastilla"><span>Ordenar</span><select><option>Cierre más próximo</option></select></label></div>
  <div class="lista"><?= tarjeta(72, '4410-90-LE26', 'Servicio de producción audiovisual para campaña de prevención', 'Ministerio de Salud', 'Metropolitana', date('Y-m-d 13:00:00'), '$12 M', ['producción audiovisual']) ?></div>
</section>
<?php
$paginas['buscar-inicio.html'] = cabeza('Buscar') . armazon('buscar', (string) ob_get_clean(), false);

ob_start(); ?>
<?= heroBusqueda(true) ?>
<section class="resultados" aria-labelledby="resultados-titulo">
  <h2 id="resultados-titulo" class="sr">Resultados</h2>
  <nav class="pestanas busqueda-estados" aria-label="Estado"><a href="#" class="activa" aria-current="true">Abiertas <span>14</span></a><a href="#">Cerradas <span>1.204</span></a><a href="#">Todas <span>1.218</span></a></nav>
  <div class="aviso alerta carga-pendiente"><?= icono('reloj', 20) ?><div><strong>Todavía estamos trayendo licitaciones abiertas.</strong> Hay 8.412 cargadas y faltan 312, que llegan con la carga nocturna (22:00–07:00).<div class="barra-avance"><div style="width:86%"></div></div></div></div>
  <div class="resultados-cab2"><p class="resultados-total"><strong>14</strong> licitaciones abiertas<span class="tenue"> · página 1 de 1</span></p>
    <label class="pastilla"><span>Ordenar</span><select><option>Cierre más próximo</option></select></label></div>
  <div class="filtros-activos" aria-label="Filtros aplicados"><a class="filtro-activo" href="#">«pendones»<?= icono('no', 18) ?></a><a class="filtro-activo" href="#">Región Metropolitana<?= icono('no', 18) ?></a><a class="limpiar-filtros" href="#">Limpiar todo</a></div>
  <p class="resultados-ayuda"><?= icono('info', 18) ?>¿Una te sirve y no apareció en tus oportunidades? Márcala con <strong>Me sirve</strong> y afinamos tu perfil.</p>
  <div class="lista">
    <article class="res">
      <div class="res-cuerpo">
        <div class="op-identidad"><span>2013-13-LE26</span><span class="op-abierta">Abierta</span><span>Licitación LE</span></div>
        <h3><a href="#">Adquisición de <mark>pendones</mark> y material de difusión para programa de salud</a></h3>
        <div class="op-meta"><span><?= icono('edificio', 16) ?><a href="#">Servicio de Salud Metropolitano Sur</a></span><span><?= icono('mapa', 16) ?>Metropolitana</span><span><?= icono('nuevo', 16) ?>Publicada el 2 oct 2026</span></div>
        <p class="res-desc">Se requiere la confección de <mark>pendones</mark> roller, afiches y volantes para la campaña de invierno, incluyendo diseño, impresión y despacho a 12 centros de salud de la red.</p>
      </div>
      <div class="res-lado"><?= pillCierre(date('Y-m-d 15:00:00', strtotime('+1 day'))) ?><div class="monto">$4,5 M<small>Monto estimado</small></div><span class="pill verde">Afinidad 78</span></div>
      <div class="res-pie"><div class="res-cuenta"><a class="pill agua" href="#"><?= icono('radar', 16) ?>En tus oportunidades</a></div>
        <div class="op-enlaces"><a class="btn chico texto" href="#">Ver detalle <?= icono('flecha', 18) ?></a><a class="btn chico texto" href="#"><span class="texto-largo">Mercado Público</span> <?= icono('externo', 16) ?></a></div></div>
    </article>
    <article class="op">
      <div class="op-puntaje"><div class="anillo sin-puntaje" role="img" aria-label="No calza con tu perfil"><strong>–</strong></div><small>Fuera de tu perfil</small></div>
      <div class="op-cuerpo">
        <div class="op-identidad"><span>1106245-179-COT26</span><span class="op-abierta">Abierta</span><a class="pill para-ti" href="#"><?= icono('rayo', 14) ?>Para ti</a></div>
        <h3><a href="#">Servicio de diseño gráfico y maquetación editorial</a></h3>
        <div class="op-meta"><span><?= icono('edificio', 16) ?><a href="#">Universidad de Ejemplo</a></span><span><?= icono('mapa', 16) ?>Biobío</span></div>
      </div>
      <div class="op-lado"><?= pillCierreCa(date('Y-m-d H:i:s', strtotime('+3 hours'))) ?><div class="monto">$850 mil<small>disponible</small></div><?= pillLlamado(1, true) ?><small class="suave">3 cotizaciones recibidas</small></div>
      <div class="op-pie"><div class="decision-ca"><form><button class="btn chico primario" type="button">Cotizar</button></form><form><button class="btn chico" type="button">Descartar</button></form></div>
        <div class="op-enlaces"><a class="btn chico texto" href="#">Ver detalle <?= icono('flecha', 18) ?></a></div></div>
    </article>
  </div>
</section>
<div class="vacio"><span class="vacio-icono"><?= icono('lupa', 28) ?></span><h2>No hay licitaciones cerradas con estos filtros</h2><p>Pero hay 14 en «Abiertas».</p>
  <div class="acciones" style="justify-content:center"><a class="btn primario" href="#"><?= icono('rayo', 18) ?>Ver 8 Compras Ágiles abiertas</a><a class="btn" href="#">Limpiar filtros</a></div></div>
<?php
$paginas['buscar.html'] = cabeza('Resultados') . armazon('buscar', (string) ob_get_clean(), false);

/* ---------------- Formulario ---------------- */
ob_start(); ?>
<div class="cabecera"><div><h1>Perfil y <b>calibración</b></h1><p>Qué vende tu empresa, dónde y por cuánto. Cada cambio recalcula la afinidad de las licitaciones abiertas.</p></div></div>
<div class="aviso"><?= icono('info', 20) ?><div>Solo un administrador puede editar el perfil. Tus cambios se aplican a todo el equipo.</div></div>
<div class="grilla2">
  <form class="panel form" method="post" id="form-perfil" onsubmit="return false">
    <section class="seccion-form">
      <h2>Lo que vendes</h2>
      <div class="campo"><span id="ed-servicios-l">Servicios</span>
        <div class="editor-chips"><span class="chip">marketing digital <button type="button" aria-label="Quitar">×</button></span><span class="chip">diseño gráfico <button type="button" aria-label="Quitar">×</button></span><span class="chip">campaña comunicacional <button type="button" aria-label="Quitar">×</button></span><input type="text" placeholder="Ej.: producción audiovisual" aria-labelledby="ed-servicios-l"></div>
        <small>Escribe y presiona Enter. Suman hasta 40 puntos si aparecen en el título o en lo que piden comprar.</small></div>
      <div class="campo"><span id="ed-excl-l">Exclusiones</span>
        <div class="editor-chips exclusiones"><span class="chip">aseo <button type="button" aria-label="Quitar">×</button></span><input type="text" placeholder="Ej.: obras civiles" aria-labelledby="ed-excl-l"></div></div>
    </section>
    <section class="seccion-form">
      <h2>Dónde y por cuánto</h2>
      <fieldset class="campo"><legend>Regiones que atiendes <small class="ayuda">— ninguna marcada = todo Chile</small></legend>
        <div class="opciones"><label><input type="checkbox" checked><span>Metropolitana</span></label><label><input type="checkbox" checked><span>Valparaíso</span></label><label><input type="checkbox"><span>Biobío</span></label><label><input type="checkbox"><span>Araucanía</span></label><label><input type="checkbox"><span>Los Lagos</span></label></div></fieldset>
      <div class="campos2">
        <label class="campo"><span>Monto mínimo (CLP)</span><input type="text" inputmode="numeric" value="1.000.000"></label>
        <label class="campo"><span>Monto máximo (CLP)</span><input type="text" inputmode="numeric" placeholder="Sin máximo"></label>
      </div>
      <label class="campo"><span>Correo de contacto</span><input type="email" value="correo-no-valido" required><small>Escribe en el campo y sal de él para ver el estado de error.</small></label>
    </section>
    <section class="seccion-form">
      <h2>Alertas</h2>
      <label class="check"><input type="checkbox" role="switch" checked>Enviar resumen diario</label>
      <label class="check"><input type="checkbox" role="switch">Avisar en un espacio de Google Chat</label>
      <label class="check"><input type="checkbox" checked>Nuevas oportunidades sobre el umbral</label>
      <label class="check"><input type="checkbox">Cambios de fecha de cierre, estado o monto en las que sigues</label>
      <div class="campos2">
        <label class="campo"><span>Hora del resumen</span><select><option>08:00</option><option>09:00</option></select></label>
        <label class="campo"><span>Avisar cierre con anticipación</span><select disabled><option>3 días</option></select></label>
      </div>
      <div class="campo"><span id="umbral-l">Puntaje mínimo</span><div class="deslizador"><input type="range" min="20" max="90" step="5" value="50" aria-labelledby="umbral-l"><output>50</output></div>
        <small>Las licitaciones desde este puntaje aparecen en «Por revisar» y generan alertas.</small></div>
    </section>
    <div class="barra-guardar"><span class="suave sin-guardar" style="font-size:14px">Cambios sin guardar</span><button class="btn primario" type="submit">Guardar y recalcular</button></div>
  </form>
  <aside class="pegajoso">
    <section class="panel vista-previa"><div class="panel-cab"><div><h2>Vista previa</h2><p>Licitaciones abiertas que calzarían con este perfil</p></div></div>
      <div><span class="cifra">42</span> <span class="delta sube">+6</span></div>
      <p class="suave" style="font-size:14px;margin-top:4px">sobre tu umbral · 118 coinciden con tus servicios, de 8.412 abiertas</p>
      <ol><li><a href="#">Servicio de diseño y producción de campaña comunicacional</a> <span class="tenue">· 86 pts</span></li><li><a href="#">Adquisición de pendones y material de difusión</a> <span class="tenue">· 78 pts</span></li></ol></section>
    <section class="panel"><h2>Estado</h2>
      <dl class="lista-def" style="margin-top:12px"><dt>Correo</dt><dd><span class="pill verde">Activo</span></dd><dt>Google Chat</dt><dd><span class="pill">Inactivo</span></dd><dt>Revisión</dt><dd><span class="pill punto ambar">Detenida</span></dd></dl>
      <div class="aviso error" style="margin-top:12px"><?= icono('error', 20) ?><div>Google Chat: el webhook respondió 403.</div></div>
      <div class="acciones" style="justify-content:flex-start;margin-top:14px"><button class="btn chico primario"><?= icono('campana', 18) ?>Revisar ahora</button><button class="btn chico">Probar correo</button><button class="btn chico" disabled>Probar Google Chat</button></div></section>
  </aside>
</div>
<?php
$paginas['formulario.html'] = cabeza('Perfil') . armazon('perfil', (string) ob_get_clean());

/* ---------------- Tabla ---------------- */
ob_start(); ?>
<a class="volver" href="index.html"><?= icono('atras', 20) ?>Volver a oportunidades</a>
<div class="cabecera"><div><span class="eyebrow">Inteligencia de mercado</span><h1>Compradores de <b>tu rubro</b></h1><p>Organismos que más compran lo que vendes, con su gasto de los últimos 12 meses y si ya te conocen.</p></div>
  <div class="acciones"><a class="btn" href="#" download><?= icono('descargar', 20) ?>Descargar CSV</a></div></div>
<nav class="pestanas pestanas-cuentas" aria-label="Vistas"><a href="#" class="activa" aria-current="true">Todos <span>48</span></a><a href="#">Cuentas objetivo <span>6</span></a><a href="#">Sin relación <span>31</span></a></nav>
<div class="tabla-env"><table class="tabla-mercado">
  <thead><tr><th>Comprador</th><th>Gasto en tu rubro</th><th class="col-barra">Participación</th><th>Señales</th></tr></thead>
  <tbody>
    <tr><td><a href="#">Ilustre Municipalidad de Temuco</a><small>Araucanía · 14 licitaciones</small></td><td class="numero">$182 M</td><td class="col-barra"><div class="barra-rel"><div class="barra-rel-pista"><span style="width:82%"></span></div><span class="barra-rel-txt">$182 M</span></div></td><td class="senales"><span class="pill nivel n1">N1</span><span class="pill verde">Te adjudicó 2</span></td></tr>
    <tr class="fila-propia"><td><a href="#">Servicio de Salud Metropolitano Sur</a><small>Metropolitana · 9 licitaciones</small></td><td class="numero">$96 M</td><td class="col-barra"><div class="barra-rel"><div class="barra-rel-pista"><span style="width:48%"></span></div><span class="barra-rel-txt">$96 M</span></div></td><td class="senales"><span class="pill ambar">Contrato vence en 40 días</span></td></tr>
    <tr><td><a href="#">Corporación de Fomento de la Producción</a><small>Nacional · 6 licitaciones</small></td><td class="numero">$54 M</td><td class="col-barra"><div class="barra-rel"><div class="barra-rel-pista"><span style="width:27%"></span></div><span class="barra-rel-txt">$54 M</span></div></td><td class="senales"><span class="pill">Sin relación</span></td></tr>
  </tbody></table></div>
<div class="grilla2" style="margin-top:20px">
  <section class="panel"><div class="panel-cab"><div><h2>Compras por mes</h2><p>Monto adjudicado en tu rubro</p></div></div>
    <div class="grafico-barras"><?php foreach ([40, 62, 35, 80, 55, 91, 70, 48, 66, 74, 30, 58] as $i => $v): ?><div class="grafico-col"><span class="grafico-valor">$<?= $v ?> M</span><div class="grafico-barra" style="height:100%"><span style="height:<?= $v ?>%"></span></div><span class="grafico-rotulo"><?= ['E', 'F', 'M', 'A', 'M', 'J', 'J', 'A', 'S', 'O', 'N', 'D'][$i] ?></span></div><?php endforeach; ?></div></section>
  <section class="panel consejo-probidad"><h2><?= icono('info', 20) ?>Antes de contactar</h2><p>Si el organismo tiene una licitación abierta de tu rubro, evita reuniones comerciales hasta que se adjudique: la ley de probidad lo exige.</p></section>
</div>
<?php
$paginas['tabla.html'] = cabeza('Compradores') . armazon('compradores', (string) ob_get_clean());

/* ---------------- Comprador: misma vista que usa el panel, con datos de demostración ---------------- */
require_once __DIR__ . '/../config/vistas_mercado.php';
require_once __DIR__ . '/../config/cuentas.php';
require_once __DIR__ . '/../config/vistas_cuentas.php';
require_once __DIR__ . '/../config/vista_comprador.php';
$compradorDemo = [
    'codigo' => 'DEMO', 'nombre' => 'Universidad de ejemplo', 'tipo' => 'universidad',
    'licitaciones_total' => 1229, 'reclamos' => 8017,
    'rubro' => ['monto' => 4887000000, 'licitaciones' => 23, 'adjudicadas' => 13, 'oferentes' => 3.2, 'desiertas' => 3],
    'unidades' => array_map(static fn ($nombre) => ['unidad_nombre' => $nombre, 'region' => 'Región Metropolitana de Santiago', 'n' => 10],
        ['Facultad de Ciencias', 'Hospital Clínico · Insumos Generales', 'Facultad de Medicina', 'Departamento de Evaluación', 'Unidad de Medicamentos']),
    'por_anio' => [['anio' => 2024, 'n' => 8, 'monto' => 72000000], ['anio' => 2025, 'n' => 6, 'monto' => 3999000000], ['anio' => 2026, 'n' => 9, 'monto' => 816000000]],
    'por_mes' => [1 => 0, 1, 3, 3, 1, 2, 5, 3, 4, 1, 0, 0],
    'proveedores' => [], 'recientes' => [], 'por_vencer' => [], 'abiertas' => [], 'tu_historial' => null,
];
foreach (['Estudio Digital de Marketing', 'Agencia Creativa Sur', 'División Marketing Directo', 'Consultores Culturales', 'Distribuidora Arquimed', 'Servicios Tecnológicos', 'Fidelizador', 'Diseño y Gestión Cultural', 'Stark', 'Producciones del Pacífico'] as $i => $nombre) {
    $compradorDemo['proveedores'][] = ['id' => $i + 1, 'nombre' => $nombre, 'ganadas' => 1, 'ofertas' => 1,
        'monto' => [3973000000, 670000000, 135000000, 47000000, 20000000, 11000000, 10000000, 6000000, 5400000, 5300000][$i]];
}
foreach (['Computador portátil de alto rendimiento', 'Servicios de publicidad digital', 'Servicio especializado de asesoría comunicacional', 'Renovación de licencias de software CRM', 'Asesoría de campaña publicitaria', 'Servicio estratégico y creativo de marketing', 'Servicio de publicidad digital', 'Software de gestión clínica', 'Servicio de edición integral y diagramación', 'Servicio de impresión de folletos'] as $i => $nombre) {
    $compradorDemo['recientes'][] = ['codigo_externo' => 'DEMO-' . ($i + 1), 'nombre' => $nombre, 'activa' => false,
        'codigo_estado' => $i % 3 === 0 ? 6 : 8, 'estado' => 'Cerrada', 'monto_adjudicado_clp' => $i % 3 === 0 ? null : 11000000 * ($i + 1),
        'ganador' => $i % 3 === 0 ? null : 'Proveedor de ejemplo', 'numero_oferentes' => $i + 1,
        'fecha_publicacion' => date('Y-m-d', strtotime('-' . ($i + 1) . ' weeks'))];
}
foreach ([-45, 37, 290] as $i => $dias) {
    $compradorDemo['por_vencer'][] = ['fin' => date('Y-m-d', strtotime("$dias days")), 'codigo_externo' => 'DEMO-' . ($i + 1),
        'nombre' => ['Asesoría estratégica y creativa', 'Servicio de impresión de folletos', 'Suministro de insumos clínicos'][$i],
        'monto_adjudicado_clp' => [800000000, 135000000, 20000000][$i], 'duracion_meses' => 24, 'ganador' => 'Proveedor de ejemplo'];
}
$silencioDemo = [['abierta' => false, 'fecha_cierre' => date('Y-m-d', strtotime('-2 weeks')), 'codigo_externo' => 'DEMO-1', 'nombre' => 'Servicios de publicidad digital']];
ob_start();
echo '<p class="aviso">Vista de diseño · Datos de demostración. Las acciones del SaaS se prueban en el panel con sesión.</p>';
vistaComprador($compradorDemo, ['activa' => true, 'nivel' => 1], null, $silencioDemo, []);
$paginas['comprador.html'] = cabeza('Perfil del comprador') . armazon('compradores', (string) ob_get_clean());

foreach ($paginas as $archivo => $html) {
    file_put_contents("$salida/$archivo", $html);
}
echo 'Galería generada en ' . $salida . ' (' . count($paginas) . " páginas)\n";
