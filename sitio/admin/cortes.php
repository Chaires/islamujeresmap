<?php
declare(strict_types=1);

require __DIR__ . '/../app/panel.php';
require_once __DIR__ . '/../app/cortes.php';
$u = requerir(['superadmin', 'admin', 'vendedor']);
$esVendedor = $u['rol'] === 'vendedor';
$fechaOk = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';

// ================================================================ Acciones (superadmin y admin)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$esVendedor) {
    revisar_csrf();
    $accion = (string) ($_POST['accion'] ?? '');
    $volver = 'cortes.php';
    if ($accion === 'crear') {
        $hasta = $fechaOk($_POST['hasta'] ?? '') ?: date('Y-m-d');
        $c = crear_corte(min($hasta, date('Y-m-d')), $u, mb_substr(trim(strip_tags((string) ($_POST['nota'] ?? ''))), 0, 200));
        if ($c) { flash('ok', 'Corte #' . $c['folio'] . ' creado con ' . $c['totales']['n'] . ' ventas.'); $volver = 'cortes.php?id=' . $c['id']; }
        else flash('error', 'No hay ventas validadas pendientes de corte hasta esa fecha.');
    } elseif ($accion === 'marcar') {
        $id = (string) ($_POST['id'] ?? '');
        $ok = marcar_linea($id, $_POST['tipo'] === 'negocio' ? 'negocio' : 'vendedor', (string) ($_POST['clave'] ?? ''), !empty($_POST['hecho']),
            mb_substr(trim(strip_tags((string) ($_POST['ref'] ?? ''))), 0, 80));
        flash($ok ? 'ok' : 'error', $ok ? 'Guardado.' : 'No se pudo guardar.');
        $volver = 'cortes.php?id=' . urlencode($id);
    } elseif ($accion === 'deshacer' && $u['rol'] === 'superadmin') {
        $ok = deshacer_corte((string) ($_POST['id'] ?? ''));
        flash($ok ? 'ok' : 'error', $ok ? 'Corte deshecho. Sus ventas regresaron a «pendientes de corte».' : 'No se puede deshacer un corte con pagos o cobros marcados.');
    } elseif ($accion === 'acuerdos') {
        $acu = acuerdos();
        $nuevos = [];
        foreach ($acu as $id => $a) {
            $pct = trim((string) ($_POST['pct'][$id] ?? ''));
            $nuevos[] = ['cupon_id' => $id, 'negocio' => mb_substr(trim(strip_tags((string) ($_POST['negocio'][$id] ?? ''))), 0, 80) ?: $a['negocio'],
                'comision_pct' => $pct === '' ? null : max(0, min(100, (float) $pct))];
        }
        modificar('acuerdos', function (array &$d) use ($nuevos) { $d = $nuevos; });
        flash('ok', 'Acuerdos guardados. Aplican a los cortes que hagas desde ahora.');
        $volver = 'cortes.php?ver=acuerdos';
    }
    redirigir($volver);
}

$cortes = coleccion('cortes');
usort($cortes, fn($a, $b) => $b['folio'] <=> $a['folio']);

// ================================================================ Vendedor: sus pagos
if ($esVendedor) {
    $pendiente = totales(ventas_sin_corte(null, array_filter(coleccion('canjes'), fn($c) => ($c['vendedor_id'] ?? '') === $u['id'])));
    $mias = [];
    foreach ($cortes as $c) foreach ($c['vendedores'] as $v) if ($v['vendedor_id'] === $u['id']) $mias[] = ['corte' => $c] + $v;
    $porPagar = array_sum(array_map(fn($x) => empty($x['pagado']) ? $x['comision'] : 0, $mias));
    $pagado = array_sum(array_map(fn($x) => !empty($x['pagado']) ? $x['comision'] : 0, $mias));
    pagina_inicio('Mis pagos de comisión', $u);
    ?>
    <section class="kpis">
      <div class="kpi--verde"><b><?= dinero($pagado) ?></b>Ya te pagamos</div>
      <div><b><?= dinero($porPagar) ?></b>En corte, por pagarte</div>
      <div><b><?= dinero($pendiente['comision']) ?></b>Ganado, aún sin corte <small>(<?= $pendiente['n'] ?> ventas)</small></div>
    </section>
    <p class="nota">Cada corte junta tus ventas validadas hasta una fecha. Cuando te pagamos, aquí aparece como Pagado.</p>
    <?php if (!$mias): ?><p class="vacio">Aún no hay cortes con tus ventas.</p><?php else: ?>
    <div class="tabla-marco"><table class="tabla-movil">
      <thead><tr><th>Corte</th><th>Periodo</th><th class="num">Ventas</th><th class="num">Venta</th><th class="num">Tu comisión</th><th>Estatus</th></tr></thead>
      <tbody><?php foreach ($mias as $x): ?>
        <tr><td><b>#<?= (int) $x['corte']['folio'] ?></b></td><td data-l="Periodo"><?= e(date('d/m/Y', strtotime($x['corte']['desde'])) . ' al ' . date('d/m/Y', strtotime($x['corte']['hasta']))) ?></td>
          <td class="num" data-l="Ventas"><?= $x['n'] ?></td><td class="num" data-l="Venta"><?= dinero((float) $x['venta']) ?></td><td class="num" data-l="Comisión"><b><?= dinero((float) $x['comision']) ?></b></td>
          <td data-l="Estatus"><?= !empty($x['pagado']) ? '<span class="pill pill--confirmado">Pagado ' . e(date('d/m', strtotime((string) $x['pagado_en']))) . '</span>' . ($x['ref'] ? ' <small>' . e($x['ref']) . '</small>' : '') : '<span class="pill pill--pendiente">Por pagar</span>' ?></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
    <?php endif;
    pagina_fin();
    exit;
}

