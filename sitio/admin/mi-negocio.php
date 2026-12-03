<?php
declare(strict_types=1);

/** Panel del Negocio/Cajero: solo sus cupones, sus reservas por validar y sus ventas validadas (sin comisiones). */
require __DIR__ . '/../app/panel.php';
$u = requerir(['negocio']);

$misCupones = cupones_del_negocio($u);
$titulos = array_column(catalogo('cupones'), 'titulo', 'id');
$periodo = isset(PERIODOS[$_GET['periodo'] ?? '']) ? $_GET['periodo'] : 'mes';
[$desde, $hasta] = rango($periodo);

$mios = array_values(array_filter(coleccion('canjes'), fn($c) => in_array((string) $c['cupon_id'], $misCupones, true)));
$ventas = ventas_en($desde, $hasta, null, $mios);
usort($ventas, fn($a, $b) => strcmp((string) ($b['validado_en'] ?? ''), (string) ($a['validado_en'] ?? '')));
$hoy = date('Y-m-d');
$porValidar = array_values(array_filter($mios, fn($c) => in_array($c['estatus'], ['pendiente', 'confirmado'], true) && (string) $c['fecha'] >= $hoy));
usort($porValidar, fn($a, $b) => strcmp((string) $a['fecha'], (string) $b['fecha']));

$venta = 0; $personas = 0;
foreach ($ventas as $c) { $venta += calcular_venta($c); $personas += max(1, (int) $c['personas']); }

// ---------- Descargar CSV (abre en Excel)
if (isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="mis-ventas-' . $desde . '-a-' . $hasta . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Validado en', 'Código', 'Cupón', 'Opción', 'Personas', 'Venta MXN', 'Cliente', 'Fecha de uso', 'Validado por']);
    foreach ($ventas as $c) {
        fputcsv($out, [$c['validado_en'] ?? '', $c['codigo'], $c['cupon'], $c['opcion'], $c['personas'], calcular_venta($c), $c['nombre'], $c['fecha'], $c['validado_por_nombre'] ?? '']);
    }
    exit;
}

pagina_inicio('Mis ventas', $u);
?>
<p class="nota">Cupones de tu negocio: <b><?= e(implode(', ', array_map(fn($id) => (string) ($titulos[$id] ?? $id), $misCupones)) ?: 'ninguno asignado todavía') ?></b>.</p>
<p class="acciones"><a class="btn btn--turquesa" href="escanear.php">📷 Escanear cupón</a></p>

<nav class="periodos" aria-label="Periodo">
  <?php foreach (PERIODOS as $k => $v): ?><a href="?periodo=<?= $k ?>" class="<?= $k === $periodo ? 'activo' : '' ?>"><?= $v ?></a><?php endforeach; ?>
</nav>

<section class="kpis">
  <div><b><?= dinero($venta) ?></b>Ventas validadas</div>
  <div><b><?= count($ventas) ?></b>Cupones validados</div>
  <div><b><?= $personas ?></b>Personas atendidas</div>
  <div class="kpi--verde"><b><?= count($porValidar) ?></b>Reservas por llegar</div>
</section>

<div class="caja">
  <h2>Próximas reservas por validar</h2>
  <?php if (!$porValidar): ?><p class="vacio">No hay reservas pendientes.</p><?php else: ?>
  <div class="tabla-marco"><table class="tabla-movil">
    <thead><tr><th>Fecha</th><th>Cliente</th><th>Cupón</th><th class="num">Personas</th><th>Código</th></tr></thead>
    <tbody><?php foreach (array_slice($porValidar, 0, 50) as $c): ?>
      <tr>
        <td><b><?= e(date('d/m/Y', strtotime((string) $c['fecha']))) ?></b><?= $c['fecha'] === $hoy ? ' <span class="pill">Hoy</span>' : '' ?></td>
        <td data-l="Cliente"><?= e($c['nombre']) ?></td>
        <td data-l="Cupón"><?= e($c['cupon']) ?><br><small><?= e((string) $c['opcion']) ?></small></td>
        <td class="num" data-l="Personas"><?= (int) $c['personas'] ?></td>
        <td class="codigo" data-l="Código"><?= e($c['codigo']) ?></td>
      </tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</div>

<div class="caja">
  <h2>Ventas validadas · <?= e(PERIODOS[$periodo]) ?></h2>
  <?php if (!$ventas): ?><p class="vacio">Todavía no hay ventas validadas en este periodo.</p><?php else: ?>
  <p class="acciones"><a class="btn btn--claro btn--chico" href="?periodo=<?= e($periodo) ?>&csv=1">⬇ Excel (CSV)</a></p>
  <div class="tabla-marco"><table class="tabla-movil">
    <thead><tr><th>Validado</th><th>Cupón</th><th>Cliente</th><th class="num">Personas</th><th class="num">Venta</th><th>Validó</th></tr></thead>
    <tbody><?php foreach ($ventas as $c): ?>
      <tr>
        <td><small><?= e(substr((string) ($c['validado_en'] ?? ''), 0, 16)) ?></small><br><span class="codigo"><?= e($c['codigo']) ?></span></td>
        <td data-l="Cupón"><?= e($c['cupon']) ?><br><small><?= e((string) $c['opcion']) ?></small></td>
        <td data-l="Cliente"><?= e($c['nombre']) ?></td>
        <td class="num" data-l="Personas"><?= (int) $c['personas'] ?></td>
        <td class="num" data-l="Venta"><?= dinero(calcular_venta($c)) ?></td>
        <td data-l="Validó"><small><?= e((string) ($c['validado_por_nombre'] ?? '')) ?></small></td>
      </tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</div>
<?php
pagina_fin();
