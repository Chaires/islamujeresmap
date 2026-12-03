<?php
declare(strict_types=1);

require __DIR__ . '/../app/panel.php';
iniciar_sesion_php();
migrar_sqlite();

$u = usuario_actual();

// ---------- Inicio de sesión
if (!$u) {
    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $_SESSION['intentos'] = ($_SESSION['intentos'] ?? 0) + 1;
        if ($_SESSION['intentos'] > 6) sleep(min(10, $_SESSION['intentos'] - 6));
        $u = intentar_login((string) ($_POST['usuario'] ?? ''), (string) ($_POST['password'] ?? ''));
        if ($u) {
            session_regenerate_id(true);
            $_SESSION['uid'] = $u['id'];
            $_SESSION['intentos'] = 0;
            $volver = basename((string) ($_GET['volver'] ?? ''));
            redirigir(preg_match('/^[a-z]+\.php$/', $volver) ? $volver : './');
        }
        $error = 'Usuario o contraseña incorrectos.';
    }
    $sinUsuarios = !coleccion('usuarios');
    ?><!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Entrar · Panel Isla Mujeres Pass</title><meta name="robots" content="noindex"><link rel="icon" href="../assets/img/icono.png">
    <link rel="manifest" href="manifest.webmanifest"><meta name="theme-color" content="#0bb5b5">
    <link rel="stylesheet" href="admin.css?v=8"></head>
    <body class="login"><form method="post" class="tarjeta">
      <h1>🐢 Panel Isla Mujeres Pass</h1>
      <?php if ($sinUsuarios): ?><p class="nota">Primera vez: entra con el usuario y la contraseña de <code>privado/config.php</code>. Quedarás como Superadmin.</p><?php endif; ?>
      <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
      <label>Usuario o correo<input name="usuario" autocomplete="username" required autofocus></label>
      <label>Contraseña<input name="password" type="password" autocomplete="current-password" required></label>
      <button>Entrar</button>
    </form></body></html><?php
    exit;
}

// ---------- Inicio: tablero según el rol
if ($u['rol'] === 'negocio') redirigir('mi-negocio.php');
require_once __DIR__ . '/../app/reportes.php';
try { reportes_automaticos(); } catch (Throwable $e) { error_log('reportes: ' . $e->getMessage()); }
require_once __DIR__ . '/../app/marketing.php';
try { mensajes_automaticos(); } catch (Throwable $e) { error_log('mensajes: ' . $e->getMessage()); }

$periodo = isset(PERIODOS[$_GET['periodo'] ?? '']) ? $_GET['periodo'] : 'mes';
[$desde, $hasta] = rango($periodo);
$esVendedor = $u['rol'] === 'vendedor';
$todos = coleccion('canjes');
$mios = $esVendedor ? array_values(array_filter($todos, fn($c) => ($c['vendedor_id'] ?? null) === $u['id'])) : $todos;
$ventas = ventas_en($desde, $hasta, null, $mios);
$tot = totales($ventas);
$hoy = date('Y-m-d');
$enPeriodo = array_filter($mios, fn($c) => substr((string) $c['creado'], 0, 10) >= $desde && substr((string) $c['creado'], 0, 10) <= $hasta);
$porValidar = count(array_filter($mios, fn($c) => in_array($c['estatus'], ['pendiente', 'confirmado'], true)));
$paraHoy = count(array_filter($mios, fn($c) => $c['fecha'] === $hoy && in_array($c['estatus'], ['pendiente', 'confirmado'], true)));
$serie = serie_diaria($ventas, $desde, $hasta);
$porCupon = agrupar($ventas, fn($c) => $c['cupon']);
$nombres = nombres_usuarios();