// ================================================================ CSV de un corte
$ver = (string) ($_GET['ver'] ?? '');
$corte = isset($_GET['id']) ? buscar('cortes', 'id', (string) $_GET['id']) : null;
if ($corte && isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="corte-' . $corte['folio'] . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Corte #' . $corte['folio'], 'Del ' . $corte['desde'] . ' al ' . $corte['hasta'], 'Creado ' . substr($corte['creado'], 0, 16) . ' por ' . $corte['creado_por_nombre']]);
    fputcsv($out, []);
    fputcsv($out, ['NEGOCIOS', 'Ventas', 'Venta MXN', 'Nuestra comisión MXN', 'Estatus', 'Fecha', 'Referencia']);
    foreach ($corte['negocios'] as $n) fputcsv($out, [$n['negocio'], $n['n'], $n['venta'], round($n['cobrar'], 2), $n['cobrado'] ? 'Cobrado' : 'Por cobrar', $n['cobrado_en'], $n['ref']]);
    fputcsv($out, []);
    fputcsv($out, ['VENDEDORES', 'Ventas', 'Venta MXN', 'Comisión MXN', 'Estatus', 'Fecha', 'Referencia']);
    foreach ($corte['vendedores'] as $v) fputcsv($out, [$v['nombre'] . ' (' . $v['codigo'] . ')', $v['n'], $v['venta'], round($v['comision'], 2), $v['pagado'] ? 'Pagado' : 'Por pagar', $v['pagado_en'], $v['ref']]);
    fputcsv($out, []);
    fputcsv($out, ['DETALLE', 'Código', 'Cupón', 'Cliente', 'Vendedor', 'Venta MXN', 'Comisión vendedor MXN', 'Estatus actual']);
    $porId = array_column(coleccion('canjes'), null, 'id');
    foreach ($corte['canjes'] as $id) {
        $c = $porId[$id] ?? null;
        if (!$c) { fputcsv($out, ['', $id, '(ya no existe)']); continue; }
        $vc = venta_y_comision(['estatus' => 'usado'] + $c);
        fputcsv($out, [dia_venta($c), $c['codigo'], $c['cupon'], $c['nombre'], $c['vendedor_codigo'] ?? '', $vc['venta'], $vc['comision'], ESTATUS[$c['estatus']] ?? $c['estatus']]);
    }
    exit;
}

$conc = conciliacion();
pagina_inicio($corte ? 'Corte #' . $corte['folio'] : 'Conciliación y cortes', $u);

