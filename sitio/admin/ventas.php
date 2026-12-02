<?php
declare(strict_types=1);

/**
 * DASHBOARD DE VENTAS
 * Superadmin y Administrador ven todo; el Vendedor ve solo lo suyo (sus ventas y comisiones).
 * Filtros por periodo, fechas, cupón y vendedor. Se descarga en PDF (imprimir → Guardar como PDF) o en Excel (CSV).
 */

require __DIR__ . '/../app/panel.php';
require_once __DIR__ . '/../app/marketing.php';
require_once __DIR__ . '/../app/cortes.php';
$u = requerir(['superadmin', 'admin', 'vendedor']);
$esVendedor = $u['rol'] === 'vendedor';

// ---------- Filtros
$PRESETS = ['semana' => 'Esta semana', 'semana_pasada' => 'Semana pasada', 'mes' => 'Este mes', 'mes_pasado' => 'Mes pasado',
    '30' => 'Últimos 30 días', 'anio' => 'Este año', 'todo' => 'Todo'];
$fechaOk = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
$desde = $fechaOk($_GET['desde'] ?? '');
$hasta = $fechaOk($_GET['hasta'] ?? '');
$periodo = (string) ($_GET['periodo'] ?? '');
if ($desde || $hasta) {
    $periodo = 'rango';
    $desde = $desde ?: '2000-01-01';
    $hasta = $hasta ?: date('Y-m-d');
    if ($desde > $hasta) [$desde, $hasta] = [$hasta, $desde];
} else {
    if (!isset($PRESETS[$periodo])) $periodo = 'mes';
    [$desde, $hasta] = $periodo === 'semana_pasada'
        ? [date('Y-m-d', strtotime('monday last week')), date('Y-m-d', strtotime('sunday last week'))]
        : rango($periodo);
}
$fCupon = (string) ($_GET['cupon'] ?? '');
$fVendedor = $esVendedor ? $u['id'] : (string) ($_GET['vendedor'] ?? '');

$cupones = catalogo('cupones');
$nombreCupon = array_column($cupones, 'titulo', 'id');
$usuarios = coleccion('usuarios');
$vendedores = array_values(array_filter($usuarios, fn($x) => $x['rol'] === 'vendedor'));
$nombres = array_column($usuarios, 'nombre', 'id');
$codigos = array_column($usuarios, 'codigo', 'id');

/** Aplica cupón y vendedor (el periodo se aplica aparte). */
$pasa = function (array $c) use ($fCupon, $fVendedor): bool {
    if ($fCupon !== '' && ($c['cupon_id'] ?? '') !== $fCupon) return false;
    if ($fVendedor === '-' && !empty($c['vendedor_id'])) return false;
    if ($fVendedor !== '' && $fVendedor !== '-' && ($c['vendedor_id'] ?? '') !== $fVendedor) return false;
    return true;
};
$canjes = array_values(array_filter(coleccion('canjes'), $pasa));
$ventas = ventas_en($desde, $hasta, null, $canjes);
usort($ventas, fn($a, $b) => strcmp((string) ($b['validado_en'] ?? $b['creado']), (string) ($a['validado_en'] ?? $a['creado'])));
$tot = totales($ventas);
$registrados = array_values(array_filter($canjes, function ($c) use ($desde, $hasta) {
    $d = substr((string) $c['creado'], 0, 10);
    return $d >= $desde && $d <= $hasta;
}));

// Periodo anterior del mismo largo, para comparar
$finReal = min($hasta, date('Y-m-d'));
$dias = max(1, (int) round((strtotime($finReal) - strtotime($desde)) / 86400) + 1);
$antHasta = date('Y-m-d', strtotime($desde . ' -1 day'));
$antDesde = date('Y-m-d', strtotime($desde . " -$dias days"));
$totAnt = $desde > '2000-01-01' ? totales(ventas_en($antDesde, $antHasta, null, $canjes)) : null;
$cambio = function (float $ahora, ?float $antes): string {
    if ($antes === null) return '';
    if ($antes == 0) return $ahora > 0 ? '<small class="sube">nuevo vs. periodo anterior</small>' : '';
    $p = round(($ahora - $antes) * 100 / $antes);
    return '<small class="' . ($p >= 0 ? 'sube' : 'baja') . '">' . ($p >= 0 ? '▲ ' : '▼ ') . abs($p) . '% vs. periodo anterior</small>';
};