// Vendedor: clientes que reservaron con su código y aún no se validan (se actualiza solo cada 30 s)
$porValidarMios = array_values(array_filter($mios, fn($c) => in_array($c['estatus'], ['pendiente', 'confirmado'], true)));
usort($porValidarMios, fn($a, $b) => strcmp((string) $b['creado'], (string) $a['creado']));
$htmlPorValidar = function () use ($porValidarMios): string {
    if (!$porValidarMios) return '<p class="vacio">Por ahora no tienes clientes por validar. Cuando alguien reserve con tu código aparecerá aquí al momento.</p>';
    $h = '<ul class="por-validar">';
    foreach ($porValidarMios as $c) {
        $nuevo = strtotime((string) $c['creado']) > time() - 86400;
        $h .= '<li><span><b>' . e($c['nombre']) . '</b>' . ($nuevo ? '<span class="nuevo">NUEVO</span>' : '') . '<br><small>' . e($c['cupon']) . ' · ' . (int) $c['personas'] . ' pers. · usa el '
            . e(date('d/m', strtotime((string) $c['fecha']))) . ' · reservó ' . e(date('d/m H:i', strtotime((string) $c['creado']))) . '</small></span>'
            . '<span style="text-align:right"><span class="pill pill--' . e($c['estatus']) . '">' . e(ESTATUS[$c['estatus']]) . '</span><br>'
            . '<a href="https://wa.me/' . e(tel_wa((string) $c['telefono'])) . '" target="_blank" rel="noopener"><small>' . e((string) $c['telefono']) . '</small></a></span></li>';
    }
    return $h . '</ul>';
};
if ($esVendedor && ($_GET['parcial'] ?? '') === 'porvalidar') {
    header('Content-Type: text/html; charset=utf-8');
    header('X-Total: ' . count($porValidarMios));
    exit($htmlPorValidar());
}

pagina_inicio('Hola, ' . explode(' ', $u['nombre'])[0], $u);
?>
<nav class="periodos" aria-label="Periodo">
  <?php foreach (PERIODOS as $k => $v): ?><a href="?periodo=<?= $k ?>" class="<?= $k === $periodo ? 'activo' : '' ?>"><?= $v ?></a><?php endforeach; ?>
</nav>

<?php if ($u['rol'] === 'superadmin' && ($pend = solicitudes_pendientes())): ?>
  <a class="flash flash--aviso" href="incentivos.php">🎁 Tienes <?= $pend ?> solicitud<?= $pend === 1 ? '' : 'es' ?> de bono por revisar →</a>
<?php endif; ?>

<section class="kpis">
  <div><b><?= dinero($tot['venta']) ?></b>Ventas validadas</div>
  <div><b><?= $tot['n'] ?></b>Cupones validados</div>
  <div class="kpi--verde"><b><?= dinero($tot['comision']) ?></b><?= $esVendedor ? 'Tu comisión' : 'Comisiones a pagar' ?></div>
  <?php if ($esVendedor): ?>
    <div><b><?= count($enPeriodo) ?></b>Clientes con tu código</div>
  <?php else: ?>
    <div><b><?= dinero($tot['ticket']) ?></b>Venta promedio</div>
    <div><b><?= $porValidar ?></b>Por validar <small>(<?= $paraHoy ?> hoy)</small></div>
  <?php endif; ?>
</section>