// ================================================================ Detalle de un corte
if ($corte):
    $t = $corte['totales'];
    $cob = array_sum(array_map(fn($n) => $n['cobrado'] ? $n['cobrar'] : 0, $corte['negocios']));
    $pag = array_sum(array_map(fn($v) => $v['pagado'] ? $v['comision'] : 0, $corte['vendedores']));
    $difs = array_filter($conc['diferencias'], fn($d) => $d['corte']['id'] === $corte['id']);
    $linea = function (string $tipo, array $l, bool $hecho, string $clave) use ($corte) {
        return '<form method="post" class="acc" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">' . campo_csrf()
            . '<input type="hidden" name="accion" value="marcar"><input type="hidden" name="id" value="' . e($corte['id']) . '"><input type="hidden" name="tipo" value="' . $tipo . '">'
            . '<input type="hidden" name="clave" value="' . e($clave) . '"><input type="hidden" name="hecho" value="' . ($hecho ? '' : '1') . '">'
            . ($hecho ? '' : '<input name="ref" placeholder="Referencia (opcional)" style="max-width:170px;min-height:36px;padding:4px 8px;border-radius:8px;border:1px solid var(--borde)" class="no-imprimir">')
            . '<button class="btn btn--chico ' . ($hecho ? 'btn--claro' : 'btn--turquesa') . ' no-imprimir">' . ($hecho ? 'Regresar a pendiente' : ($tipo === 'negocio' ? 'Marcar cobrado' : 'Marcar pagado')) . '</button></form>';
    };
    ?>
    <div class="solo-impresion encabezado-pdf"><b>🐢 <?= e((string) (config()['nombre_negocio'] ?? 'Isla Mujeres Pass')) ?></b> · Corte #<?= (int) $corte['folio'] ?><br>
      Ventas validadas del <?= e(date('d/m/Y', strtotime($corte['desde']))) ?> al <?= e(date('d/m/Y', strtotime($corte['hasta']))) ?> · Hecho el <?= e(date('d/m/Y H:i', strtotime($corte['creado']))) ?> por <?= e($corte['creado_por_nombre']) ?></div>
    <p class="acciones no-imprimir"><a class="btn btn--claro" href="cortes.php">← Todos los cortes</a>
      <button type="button" class="btn btn--turquesa" onclick="document.title='Corte-<?= (int) $corte['folio'] ?>';window.print()">⬇ Descargar PDF</button>
      <a class="btn btn--claro" href="?id=<?= e($corte['id']) ?>&csv=1">⬇ Excel (CSV)</a></p>
    <p class="nota no-imprimir">Ventas validadas del <b><?= e(date('d/m/Y', strtotime($corte['desde']))) ?></b> al <b><?= e(date('d/m/Y', strtotime($corte['hasta']))) ?></b>. Hecho por <?= e($corte['creado_por_nombre']) ?> el <?= e(date('d/m/Y H:i', strtotime($corte['creado']))) ?>.<?= $corte['nota'] ? ' Nota: ' . e($corte['nota']) : '' ?></p>
    <section class="kpis">
      <div><b><?= dinero((float) $t['venta']) ?></b>Venta validada <small>(<?= $t['n'] ?> cupones)</small></div>
      <div class="kpi--verde"><b><?= dinero($t['cobrar']) ?></b>Nuestra comisión a cobrar <small>(cobrado <?= dinero($cob) ?>)</small></div>
      <div><b><?= dinero($t['pagar']) ?></b>Comisiones a vendedores <small>(pagado <?= dinero($pag) ?>)</small></div>
      <div><b><?= dinero($t['cobrar'] - $t['pagar']) ?></b>Utilidad del corte</div>
    </section>
    <?php if ($difs): ?><div class="flash flash--error">⚠ <?= count($difs) ?> venta(s) de este corte cambiaron de estatus después del corte (por ejemplo, se cancelaron). Revisa: <?= e(implode(', ', array_map(fn($d) => ($d['canje']['codigo'] ?? $d['id']) . ' → ' . (ESTATUS[$d['canje']['estatus'] ?? ''] ?? 'borrado'), $difs))) ?>.</div><?php endif; ?>
    <div class="caja">
      <h2>Por negocio: lo que nos pagan</h2>
      <div class="tabla-marco"><table class="tabla-movil">
        <thead><tr><th>Negocio</th><th class="num">Ventas</th><th class="num">Venta</th><th class="num">Nuestra comisión</th><th>Estatus</th><th class="no-imprimir"></th></tr></thead>
        <tbody><?php foreach ($corte['negocios'] as $n): ?>
          <tr><td><b><?= e($n['negocio']) ?></b><?= $n['sin_acuerdo'] ? ' <small class="baja">sin % acordado</small>' : '' ?></td><td class="num" data-l="Ventas"><?= $n['n'] ?></td><td class="num" data-l="Venta"><?= dinero((float) $n['venta']) ?></td>
            <td class="num" data-l="Comisión"><b><?= dinero($n['cobrar']) ?></b></td>
            <td data-l="Estatus"><?= $n['cobrado'] ? '<span class="pill pill--confirmado">Cobrado ' . e(date('d/m', strtotime((string) $n['cobrado_en']))) . '</span>' . ($n['ref'] ? ' <small>' . e($n['ref']) . '</small>' : '') : '<span class="pill pill--pendiente">Por cobrar</span>' ?></td>
            <td class="no-imprimir"><?= $linea('negocio', $n, (bool) $n['cobrado'], $n['clave']) ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
    </div>
    <div class="caja">
      <h2>Por vendedor: lo que les pagamos</h2>
      <?php if (!$corte['vendedores']): ?><p class="vacio">En este corte no hubo ventas con código de vendedor.</p><?php else: ?>
      <div class="tabla-marco"><table class="tabla-movil">
        <thead><tr><th>Vendedor</th><th class="num">Ventas</th><th class="num">Venta</th><th class="num">Comisión</th><th>Estatus</th><th class="no-imprimir"></th></tr></thead>
        <tbody><?php foreach ($corte['vendedores'] as $v): ?>
          <tr><td><b><?= e($v['nombre']) ?></b> <small class="codigo"><?= e($v['codigo']) ?></small></td><td class="num" data-l="Ventas"><?= $v['n'] ?></td><td class="num" data-l="Venta"><?= dinero((float) $v['venta']) ?></td>
            <td class="num" data-l="Comisión"><b><?= dinero($v['comision']) ?></b></td>
            <td data-l="Estatus"><?= $v['pagado'] ? '<span class="pill pill--confirmado">Pagado ' . e(date('d/m', strtotime((string) $v['pagado_en']))) . '</span>' . ($v['ref'] ? ' <small>' . e($v['ref']) . '</small>' : '') : '<span class="pill pill--pendiente">Por pagar</span>' ?></td>
            <td class="no-imprimir"><?= $linea('vendedor', $v, (bool) $v['pagado'], $v['vendedor_id']) ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
      <?php endif; ?>
    </div>
    <?php if ($u['rol'] === 'superadmin' && !corte_tiene_pagos($corte)): ?>
      <form method="post" class="no-imprimir" onsubmit="return confirm('¿Deshacer este corte? Sus ventas regresan a pendientes de corte.')"><?= campo_csrf() ?><input type="hidden" name="accion" value="deshacer"><input type="hidden" name="id" value="<?= e($corte['id']) ?>">
        <button class="btn btn--claro btn--chico">Deshacer corte</button> <small class="nota">Solo mientras no tenga cobros ni pagos marcados.</small></form>
    <?php endif; ?>