// ---------- Descargar CSV (detalle de ventas)
if (isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="ventas-' . $desde . '-a-' . $hasta . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Validado', 'Código', 'Cupón', 'Opción', 'Precio MXN', 'Personas', 'Venta MXN', 'Comisión %', 'Comisión MXN', 'Vendedor', 'Código vendedor', 'Cliente', 'País', 'Estado', 'Fecha de uso']);
    foreach ($ventas as $c) {
        $vc = venta_y_comision($c);
        fputcsv($out, [substr((string) ($c['validado_en'] ?? ''), 0, 16), $c['codigo'], $c['cupon'], $c['opcion'], $c['precio'], $c['personas'], $vc['venta'],
            !empty($c['vendedor_id']) ? ($c['comision_pct'] ?? porcentaje_comision((string) $c['cupon_id'])) : '', $vc['comision'] ?: '',
            $nombres[$c['vendedor_id'] ?? ''] ?? '', $c['vendedor_codigo'] ?? '', $c['nombre'], $c['pais'] ?? '', $c['estado'] ?? '', $c['fecha']]);
    }
    exit;
}

// ---------- Series para gráficas
$diasRango = (strtotime($finReal) - strtotime($desde)) / 86400 + 1;
if ($periodo === 'todo' && $ventas) {
    $primero = min(array_map('dia_venta', $ventas));
    $diasRango = (strtotime($finReal) - strtotime($primero)) / 86400 + 1;
}
$agrupar = $diasRango <= 62 ? 'dia' : ($diasRango <= 371 ? 'semana' : 'mes');
$inicioSerie = $periodo === 'todo' && $ventas ? min(array_map('dia_venta', $ventas)) : $desde;
$serie = [];
$llave = fn(string $d) => match ($agrupar) {
    'dia' => $d,
    'semana' => date('Y-m-d', strtotime('monday this week', strtotime($d))),
    default => substr($d, 0, 7) . '-01',
};
for ($t = strtotime($llave($inicioSerie)); $t <= strtotime($finReal); $t = strtotime(match ($agrupar) { 'dia' => '+1 day', 'semana' => '+1 week', default => '+1 month' }, $t)) {
    $serie[date('Y-m-d', $t)] = 0;
}
foreach ($ventas as $c) {
    $k = $llave(dia_venta($c));
    if (isset($serie[$k])) $serie[$k] += venta_y_comision($c)['venta'];
}
$etiquetaSerie = fn(string $k) => match ($agrupar) {
    'dia' => date('d/m', strtotime($k)),
    'semana' => 'Sem. ' . date('d/m', strtotime($k)),
    default => ucfirst(nombre_periodo('mes', substr($k, 0, 7))),
};

$porCupon = agrupar($ventas, fn($c) => (string) $c['cupon_id']);
foreach ($ventas as $c) {
    $k = (string) $c['cupon_id'];
    $porCupon[$k]['personas'] = ($porCupon[$k]['personas'] ?? 0) + (int) $c['personas'];
    $porCupon[$k]['nombre'] ??= $nombreCupon[$k] ?? $c['cupon'];
}
$porVendedor = agrupar($ventas, fn($c) => empty($c['vendedor_id']) ? '-' : $c['vendedor_id']);
$nombreDia = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];
$porDiaSemana = array_fill(0, 7, 0);
foreach ($ventas as $c) $porDiaSemana[(int) date('N', strtotime(dia_venta($c))) - 1] += venta_y_comision($c)['venta'];
$porOrigen = [];
foreach ($registrados as $c) {
    $k = trim((string) ($c['pais'] ?? '')) ?: 'Sin dato';
    if (in_array(mb_strtolower($k), ['méxico', 'mexico'], true) && !empty($c['estado'])) $k = 'México · ' . $c['estado'];
    $porOrigen[$k] = ($porOrigen[$k] ?? 0) + 1;
}
arsort($porOrigen);
if (count($porOrigen) > 8) {
    $resto = array_sum(array_slice($porOrigen, 7));
    $porOrigen = array_slice($porOrigen, 0, 7, true) + ['Otros' => $resto];
}
$porEstatus = array_fill_keys(array_keys(ESTATUS), 0);
foreach ($registrados as $c) $porEstatus[$c['estatus']] = ($porEstatus[$c['estatus']] ?? 0) + 1;
$tasa = $registrados ? round($porEstatus['usado'] * 100 / count($registrados)) : 0;