<?php if ($esVendedor): $liga = url_sitio() . '/?vendedor=' . rawurlencode((string) $u['codigo']); ?>
  <div class="caja">
    <h2>Tus clientes por validar <span class="pill pill--pendiente" id="nPorValidar"><?= count($porValidarMios) ?></span></h2>
    <div id="porValidar"><?= $htmlPorValidar() ?></div>
    <p class="nota">Se actualiza solo cada 30 segundos. Tu comisión cuenta cuando el cupón queda <b>Validado</b>. <a href="clientes.php">Ver todos tus clientes</a> · <a href="ventas.php">Ver mis ventas y comisiones</a> · <a href="cortes.php">Mis pagos</a></p>
  </div>
  <div class="caja">
    <h2>Tu código de vendedor</h2>
    <div class="qr-vista">
      <canvas id="qrVendedor" width="1080" height="1350" aria-label="Imagen con tu código QR"></canvas>
      <div>
        <p class="codigo-grande"><?= e((string) $u['codigo']) ?></p>
        <p>Pídele a tus clientes que lo escriban al canjear, o compárteles tu liga o tu QR y se llena solo:</p>
      </div>
    </div>
    <p><input class="copiar" readonly value="<?= e($liga) ?>" onclick="this.select()"></p>
    <p class="acciones"><button type="button" class="btn btn--turquesa" id="bajarQr">⬇ Descargar imagen con QR</button>
      <button type="button" class="btn btn--claro" id="compartirQr" hidden>Compartir imagen</button>
      <a class="btn btn--wa" target="_blank" rel="noopener" href="https://wa.me/?text=<?= rawurlencode('🌴 Cupones exclusivos en Isla Mujeres: ' . $liga) ?>">Compartir liga por WhatsApp</a>
      <a class="btn btn--claro" href="precios.php">Ver precios y comisiones</a></p>
  </div>
  <script src="../assets/vendor/qrcode.js"></script>
  <script>
  (function () {
    var liga = <?= json_encode($liga) ?>, codigo = <?= json_encode((string) $u['codigo']) ?>, nombre = <?= json_encode((string) $u['nombre']) ?>;
    var negocio = <?= json_encode((string) (config()['nombre_negocio'] ?? 'Isla Mujeres Pass')) ?>;
    var cv = document.getElementById('qrVendedor'), x = cv.getContext('2d'), W = cv.width, H = cv.height;
    function texto(t, y, tam, color, peso) { x.fillStyle = color; x.font = (peso || '700') + ' ' + tam + 'px system-ui,-apple-system,Segoe UI,sans-serif'; x.textAlign = 'center'; x.fillText(t, W / 2, y); }
    function dibujar(logo) {
      x.fillStyle = '#fff8ec'; x.fillRect(0, 0, W, H);
      x.fillStyle = '#0bb5b5'; x.fillRect(0, 0, W, 300);
      if (logo) x.drawImage(logo, W / 2 - 50, 40, 100, 100);
      texto(negocio, logo ? 205 : 150, 64, '#fff', '800');
      texto('Cupones exclusivos en Isla Mujeres', logo ? 265 : 230, 40, '#fff', '600');
      var qr = qrcode(0, 'M'); qr.addData(liga); qr.make();
      var n = qr.getModuleCount(), lado = 640, celda = Math.floor(lado / (n + 8)), real = celda * (n + 8), ox = (W - real) / 2, oy = 350;
      x.fillStyle = '#fff'; x.beginPath(); if (x.roundRect) x.roundRect(ox, oy, real, real, 32); else x.rect(ox, oy, real, real); x.fill();
      x.fillStyle = '#12324a';
      for (var r = 0; r < n; r++) for (var c = 0; c < n; c++) if (qr.isDark(r, c)) x.fillRect(ox + (c + 4) * celda, oy + (r + 4) * celda, celda, celda);
      var y = oy + real + 90;
      texto('Escanéame y elige tu cupón', y, 46, '#12324a', '800');
      texto('Código de vendedor: ' + codigo, y + 80, 52, '#0bb5b5', '800');
      texto(nombre, y + 140, 38, '#4f6b80', '600');
    }
    var img = new Image(); img.onload = function () { dibujar(img); }; img.onerror = function () { dibujar(null); }; img.src = '../assets/img/icono.png';
    dibujar(null);
    var archivo = 'QR-' + codigo + '.png';
    document.getElementById('bajarQr').onclick = function () {
      var a = document.createElement('a'); a.download = archivo; a.href = cv.toDataURL('image/png'); document.body.appendChild(a); a.click(); a.remove();
    };
    var bc = document.getElementById('compartirQr');
    if (navigator.canShare && window.File) {
      bc.hidden = false;
      bc.onclick = function () {
        cv.toBlob(function (b) {
          var f = new File([b], archivo, { type: 'image/png' });
          if (navigator.canShare({ files: [f] })) navigator.share({ files: [f], text: '🌴 Cupones exclusivos en Isla Mujeres: ' + liga }).catch(function () {});
        });
      };
    }
    // Clientes por validar: se actualiza solo
    var caja = document.getElementById('porValidar'), num = document.getElementById('nPorValidar');
    setInterval(function () {
      if (document.hidden) return;
      fetch('index.php?parcial=porvalidar', { cache: 'no-store', credentials: 'same-origin' }).then(function (r) {
        if (!r.ok || r.redirected) return null;
        var t = r.headers.get('X-Total'); if (t !== null) num.textContent = t;
        return r.text();
      }).then(function (h) { if (h !== null && h !== undefined) caja.innerHTML = h; }).catch(function () {});
    }, 30000);
  })();
  </script>
<?php endif; ?>

<div class="caja">
  <h2>Ventas validadas por día</h2>
  <?php $max = max(1, ...array_values($serie ?: [0])); ?>
  <?php if (!array_sum($serie)): ?><p class="vacio">Todavía no hay ventas validadas en este periodo.</p><?php else: ?>
  <div class="grafica" role="img" aria-label="Ventas por día">
    <span class="grafica__max"><?= dinero($max) ?></span>
    <?php foreach ($serie as $dia => $v): ?>
      <div class="grafica__col" tabindex="0" data-tip="<?= e(date('d/m', strtotime($dia)) . ' · ' . dinero($v)) ?>"><i style="height:<?= $v ? max(2, round($v * 100 / $max)) : 0 ?>%"></i></div>
    <?php endforeach; ?>
  </div>
  <div class="grafica__eje"><span><?= date('d/m', strtotime(array_key_first($serie))) ?></span><span><?= date('d/m', strtotime(array_key_last($serie))) ?></span></div>
  <?php endif; ?>
