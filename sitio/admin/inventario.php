<?php
declare(strict_types=1);

/**
 * INVENTARIO POR FECHA
 * Cupo opcional por cupón: un cupo diario por defecto y, si se quiere, un cupo distinto para fechas específicas.
 * Vacío = sin límite. Con cupo, la página muestra el contador real al cliente y al vendedor.
 */
require __DIR__ . '/../app/panel.php';
require_once __DIR__ . '/../app/marketing.php';
$u = requerir(['superadmin', 'admin']);

$cupones = catalogo('cupones');
$cuponId = (string) ($_GET['cupon'] ?? ($cupones[0]['id'] ?? ''));
if (!cupon_por_id($cuponId)) $cuponId = $cupones[0]['id'] ?? '';
$DIAS = 60;
$entero = fn($v) => ($v = trim((string) $v)) === '' ? null : max(0, (int) $v);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    revisar_csrf();
    $accion = (string) ($_POST['accion'] ?? '');
    if ($accion === 'guardar') {
        $base = $entero($_POST['cupo_base'] ?? '');
        $unidad = isset(UNIDADES_CUPO[$_POST['unidad'] ?? '']) ? $_POST['unidad'] : 'personas';
        $porDia = [];
        foreach ((array) ($_POST['dia'] ?? []) as $f => $v) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f)) $porDia[$f] = $entero($v);
        }
        // Rango rápido: mismo cupo para varias fechas (y días de la semana)
        $rDesde = (string) ($_POST['r_desde'] ?? '');
        $rHasta = (string) ($_POST['r_hasta'] ?? '');
        $rCupo = $entero($_POST['r_cupo'] ?? '');
        $rDias = array_map('intval', (array) ($_POST['r_dias'] ?? []));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rDesde) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $rHasta) && $rDesde <= $rHasta && isset($_POST['r_cupo']) && trim((string) $_POST['r_cupo']) !== '') {
            for ($t = strtotime($rDesde), $n = 0; $t <= strtotime($rHasta) && $n < 400; $t += 86400, $n++) {
                if (!$rDias || in_array((int) date('N', $t), $rDias, true)) $porDia[date('Y-m-d', $t)] = $rCupo;
            }
        }
        modificar('cupos', function (array &$d) use ($cuponId, $base, $unidad, $porDia) {
            $d = array_values(array_filter($d, fn($x) => !($x['cupon_id'] === $cuponId && ($x['fecha'] === '*' || array_key_exists($x['fecha'], $porDia)))));
            // La regla base siempre se guarda (guarda la unidad aunque no haya cupo diario)
            $d[] = ['cupon_id' => $cuponId, 'fecha' => '*', 'cupo' => $base, 'unidad' => $unidad];
            foreach ($porDia as $f => $c) if ($c !== null) $d[] = ['cupon_id' => $cuponId, 'fecha' => $f, 'cupo' => $c];
            // Si no queda ningún límite, se borra la regla para que el cupón quede "sin límite"
            $tiene = array_filter($d, fn($x) => $x['cupon_id'] === $cuponId && $x['cupo'] !== null);
            if (!$tiene) $d = array_values(array_filter($d, fn($x) => $x['cupon_id'] !== $cuponId));
        });
        flash('ok', 'Inventario guardado.');
    }
    redirigir('inventario.php?cupon=' . urlencode($cuponId));
}

$reglas = reglas_cupo();
$oc = ocupados(coleccion('canjes'), $reglas + [$cuponId => ['*' => ['unidad' => $reglas[$cuponId]['*']['unidad'] ?? 'personas']]]);
$base = $reglas[$cuponId]['*'] ?? ['cupo' => null, 'unidad' => 'personas'];
$umbral = (int) ajustes()['umbral_fomo'];
$nombreDia = ['', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];

pagina_inicio('Inventario por fecha', $u);
?>
<p class="nota">Opcional. Si un cupón no tiene cupo, se puede reservar sin límite. Si le pones cupo, la página le muestra al cliente <b>«¡Últimos lugares!»</b> cuando quedan más de <?= $umbral ?> y <b>«Quedan solo N»</b> cuando quedan <?= $umbral ?> o menos, con datos reales que bajan con cada reserva. Al llegar a 0 ya no deja reservar esa fecha. Cuentan los cupones Pendientes, Confirmados y Validados.</p>