// Embudo: visitas → abrieron cupón → empezaron formulario → obtuvieron cupón → validado → reseña
$embudo = embudo($desde, min($hasta, date('Y-m-d')), $canjes, $fCupon,
    $fVendedor !== '' && $fVendedor !== '-' ? (string) ($codigos[$fVendedor] ?? '') : '', $fVendedor === '-');
$htmlEmbudo = function () use ($embudo): string {
    $primero = max(1, ...array_map(fn($x) => (int) $x[1], array_values($embudo)));
    $h = '<div class="embudo">';
    $ant = null;
    foreach ($embudo as [$nombre, $n]) {
        // Si un paso tiene más que el anterior es porque las visitas se empezaron a medir después (no es una conversión real)
        $conv = $ant !== null && $ant > 0 && $n <= $ant ? round($n * 100 / $ant) . '% del paso anterior' : ($ant !== null && $n > $ant ? 'visitas aún sin medir completas' : '');
        $h .= '<div class="embudo__paso"><span class="embudo__et">' . e($nombre) . '</span><span class="embudo__pista"><i style="width:' . ($n > 0 ? max(1, min(100, round($n * 100 / $primero))) : 0) . '%"></i></span>'
            . '<span class="embudo__val"><b>' . number_format($n) . '</b>' . ($conv ? ' <small>' . $conv . '</small>' : '') . '</span></div>';
        $ant = $n;
    }
    return $h . '</div>';
};
$resenas = array_filter(coleccion('resenas'), function ($r) use ($desde, $hasta, $fCupon, $fVendedor) {
    $d = substr((string) $r['creado'], 0, 10);
    if ($d < $desde || $d > $hasta) return false;
    if ($fCupon !== '' && $r['cupon_id'] !== $fCupon) return false;
    if ($fVendedor === '-' && !empty($r['vendedor_id'])) return false;
    if ($fVendedor !== '' && $fVendedor !== '-' && ($r['vendedor_id'] ?? '') !== $fVendedor) return false;
    return true;
});
$promResenas = $resenas ? array_sum(array_column($resenas, 'estrellas')) / count($resenas) : null;

/** Barras horizontales: [etiqueta, valor, texto] */
function barras_h(array $filas): string
{
    if (!$filas) return '<p class="vacio">Sin datos en este periodo.</p>';
    $max = max(1, ...array_map(fn($f) => $f[1], $filas));
    $h = '<div class="barras">';
    foreach ($filas as [$etiqueta, $valor, $texto]) {
        $h .= '<div class="barras__fila" title="' . e($etiqueta . ': ' . $texto) . '"><span class="barras__et">' . e($etiqueta) . '</span>'
            . '<span class="barras__pista"><i style="width:' . ($valor > 0 ? max(1, round($valor * 100 / $max)) : 0) . '%"></i></span>'
            . '<span class="barras__val">' . e($texto) . '</span></div>';
    }
    return $h . '</div>';
}

function grafica_columnas(array $serie, callable $etiqueta, callable $formato): string
{
    $max = max(1, ...array_values($serie ?: [0]));
    $h = '<div class="grafica" role="img"><span class="grafica__max">' . e($formato($max)) . '</span>';
    foreach ($serie as $k => $v) {
        $h .= '<div class="grafica__col" tabindex="0" data-tip="' . e($etiqueta($k) . ' · ' . $formato($v)) . '"><i style="height:' . ($v ? max(2, round($v * 100 / $max)) : 0) . '%"></i></div>';
    }
    $ks = array_keys($serie);
    return $h . '</div><div class="grafica__eje"><span>' . e($etiqueta((string) reset($ks))) . '</span><span>' . e($etiqueta((string) end($ks))) . '</span></div>';
}