</div>

<div class="dos">
  <div class="caja">
    <h2>Productos más vendidos</h2>
    <?php if (!$porCupon): ?><p class="vacio">Sin ventas en este periodo.</p><?php else: ?>
    <table class="tabla-simple"><thead><tr><th>Cupón</th><th class="num">Validados</th><th class="num">Venta</th></tr></thead><tbody>
    <?php foreach (array_slice($porCupon, 0, 10, true) as $k => $g): ?>
      <tr><td><?= e($k) ?><div class="barrita"><i style="width:<?= round($g['venta'] * 100 / max(1, $tot['venta'])) ?>%"></i></div></td><td class="num"><?= $g['n'] ?></td><td class="num"><?= dinero($g['venta']) ?></td></tr>
    <?php endforeach; ?></tbody></table>
    <?php endif; ?>
  </div>

  <?php if (!$esVendedor):
    $porVendedor = [];
    foreach (coleccion('usuarios') as $x) if ($x['rol'] === 'vendedor') $porVendedor[$x['id']] = ['nombre' => $x['nombre'], 'codigo' => $x['codigo'], 'activo' => $x['activo'], 'clientes' => 0, 'n' => 0, 'venta' => 0, 'comision' => 0.0];
    foreach ($enPeriodo as $c) if (isset($porVendedor[$c['vendedor_id'] ?? ''])) $porVendedor[$c['vendedor_id']]['clientes']++;
    foreach (agrupar($ventas, fn($c) => $c['vendedor_id'] ?? null) as $id => $g) if (isset($porVendedor[$id])) $porVendedor[$id] = array_merge($porVendedor[$id], $g);
    uasort($porVendedor, fn($a, $b) => $b['venta'] <=> $a['venta'] ?: $b['clientes'] <=> $a['clientes']);
    $sinVendedor = totales(array_filter($ventas, fn($c) => empty($c['vendedor_id'])));
  ?>
  <div class="caja">
    <h2>Rendimiento por vendedor</h2>
    <?php if (!$porVendedor): ?><p class="vacio">Aún no hay vendedores. Créalos en <a href="usuarios.php"><?= $u['rol'] === 'admin' ? 'Vendedores' : 'Usuarios' ?></a>.</p><?php else: ?>
    <table class="tabla-simple"><thead><tr><th>Vendedor</th><th class="num">Clientes</th><th class="num">Validados</th><th class="num">Venta</th><th class="num">Comisión</th></tr></thead><tbody>
    <?php foreach ($porVendedor as $v): ?>
      <tr class="<?= $v['activo'] ? '' : 'inactivo' ?>"><td><?= e($v['nombre']) ?> <small class="codigo"><?= e((string) $v['codigo']) ?></small></td><td class="num"><?= $v['clientes'] ?></td><td class="num"><?= $v['n'] ?></td><td class="num"><?= dinero($v['venta']) ?></td><td class="num"><?= dinero($v['comision']) ?></td></tr>
    <?php endforeach; ?>
      <tr><td class="nota">Sin vendedor (directo)</td><td></td><td class="num"><?= $sinVendedor['n'] ?></td><td class="num"><?= dinero($sinVendedor['venta']) ?></td><td class="num">—</td></tr>
    </tbody></table>
    <?php endif; ?>
  </div>
  <?php else:
    $incentivos = array_filter(coleccion('incentivos'), fn($i) => !empty($i['activo']));
  ?>
  <div class="caja">
    <h2>Tus metas</h2>
    <?php if (!$incentivos): ?><p class="vacio">Por ahora no hay bonos activos.</p><?php endif; ?>
    <?php foreach ($incentivos as $inc): $a = avance($inc, $u['id']); ?>
      <p><b><?= e($inc['nombre']) ?></b> · <?= e($inc['premio']) ?><br><small><?= formato_meta($inc, $a['valor']) ?> de <?= formato_meta($inc, $a['meta']) ?> (<?= e(nombre_periodo($inc['periodo'], $a['clave'])) ?>)</small></p>
      <div class="progreso <?= $a['logrado'] ? 'progreso--listo' : '' ?>"><i style="width:<?= $a['pct'] ?>%"></i></div>
    <?php endforeach; ?>
    <?php if ($incentivos): ?><p><a class="btn btn--claro btn--chico" href="incentivos.php">Ver incentivos</a></p><?php endif; ?>
  </div>
  <?php endif; ?>
</div>
<?php
pagina_fin();