<nav class="periodos" aria-label="Cupón">
  <?php foreach ($cupones as $c): $tiene = isset($reglas[$c['id']]); ?>
    <a href="?cupon=<?= e($c['id']) ?>" class="<?= $c['id'] === $cuponId ? 'activo' : '' ?>"><?= $c['icono'] ?> <?= e($c['titulo']) ?><?= $tiene ? ' ·  🎟' : '' ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($cuponId): ?>
<form method="post" class="caja"><?= campo_csrf() ?><input type="hidden" name="accion" value="guardar">
  <h2>Reglas</h2>
  <div class="form">
    <label>Cupo diario por defecto<input name="cupo_base" type="number" min="0" inputmode="numeric" value="<?= e($base['cupo'] === null ? '' : (string) $base['cupo']) ?>" placeholder="Vacío = sin límite"></label>
    <label>Se cuenta por<select name="unidad"><?php foreach (UNIDADES_CUPO as $k => $v): ?><option value="<?= $k ?>" <?= ($base['unidad'] ?? 'personas') === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
  </div>
  <p class="nota">Personas: cada reserva ocupa tantos lugares como personas (ej. catamarán). Reservas: cada reserva ocupa 1 lugar (ej. carritos de golf).</p>

  <details style="margin:10px 0">
    <summary><b>Poner el mismo cupo a varias fechas</b></summary>
    <div class="form" style="margin-top:10px">
      <label>Desde<input type="date" name="r_desde" min="<?= date('Y-m-d') ?>"></label>
      <label>Hasta<input type="date" name="r_hasta" min="<?= date('Y-m-d') ?>"></label>
      <label>Cupo<input type="number" name="r_cupo" min="0" inputmode="numeric" placeholder="Ej. 20 (0 = cerrado)"></label>
      <div class="ancho"><span class="nota">Solo estos días (si no marcas ninguno, se aplica a todos):</span><br>
        <?php for ($i = 1; $i <= 7; $i++): ?><label style="display:inline-flex;gap:4px;margin-right:10px"><input type="checkbox" name="r_dias[]" value="<?= $i ?>" style="width:auto;min-height:0"><?= $nombreDia[$i] ?></label><?php endfor; ?>
      </div>
    </div>
  </details>

  <h2>Próximos <?= $DIAS ?> días</h2>
  <p class="nota">Escribe un número solo en las fechas que sean distintas al cupo diario (0 = cerrado ese día). Vacío = usa el cupo diario.</p>
  <div class="tabla-marco"><table class="tabla-movil">
    <thead><tr><th>Fecha</th><th>Cupo de ese día</th><th class="num">Reservados</th><th class="num">Quedan</th><th>Lo que ve el cliente</th></tr></thead>
    <tbody>
    <?php for ($i = 0; $i < $DIAS; $i++): $f = date('Y-m-d', strtotime("+$i days")); $cp = cupo_de($reglas, $cuponId, $f); $r = $oc[$cuponId][$f] ?? 0;
      $q = $cp['cupo'] === null ? null : max(0, $cp['cupo'] - $r); $propio = $reglas[$cuponId][$f]['cupo'] ?? null; ?>
      <tr class="<?= $q === 0 ? 'inactivo' : '' ?>">
        <td><b><?= $nombreDia[(int) date('N', strtotime($f))] ?> <?= date('d/m', strtotime($f)) ?></b></td>
        <td data-l="Cupo"><input name="dia[<?= $f ?>]" type="number" min="0" inputmode="numeric" style="max-width:110px" value="<?= e($propio === null ? '' : (string) $propio) ?>" placeholder="<?= e($base['cupo'] === null ? 'sin límite' : (string) $base['cupo']) ?>"></td>
        <td class="num" data-l="Reservados"><?= $r ?></td>
        <td class="num" data-l="Quedan"><?= $q === null ? '—' : $q ?></td>
        <td data-l="Cliente"><small><?= e(texto_fomo($q)) ?></small></td>
      </tr>
    <?php endfor; ?>
    </tbody>
  </table></div>
  <div class="barra-guardar"><button class="btn btn--turquesa">Guardar inventario</button></div>
</form>
<?php endif;
pagina_fin();