$textoPeriodo = $periodo === 'todo' ? 'Todo el historial' : 'Del ' . fecha_corta($desde) . ' al ' . fecha_corta($hasta);
function fecha_corta(string $d): string
{
    $m = ['', 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    return (int) substr($d, 8, 2) . ' ' . $m[(int) substr($d, 5, 2)] . ' ' . substr($d, 0, 4);
}
$textoFiltros = array_filter([
    $fCupon !== '' ? 'Cupón: ' . ($nombreCupon[$fCupon] ?? $fCupon) : '',
    !$esVendedor && $fVendedor === '-' ? 'Solo ventas directas (sin vendedor)' : '',
    !$esVendedor && $fVendedor !== '' && $fVendedor !== '-' ? 'Vendedor: ' . ($nombres[$fVendedor] ?? '¿?') . ' · ' . ($codigos[$fVendedor] ?? '') : '',
]);
$filtrosQs = array_filter(['periodo' => $periodo === 'rango' ? '' : $periodo, 'desde' => $periodo === 'rango' ? $desde : '', 'hasta' => $periodo === 'rango' ? $hasta : '',
    'cupon' => $fCupon, 'vendedor' => $esVendedor ? '' : $fVendedor]);
$nombreArchivo = 'Reporte-ventas-' . ($esVendedor ? preg_replace('/\W/', '', (string) $u['codigo']) . '-' : '') . $desde . '-a-' . $hasta;
if ($periodo === 'todo') $nombreArchivo = 'Reporte-ventas-historico-' . date('Y-m-d');

// ================================================================ RESUMEN DE UNA PÁGINA (para dirección)
if (isset($_GET['resumen'])) {
    $conc = $esVendedor ? null : conciliacion();
    $negocio = (string) (config()['nombre_negocio'] ?? 'Isla Mujeres Pass');
    $top = fn(array $g, int $n) => array_slice($g, 0, $n, true);
    $kpi = fn(string $valor, string $et, string $extra = '') => '<div><b>' . $valor . '</b>' . e($et) . ($extra ? ' ' . $extra : '') . '</div>';
    ?><!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?= e('Resumen-' . $nombreArchivo) ?></title><meta name="robots" content="noindex">
    <link rel="stylesheet" href="admin.css?v=8"></head>
    <body class="resumen">
    <div class="resumen__barra no-imprimir"><a class="btn btn--claro btn--chico" href="ventas.php?<?= e(http_build_query($filtrosQs)) ?>">← Volver</a>
      <button class="btn btn--turquesa btn--chico" onclick="window.print()">⬇ Guardar PDF</button>
      <span class="nota">En la ventana elige «Guardar como PDF».</span></div>
    <main class="hoja">
      <header class="hoja__cab"><div><b>🐢 <?= e($negocio) ?></b><h1><?= $esVendedor ? 'Resumen de ventas · ' . e($u['nombre']) : 'Resumen ejecutivo de ventas' ?></h1></div>
        <div class="hoja__per"><b><?= e($textoPeriodo) ?></b><?= $textoFiltros ? '<br>' . e(implode(' · ', $textoFiltros)) : '' ?><br><small>Generado <?= date('d/m/Y H:i') ?></small></div></header>
      <section class="kpis kpis--hoja">
        <?= $kpi(dinero((float) $tot['venta']), 'Ventas validadas', $cambio((float) $tot['venta'], $totAnt ? (float) $totAnt['venta'] : null)) ?>
        <?= $kpi((string) $tot['n'], 'Cupones validados', $cambio((float) $tot['n'], $totAnt ? (float) $totAnt['n'] : null)) ?>
        <?= $kpi(dinero($tot['comision']), $esVendedor ? 'Tu comisión' : 'Comisiones a vendedores') ?>
        <?= $kpi(dinero($tot['ticket']), 'Venta promedio') ?>
        <?= $kpi((string) count($registrados), 'Clientes registrados', '<small>' . $tasa . '% validados</small>') ?>
        <?= $kpi($promResenas === null ? '—' : number_format($promResenas, 1) . ' ⭐', 'Reseñas', '<small>' . count($resenas) . ' recibidas</small>') ?>
      </section>
      <div class="hoja__dos">
        <div><h2>Ventas por <?= ['dia' => 'día', 'semana' => 'semana', 'mes' => 'mes'][$agrupar] ?></h2>
          <?= array_sum($serie) ? grafica_columnas($serie, $etiquetaSerie, fn($v) => dinero((float) $v)) : '<p class="vacio">Sin ventas.</p>' ?></div>
        <div><h2>Embudo</h2><?= $htmlEmbudo() ?></div>
      </div>
      <div class="hoja__dos">
        <div><h2>Top cupones</h2><?= barras_h(array_map(fn($g) => [$g['nombre'], $g['venta'], dinero((float) $g['venta']) . ' · ' . $g['n']], array_values($top($porCupon, 5)))) ?></div>
        <?php if (!$esVendedor): ?>
        <div><h2>Top vendedores</h2><?= barras_h(array_map(fn($k, $g) => [$k === '-' ? 'Venta directa' : ($nombres[$k] ?? '¿?'), $g['venta'], dinero((float) $g['venta']) . ' · ' . $g['n']], array_keys($top($porVendedor, 5)), array_values($top($porVendedor, 5)))) ?></div>
        <?php else: ?>
        <div><h2>Estatus de tus clientes</h2><?= barras_h(array_map(fn($k, $n) => [ESTATUS[$k], $n, (string) $n], array_keys($porEstatus), array_values($porEstatus))) ?></div>
        <?php endif; ?>
      </div>
      <?php if ($conc): ?>
      <h2>Conciliación (al día de hoy)</h2>
      <section class="kpis kpis--hoja">
        <?= $kpi(dinero((float) $conc['sin_corte']['venta']), 'Ventas sin corte', '<small>' . $conc['sin_corte']['n'] . ' cupones</small>') ?>
        <?= $kpi(dinero($conc['por_cobrar']), 'Por cobrar a negocios') ?>
        <?= $kpi(dinero($conc['por_pagar']), 'Por pagar a vendedores') ?>
        <?= $kpi((string) count($conc['diferencias']), 'Diferencias por revisar') ?>
      </section>
      <?php endif; ?>
      <p class="hoja__pie">Una venta cuenta cuando el cupón queda Validado. Periodo anterior para comparar: mismo número de días justo antes. Reporte completo en el panel → Ventas.</p>
    </main>
    <script>window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 300); });</script>
    </body></html><?php
    exit;
}