<?php
// ================================================================ Acuerdos con negocios
elseif ($ver === 'acuerdos'): ?>
    <p class="acciones"><a class="btn btn--claro" href="cortes.php">← Conciliación</a></p>
    <p class="nota">Cuánto nos paga cada negocio por cada venta validada (porcentaje sobre la venta). Si dos cupones son del mismo negocio, escribe el mismo nombre y se suman juntos en el corte. La comisión de los vendedores se edita en Cupones.</p>
    <form method="post" class="caja"><?= campo_csrf() ?><input type="hidden" name="accion" value="acuerdos">
      <div class="tabla-marco"><table class="tabla-movil">
        <thead><tr><th>Cupón</th><th>Negocio</th><th>Nuestra comisión %</th><th class="num">Comisión vendedor</th></tr></thead>
        <tbody><?php foreach (acuerdos() as $id => $a): $cp = cupon_por_id($id); ?>
          <tr><td><b><?= e($cp['titulo'] ?? $id) ?></b></td>
            <td data-l="Negocio"><input name="negocio[<?= e($id) ?>]" value="<?= e((string) $a['negocio']) ?>" style="min-height:36px"></td>
            <td data-l="Nuestra %"><input name="pct[<?= e($id) ?>]" type="number" min="0" max="100" step="0.5" inputmode="decimal" value="<?= e($a['comision_pct'] === null ? '' : (string) $a['comision_pct']) ?>" placeholder="Sin definir" style="max-width:120px;min-height:36px"></td>
            <td class="num" data-l="Vendedor"><?= e((string) ($cp['comision'] ?? 10)) ?>%</td></tr>
        <?php endforeach; ?></tbody></table></div>
      <div class="barra-guardar"><button class="btn btn--turquesa">Guardar acuerdos</button></div>
    </form>