pagina_inicio($esVendedor ? 'Mis ventas y comisiones' : 'Dashboard de ventas', $u);
?>
<div class="solo-impresion encabezado-pdf">
  <div><b>🐢 <?= e((string) (config()['nombre_negocio'] ?? 'Isla Mujeres Pass')) ?></b> · <?= $esVendedor ? 'Reporte de ventas y comisiones de ' . e($u['nombre']) . ' (' . e((string) $u['codigo']) . ')' : 'Reporte de ventas' ?></div>
  <div><?= e($textoPeriodo) ?><?= $textoFiltros ? ' · ' . e(implode(' · ', $textoFiltros)) : '' ?></div>
  <small>Generado el <?= date('d/m/Y H:i') ?> por <?= e($u['nombre']) ?>. Una venta cuenta cuando el cupón queda Validado.</small>
</div>

<nav class="periodos no-imprimir" aria-label="Periodo">
  <?php foreach ($PRESETS as $k => $v): ?><a href="?<?= e(http_build_query(array_filter(['periodo' => $k, 'cupon' => $fCupon, 'vendedor' => $esVendedor ? '' : $fVendedor]))) ?>" class="<?= $k === $periodo ? 'activo' : '' ?>"><?= $v ?></a><?php endforeach; ?>
</nav>
<form class="buscar no-imprimir" method="get">
  <input type="date" name="desde" value="<?= e($periodo === 'rango' ? $desde : '') ?>" title="Desde" aria-label="Desde">
  <input type="date" name="hasta" value="<?= e($periodo === 'rango' ? $hasta : '') ?>" title="Hasta" aria-label="Hasta">
  <?php if ($periodo !== 'rango'): ?><input type="hidden" name="periodo" value="<?= e($periodo) ?>"><?php endif; ?>
  <select name="cupon" aria-label="Cupón"><option value="">Todos los cupones</option>
    <?php foreach ($cupones as $c): ?><option value="<?= e($c['id']) ?>" <?= $fCupon === $c['id'] ? 'selected' : '' ?>><?= e($c['titulo']) ?></option><?php endforeach; ?>
  </select>
  <?php if (!$esVendedor): ?>
  <select name="vendedor" aria-label="Vendedor"><option value="">Todos los vendedores</option><option value="-" <?= $fVendedor === '-' ? 'selected' : '' ?>>Venta directa (sin vendedor)</option>
    <?php foreach ($vendedores as $v): ?><option value="<?= e($v['id']) ?>" <?= $fVendedor === $v['id'] ? 'selected' : '' ?>><?= e($v['nombre'] . ' · ' . $v['codigo']) ?></option><?php endforeach; ?>
  </select>
  <?php endif; ?>
  <button class="btn">Aplicar</button>
  <?php if ($filtrosQs !== ['periodo' => 'mes']): ?><a class="btn btn--claro" href="ventas.php">Limpiar</a><?php endif; ?>
</form>
<p class="acciones no-imprimir">
  <a class="btn btn--turquesa" href="?<?= e(http_build_query($filtrosQs + ['resumen' => 1])) ?>" target="_blank" rel="noopener">⬇ Descargar resumen (1 página)</a>
  <button type="button" class="btn btn--claro" onclick="descargarPdf()">⬇ Descargar reporte completo (PDF)</button>
  <a class="btn btn--claro" href="?<?= e(http_build_query($filtrosQs + ['csv' => 1])) ?>">⬇ Excel (CSV)</a>
  <span class="nota" style="margin:0">Mostrando: <b><?= e($textoPeriodo) ?></b><?= $textoFiltros ? ' · ' . e(implode(' · ', $textoFiltros)) : '' ?></span>
</p>

<section class="kpis">
  <div><b><?= dinero($tot['venta']) ?></b>Ventas validadas <?= $cambio((float) $tot['venta'], $totAnt ? (float) $totAnt['venta'] : null) ?></div>
  <div><b><?= $tot['n'] ?></b>Cupones validados <?= $cambio((float) $tot['n'], $totAnt ? (float) $totAnt['n'] : null) ?></div>
  <div class="kpi--verde"><b><?= dinero($tot['comision']) ?></b><?= $esVendedor ? 'Tu comisión' : 'Comisiones a vendedores' ?></div>
  <?php if (!$esVendedor): ?><div><b><?= dinero($tot['venta'] - $tot['comision']) ?></b>Venta después de comisiones</div><?php endif; ?>
  <div><b><?= dinero($tot['ticket']) ?></b>Venta promedio por cupón</div>
  <div><b><?= $tot['personas'] ?></b>Personas atendidas</div>
  <div><b><?= count($registrados) ?></b><?= $esVendedor ? 'Clientes con tu código' : 'Clientes registrados' ?> <small>(<?= $tasa ?>% ya validados)</small></div>
</section>

<div class="caja evitar-corte">
  <h2>Ventas validadas por <?= ['dia' => 'día', 'semana' => 'semana', 'mes' => 'mes'][$agrupar] ?></h2>
  <?= array_sum($serie) ? grafica_columnas($serie, $etiquetaSerie, fn($v) => dinero((float) $v)) : '<p class="vacio">Todavía no hay ventas validadas con estos filtros.</p>' ?>
</div>