<?php
// ================================================================ Resumen de conciliación
else:
    $s = $conc['sin_corte']; ?>
    <section class="kpis">
      <div><b><?= dinero((float) $s['venta']) ?></b>Ventas validadas sin corte <small>(<?= $s['n'] ?>)</small></div>
      <div class="kpi--verde"><b><?= dinero($conc['por_cobrar']) ?></b>Por cobrar a negocios <small>(cobrado <?= dinero($conc['cobrado']) ?>)</small></div>
      <div><b><?= dinero($conc['por_pagar']) ?></b>Por pagar a vendedores <small>(pagado <?= dinero($conc['pagado']) ?>)</small></div>
      <div><b><?= count($conc['diferencias']) ?></b>Diferencias por revisar</div>
    </section>
    <?php if ($conc['diferencias']): ?><div class="flash flash--error">⚠ Hay ventas que estaban en un corte y después cambiaron de estatus. Ábrelo para revisarlas: <?= implode(' ', array_map(fn($d) => '<a href="?id=' . e($d['corte']['id']) . '">Corte #' . (int) $d['corte']['folio'] . ' · ' . e($d['canje']['codigo'] ?? $d['id']) . '</a>', $conc['diferencias'])) ?></div><?php endif; ?>
    <div class="dos">
      <form method="post" class="caja"><?= campo_csrf() ?><input type="hidden" name="accion" value="crear">
        <h2>Hacer corte</h2>
        <p class="nota">Junta todas las ventas validadas que aún no están en un corte, hasta la fecha que elijas. Así cada venta se cobra y se paga una sola vez.</p>
        <div class="form"><label>Hasta el día<input type="date" name="hasta" value="<?= date('Y-m-d', strtotime('sunday last week')) ?>" max="<?= date('Y-m-d') ?>"></label>
          <label>Nota (opcional)<input name="nota" maxlength="200" placeholder="Ej. Corte semanal"></label></div>
        <p><button class="btn btn--turquesa">Hacer corte</button></p>
        <p class="nota">Ahora mismo: <?= $s['n'] ?> ventas sin corte · <?= dinero((float) $s['venta']) ?> · comisión a vendedores <?= dinero($s['pagar']) ?> · nuestra comisión <?= dinero($s['cobrar']) ?>.</p>
      </form>
      <div class="caja"><h2>Acuerdos con negocios</h2>
        <?php $sinAcuerdo = array_filter(acuerdos(), fn($a) => $a['comision_pct'] === null || $a['comision_pct'] === ''); ?>
        <p>Define cuánto te paga cada negocio por venta. <?= $sinAcuerdo ? '<b class="baja">' . count($sinAcuerdo) . ' cupón(es) sin porcentaje.</b>' : 'Todos tienen porcentaje.' ?></p>
        <p><a class="btn btn--claro" href="?ver=acuerdos">Editar acuerdos</a></p></div>
    </div>
    <h2 style="font-size:1.1rem">Cortes</h2>
    <?php if (!$cortes): ?><p class="vacio">Aún no hay cortes.</p><?php else: ?>
    <div class="tabla-marco"><table class="tabla-movil">
      <thead><tr><th>Corte</th><th>Periodo</th><th class="num">Ventas</th><th class="num">Venta</th><th class="num">A cobrar</th><th class="num">A pagar</th><th>Estatus</th><th></th></tr></thead>
      <tbody><?php foreach ($cortes as $c):
        $pendCob = count(array_filter($c['negocios'], fn($n) => !$n['cobrado'] && $n['cobrar'] > 0));
        $pendPag = count(array_filter($c['vendedores'], fn($v) => !$v['pagado'] && $v['comision'] > 0)); ?>
        <tr><td><b>#<?= (int) $c['folio'] ?></b><br><small class="nota"><?= e(date('d/m/Y', strtotime($c['creado']))) ?></small></td>
          <td data-l="Periodo"><?= e(date('d/m', strtotime($c['desde'])) . ' al ' . date('d/m/Y', strtotime($c['hasta']))) ?></td>
          <td class="num" data-l="Ventas"><?= $c['totales']['n'] ?></td><td class="num" data-l="Venta"><?= dinero((float) $c['totales']['venta']) ?></td>
          <td class="num" data-l="A cobrar"><?= dinero($c['totales']['cobrar']) ?></td><td class="num" data-l="A pagar"><?= dinero($c['totales']['pagar']) ?></td>
          <td data-l="Estatus"><?= !$pendCob && !$pendPag ? '<span class="pill pill--confirmado">Conciliado</span>' : '<span class="pill pill--pendiente">' . ($pendCob ? $pendCob . ' por cobrar ' : '') . ($pendPag ? $pendPag . ' por pagar' : '') . '</span>' ?></td>
          <td><a class="btn btn--claro btn--chico" href="?id=<?= e($c['id']) ?>">Abrir</a></td></tr>
      <?php endforeach; ?></tbody></table></div>
    <?php endif;
endif;
pagina_fin();