<div class="dos">
  <div class="caja evitar-corte">
    <h2>Ventas por cupón</h2>
    <?= barras_h(array_map(fn($g) => [$g['nombre'], $g['venta'], dinero((float) $g['venta']) . ' · ' . $g['n']], array_values($porCupon))) ?>
  </div>
  <?php if (!$esVendedor): ?>
  <div class="caja evitar-corte">
    <h2>Ventas por vendedor</h2>
    <?= barras_h(array_map(fn($k, $g) => [$k === '-' ? 'Venta directa' : ($nombres[$k] ?? '¿?'), $g['venta'], dinero((float) $g['venta']) . ' · ' . $g['n']], array_keys($porVendedor), array_values($porVendedor))) ?>
  </div>
  <?php endif; ?>
  <div class="caja evitar-corte">
    <h2>Estatus de los clientes registrados</h2>
    <?php $nReg = max(1, count($registrados)); ?>
    <?php if (!$registrados): ?><p class="vacio">Nadie se registró en este periodo.</p><?php else: ?>
    <div class="apilada" role="img" aria-label="Estatus de clientes">
      <?php foreach ($porEstatus as $k => $n): if (!$n) continue; ?><i class="seg-<?= e($k) ?>" style="width:<?= $n * 100 / $nReg ?>%" title="<?= e(ESTATUS[$k] . ': ' . $n) ?>"></i><?php endforeach; ?>
    </div>
    <ul class="leyenda"><?php foreach ($porEstatus as $k => $n): ?><li><i class="seg-<?= e($k) ?>"></i><?= e(ESTATUS[$k]) ?> <b><?= $n ?></b> <small>(<?= round($n * 100 / $nReg) ?>%)</small></li><?php endforeach; ?></ul>
    <p class="nota">Pendiente y Confirmado = por validar. Validado = venta.</p>
    <?php endif; ?>
  </div>
  <div class="caja evitar-corte">
    <h2>Embudo de conversión</h2>
    <?= $htmlEmbudo() ?>
    <p class="nota">Visitas y clics se cuentan una vez por visitante desde hoy en adelante.<?= $promResenas !== null ? ' Calificación promedio: <b>' . number_format($promResenas, 1) . ' ⭐</b> (' . count($resenas) . ').' : '' ?></p>
  </div>
  <div class="caja evitar-corte">
    <h2>Ventas por día de la semana</h2>
    <?= array_sum($porDiaSemana) ? barras_h(array_map(fn($i) => [$nombreDia[$i], $porDiaSemana[$i], dinero((float) $porDiaSemana[$i])], range(0, 6))) : '<p class="vacio">Sin ventas en este periodo.</p>' ?>
  </div>
  <div class="caja evitar-corte">
    <h2>De dónde vienen los clientes</h2>
    <?= barras_h(array_map(fn($k, $n) => [$k, $n, $n . ' cliente' . ($n === 1 ? '' : 's')], array_keys($porOrigen), array_values($porOrigen))) ?>
  </div>
</div>

<div class="caja">
  <h2>Resumen por cupón</h2>
  <?php if (!$porCupon): ?><p class="vacio">Sin ventas en este periodo.</p><?php else: ?>
  <div class="tabla-marco"><table class="tabla-simple">
    <thead><tr><th>Cupón</th><th class="num">Validados</th><th class="num">Personas</th><th class="num">Venta</th><th class="num">% del total</th><th class="num"><?= $esVendedor ? 'Tu comisión' : 'Comisión' ?></th></tr></thead>
    <tbody><?php foreach ($porCupon as $g): ?>
      <tr><td><?= e($g['nombre']) ?></td><td class="num"><?= $g['n'] ?></td><td class="num"><?= $g['personas'] ?></td><td class="num"><?= dinero((float) $g['venta']) ?></td>
        <td class="num"><?= round($g['venta'] * 100 / max(1, $tot['venta'])) ?>%</td><td class="num"><?= dinero($g['comision']) ?></td></tr>
    <?php endforeach; ?>
      <tr class="total"><td>Total</td><td class="num"><?= $tot['n'] ?></td><td class="num"><?= $tot['personas'] ?></td><td class="num"><?= dinero((float) $tot['venta']) ?></td><td class="num">100%</td><td class="num"><?= dinero($tot['comision']) ?></td></tr>
    </tbody></table></div>
  <?php endif; ?>
</div>

<?php if (!$esVendedor && $porVendedor): ?>
<div class="caja">
  <h2>Resumen por vendedor</h2>
  <div class="tabla-marco"><table class="tabla-simple">
    <thead><tr><th>Vendedor</th><th class="num">Validados</th><th class="num">Venta</th><th class="num">% del total</th><th class="num">Comisión a pagar</th></tr></thead>
    <tbody><?php foreach ($porVendedor as $k => $g): ?>
      <tr><td><?= $k === '-' ? '<span class="nota">Venta directa</span>' : e($nombres[$k] ?? '¿?') . ' <small class="codigo">' . e((string) ($codigos[$k] ?? '')) . '</small>' ?></td>
        <td class="num"><?= $g['n'] ?></td><td class="num"><?= dinero((float) $g['venta']) ?></td><td class="num"><?= round($g['venta'] * 100 / max(1, $tot['venta'])) ?>%</td><td class="num"><?= $k === '-' ? '—' : dinero($g['comision']) ?></td></tr>
    <?php endforeach; ?></tbody></table></div>
</div>
<?php endif; ?>

<div class="caja">
  <h2><?= $esVendedor ? 'Desglose de tus comisiones' : 'Detalle de ventas' ?> <small class="nota">(<?= count($ventas) ?>)</small></h2>
  <?php if (!$ventas): ?><p class="vacio">Sin ventas validadas en este periodo.</p><?php else: ?>
  <div class="tabla-marco"><table class="tabla-movil tabla-detalle">
    <thead><tr><th>Validado</th><th>Cupón</th><th>Cliente</th><?php if (!$esVendedor): ?><th>Vendedor</th><?php endif; ?><th class="num">Precio</th><th class="num">Pers.</th><th class="num">Venta</th><th class="num">Comisión</th></tr></thead>
    <tbody><?php foreach ($ventas as $c): $vc = venta_y_comision($c); $pct = !empty($c['vendedor_id']) ? (float) ($c['comision_pct'] ?? porcentaje_comision((string) $c['cupon_id'])) : null; ?>
      <tr>
        <td><b><?= e(date('d/m/Y', strtotime(dia_venta($c)))) ?></b> <small class="codigo"><?= e($c['codigo']) ?></small></td>
        <td data-l="Cupón"><span><?= e($c['cupon']) ?><br><small><?= e((string) $c['opcion']) ?></small></span></td>
        <td data-l="Cliente"><?= e($c['nombre']) ?></td>
        <?php if (!$esVendedor): ?><td data-l="Vendedor"><?= !empty($c['vendedor_id']) ? e($nombres[$c['vendedor_id']] ?? '¿?') : '<span class="nota">Directa</span>' ?></td><?php endif; ?>
        <td class="num" data-l="Precio"><?= dinero((float) $c['precio']) ?></td>
        <td class="num" data-l="Personas"><?= (int) $c['personas'] ?></td>
        <td class="num" data-l="Venta"><?= dinero((float) $vc['venta']) ?></td>
        <td class="num" data-l="Comisión"><?= $pct !== null ? dinero($vc['comision']) . ' <small>(' . rtrim(rtrim(number_format($pct, 1), '0'), '.') . '%)</small>' : '—' ?></td>
      </tr>
    <?php endforeach; ?>
      <tr class="total"><td>Total</td><td></td><td></td><?php if (!$esVendedor): ?><td></td><?php endif; ?><td></td><td class="num"><?= $tot['personas'] ?></td><td class="num"><?= dinero((float) $tot['venta']) ?></td><td class="num"><?= dinero($tot['comision']) ?></td></tr>
    </tbody></table></div>
  <?php endif; ?>
</div>
<p class="nota no-imprimir">Para el PDF: en la ventana que se abre elige <b>Guardar como PDF</b> (en iPhone: Compartir → Guardar en Archivos).</p>
<script>
function descargarPdf() {
  var t = document.title;
  document.title = <?= json_encode($nombreArchivo) ?>; // nombre sugerido del PDF
  window.print();
  setTimeout(function () { document.title = t; }, 1000);
}
</script>
<?php
pagina_fin();
