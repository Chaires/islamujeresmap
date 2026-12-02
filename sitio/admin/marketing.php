<?php
declare(strict_types=1);

/** MARKETING: mensajes automáticos (correo) y manuales (WhatsApp), reseñas y ajustes de redes. */
require __DIR__ . '/../app/panel.php';
require_once __DIR__ . '/../app/marketing.php';
$u = requerir(['superadmin', 'admin']);
$esSuper = $u['rol'] === 'superadmin';
$tab = in_array($_GET['tab'] ?? '', ['mensajes', 'resenas', 'ajustes'], true) ? $_GET['tab'] : 'mensajes';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    revisar_csrf();
    $accion = (string) ($_POST['accion'] ?? '');
    if ($accion === 'ajustes' && $esSuper) {
        $url = fn($k) => ($v = trim((string) ($_POST[$k] ?? ''))) !== '' && filter_var($v, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $v) ? $v : '';
        $correo = trim((string) ($_POST['correo_remitente'] ?? ''));
        guardar_ajustes([
            'umbral_fomo' => max(1, min(100, (int) ($_POST['umbral_fomo'] ?? 10))),
            'instagram' => $url('instagram'), 'facebook' => $url('facebook'), 'tiktok' => $url('tiktok'),
            'resena_google' => $url('resena_google'), 'resena_tripadvisor' => $url('resena_tripadvisor'),
            'correo_activo' => !empty($_POST['correo_activo']) && filter_var($correo, FILTER_VALIDATE_EMAIL),
            'correo_remitente' => filter_var($correo, FILTER_VALIDATE_EMAIL) ? $correo : '',
            'correo_copia' => filter_var(trim((string) ($_POST['correo_copia'] ?? '')), FILTER_VALIDATE_EMAIL) ? trim((string) $_POST['correo_copia']) : '',
            'recordatorio_activo' => !empty($_POST['recordatorio_activo']), 'resena_activo' => !empty($_POST['resena_activo']),
        ]);
        flash('ok', 'Ajustes guardados.');
        redirigir('marketing.php?tab=ajustes');
    }
    if ($accion === 'prueba' && $esSuper) {
        $ok = enviar_correo((string) ($_POST['para'] ?? ''), 'Prueba de correo · Panel', '<h2 style="color:#0bb5b5">¡Funciona! ✅</h2><p>Los correos automáticos ya pueden salir de tu servidor.</p>');
        flash($ok ? 'ok' : 'error', $ok ? 'Correo de prueba enviado. Revisa también la carpeta de spam.' : 'No salió. Revisa que el correo remitente exista en cPanel → Email Accounts y que esté activado aquí.');
        redirigir('marketing.php?tab=ajustes');
    }
    if ($accion === 'enviar') {
        $h = mensajes_automaticos(true);
        flash('ok', 'Listo: ' . $h['recordatorios'] . ' recordatorio(s) y ' . $h['resenas'] . ' solicitud(es) de reseña enviadas por correo.');
        redirigir('marketing.php');
    }
    if ($accion === 'marcar') {
        $campo = ['confirmacion' => 'wa_confirmacion', 'recordatorio' => 'wa_recordatorio', 'resena' => 'wa_resena'][$_POST['tipo'] ?? ''] ?? null;
        if ($campo) actualizar('canjes', 'id', (string) $_POST['id'], [$campo => date('Y-m-d H:i:s')]);
        exit('ok');
    }
}

$a = ajustes();
$canjes = coleccion('canjes');
$hoy = date('Y-m-d');
$manana = date('Y-m-d', strtotime('+1 day'));

pagina_inicio('Marketing', $u);
?>
<nav class="periodos" aria-label="Secciones">
  <a href="?tab=mensajes" class="<?= $tab === 'mensajes' ? 'activo' : '' ?>">💬 Mensajes</a>
  <a href="?tab=resenas" class="<?= $tab === 'resenas' ? 'activo' : '' ?>">⭐ Reseñas</a>
  <?php if ($esSuper): ?><a href="?tab=ajustes" class="<?= $tab === 'ajustes' ? 'activo' : '' ?>">⚙️ Ajustes y redes</a><?php endif; ?>
</nav>

<?php if ($tab === 'mensajes'):
    $orden = fn($x, $y) => strcmp((string) $y['creado'], (string) $x['creado']);
    $nuevos = array_filter($canjes, fn($c) => in_array($c['estatus'], ['pendiente', 'confirmado'], true) && $c['fecha'] >= $hoy && strtotime((string) $c['creado']) > time() - 3 * 86400);
    $paraManana = array_filter($canjes, fn($c) => in_array($c['estatus'], ['pendiente', 'confirmado'], true) && in_array($c['fecha'], [$hoy, $manana], true));
    $paraResena = array_filter($canjes, fn($c) => $c['estatus'] === 'usado' && empty($c['resena_estrellas']) && !empty($c['validado_en']) && strtotime((string) $c['validado_en']) > time() - 7 * 86400);
    usort($nuevos, $orden); usort($paraResena, $orden);
    usort($paraManana, fn($x, $y) => strcmp($x['fecha'] . $x['nombre'], $y['fecha'] . $y['nombre']));
    $lista = function (array $items, string $tipo, string $vacio) {
        if (!$items) return '<p class="vacio">' . e($vacio) . '</p>';
        $h = '<ul class="por-validar">';
        foreach ($items as $c) {
            $hecho = $c['wa_' . $tipo] ?? null;
            $correo = $tipo === 'recordatorio' ? ($c['recordatorio_enviado'] ?? null) : ($tipo === 'resena' ? ($c['resena_enviada'] ?? null) : null);
            $h .= '<li><span><b>' . e($c['nombre']) . '</b> <small class="codigo">' . e($c['codigo']) . '</small><br><small>' . e($c['cupon']) . ' · ' . e(date('d/m', strtotime((string) $c['fecha'])))
                . ($correo ? ' · ✉️ correo enviado' : '') . ($hecho ? ' · ✅ WhatsApp ' . e(date('d/m H:i', strtotime((string) $hecho))) : '') . '</small></span>'
                . '<a class="btn btn--wa btn--chico" target="_blank" rel="noopener" data-marcar="' . e($tipo) . '" data-id="' . e($c['id']) . '" href="https://wa.me/' . e(tel_wa((string) $c['telefono'])) . '?text=' . rawurlencode(texto_whatsapp($c, $tipo)) . '">WhatsApp</a></li>';
        }
        return $h . '</ul>';
    };
    ?>
    <div class="caja">
      <h2>Mensajes automáticos por correo</h2>
      <?php if (correo_listo()): ?>
        <p>✅ Activos desde <b><?= e($a['correo_remitente']) ?></b>. Se mandan solos: <b>confirmación</b> al obtener el cupón, <b>recordatorio</b> un día antes<?= $a['recordatorio_activo'] ? '' : ' (apagado)' ?> y <b>solicitud de reseña</b> unas horas después de validar<?= $a['resena_activo'] ? '' : ' (apagado)' ?>. Incluyen tus redes sociales.</p>
        <form method="post"><?= campo_csrf() ?><input type="hidden" name="accion" value="enviar"><button class="btn btn--claro btn--chico">Enviar pendientes ahora</button></form>
      <?php else: ?>
        <p>⚪ Apagados. <?= $esSuper ? 'Actívalos en <a href="?tab=ajustes">Ajustes y redes</a>' : 'El Superadmin los activa en Ajustes' ?>: solo necesitas una cuenta de correo de tu dominio creada en cPanel (sin costo). Mientras tanto, usa los botones de WhatsApp de abajo: el mensaje ya va escrito.</p>
      <?php endif; ?>
      <p class="nota">WhatsApp automático (sin tocar el botón) requiere la API oficial de WhatsApp Business, que es de pago por conversación y necesita un proveedor. Aquí el mensaje se abre listo en tu WhatsApp y solo le das Enviar.</p>
    </div>
    <div class="dos">
      <div class="caja"><h2>Confirmar cupones nuevos</h2><?= $lista($nuevos, 'confirmacion', 'No hay cupones nuevos de los últimos 3 días.') ?></div>
      <div class="caja"><h2>Recordatorio: hoy y mañana</h2><?= $lista($paraManana, 'recordatorio', 'Nadie tiene cupón para hoy o mañana.') ?></div>
      <div class="caja"><h2>Pedir reseña (visitas de los últimos 7 días)</h2><?= $lista($paraResena, 'resena', 'No hay visitas recientes sin reseña.') ?></div>
    </div>
    <script>
    document.addEventListener('click', function (e) {
      var a = e.target.closest('[data-marcar]'); if (!a) return;
      var f = new FormData(); f.append('accion', 'marcar'); f.append('tipo', a.dataset.marcar); f.append('id', a.dataset.id);
      f.append('csrf', <?= json_encode($_SESSION['csrf']) ?>);
      fetch('marketing.php', { method: 'POST', body: f, credentials: 'same-origin' });
    });
    </script>

<?php elseif ($tab === 'resenas'):
    $res = coleccion('resenas');
    usort($res, fn($x, $y) => strcmp((string) $y['creado'], (string) $x['creado']));
    $nombres = nombres_usuarios();
    $prom = $res ? array_sum(array_column($res, 'estrellas')) / count($res) : 0;
    $porCupon = [];
    foreach ($res as $r) { $porCupon[$r['cupon']]['n'] = ($porCupon[$r['cupon']]['n'] ?? 0) + 1; $porCupon[$r['cupon']]['s'] = ($porCupon[$r['cupon']]['s'] ?? 0) + $r['estrellas']; }
    uasort($porCupon, fn($x, $y) => $y['n'] <=> $x['n']);
    $validados = count(array_filter($canjes, fn($c) => $c['estatus'] === 'usado'));
    ?>
    <section class="kpis">
      <div><b><?= $res ? number_format($prom, 1) : '—' ?> ⭐</b>Calificación promedio</div>
      <div><b><?= count($res) ?></b>Reseñas recibidas</div>
      <div><b><?= $validados ? round(count($res) * 100 / $validados) : 0 ?>%</b>De las visitas dejan reseña</div>
      <div class="kpi--verde"><b><?= count(array_filter($res, fn($r) => !empty($r['publica']))) ?></b>Fueron a dejar reseña pública</div>
    </section>
    <p class="nota">Después de su visita le llega al cliente (por correo o por tu WhatsApp) un enlace para calificar. Si pone 4 o 5 estrellas lo invitamos a dejar su reseña en Google o TripAdvisor y a seguirte en redes. Si pone 3 o menos, solo te llega a ti para que lo contactes.</p>
    <?php if ($porCupon): ?>
    <div class="caja"><h2>Por cupón</h2><div class="barras">
      <?php foreach ($porCupon as $k => $p): ?><div class="barras__fila"><span class="barras__et"><?= e($k) ?></span><span class="barras__pista"><i style="width:<?= round($p['s'] / $p['n'] * 20) ?>%"></i></span><span class="barras__val"><?= number_format($p['s'] / $p['n'], 1) ?> ⭐ · <?= $p['n'] ?></span></div><?php endforeach; ?>
    </div></div>
    <?php endif; ?>
    <?php if (!$res): ?><p class="vacio">Aún no hay reseñas.</p><?php else: ?>
    <div class="tabla-marco"><table class="tabla-movil">
      <thead><tr><th>Cliente</th><th>Calificación</th><th>Comentario</th><th>Cupón</th><th>Vendedor</th><th>Fecha</th></tr></thead>
      <tbody><?php foreach ($res as $r): ?>
        <tr class="<?= $r['estrellas'] <= 3 ? 'resena-baja' : '' ?>"><td><b><?= e($r['nombre']) ?></b><br><a href="https://wa.me/<?= e(tel_wa((string) $r['telefono'])) ?>" target="_blank" rel="noopener"><small><?= e((string) $r['telefono']) ?></small></a></td>
          <td data-l="Calificación"><?= str_repeat('⭐', (int) $r['estrellas']) ?></td><td data-l="Comentario"><?= e((string) $r['comentario']) ?: '<span class="nota">—</span>' ?></td>
          <td data-l="Cupón"><?= e($r['cupon']) ?></td><td data-l="Vendedor"><?= e($nombres[$r['vendedor_id'] ?? ''] ?? '—') ?></td><td data-l="Fecha"><?= e(date('d/m/Y', strtotime((string) $r['creado']))) ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
    <?php endif; ?>

<?php elseif ($tab === 'ajustes' && $esSuper): ?>
  <form method="post" class="caja"><?= campo_csrf() ?><input type="hidden" name="accion" value="ajustes">
    <h2>Redes sociales</h2>
    <p class="nota">Aparecen en la pantalla de «¡Listo!» al obtener el cupón, en los correos y en la página de reseñas.</p>
    <div class="form">
      <label>Instagram<input name="instagram" type="url" value="<?= e($a['instagram']) ?>" placeholder="https://instagram.com/tu_cuenta"></label>
      <label>Facebook<input name="facebook" type="url" value="<?= e($a['facebook']) ?>" placeholder="https://facebook.com/tu_pagina"></label>
      <label>TikTok<input name="tiktok" type="url" value="<?= e($a['tiktok']) ?>" placeholder="https://tiktok.com/@tu_cuenta"></label>
    </div>
    <h2>Reseñas públicas</h2>
    <div class="form">
      <label>Enlace para dejar reseña en Google<input name="resena_google" type="url" value="<?= e($a['resena_google']) ?>" placeholder="https://g.page/r/..."></label>
      <label>Enlace de TripAdvisor (opcional)<input name="resena_tripadvisor" type="url" value="<?= e($a['resena_tripadvisor']) ?>"></label>
    </div>
    <p class="nota">El de Google lo sacas en tu Perfil de Negocio de Google → «Pedir reseñas» → copiar enlace.</p>
    <h2>Contador de lugares</h2>
    <div class="form"><label>Mostrar «Quedan solo N» cuando queden<input name="umbral_fomo" type="number" min="1" max="100" value="<?= (int) $a['umbral_fomo'] ?>"></label></div>
    <p class="nota">Con más lugares que este número, el cliente ve «¡Últimos lugares!». El cupo de cada cupón se pone en Inventario.</p>
    <h2>Correos automáticos</h2>
    <div class="form">
      <label>Correo remitente (de tu dominio)<input name="correo_remitente" type="email" value="<?= e($a['correo_remitente']) ?>" placeholder="reservas@viajeredondo.net"></label>
      <label>Copia oculta de cada correo (opcional)<input name="correo_copia" type="email" value="<?= e($a['correo_copia']) ?>"></label>
      <label class="check"><input type="checkbox" name="correo_activo" value="1" <?= $a['correo_activo'] ? 'checked' : '' ?>> Activar correos automáticos (confirmación)</label>
      <label class="check"><input type="checkbox" name="recordatorio_activo" value="1" <?= $a['recordatorio_activo'] ? 'checked' : '' ?>> Recordatorio un día antes</label>
      <label class="check"><input type="checkbox" name="resena_activo" value="1" <?= $a['resena_activo'] ? 'checked' : '' ?>> Pedir reseña después de la visita</label>
    </div>
    <p class="nota">Primero crea el correo remitente en cPanel → Email Accounts (gratis con tu hosting). Usa mail() de PHP: sin costo y sin contratar nada.</p>
    <div class="barra-guardar"><button class="btn btn--turquesa">Guardar ajustes</button></div>
  </form>
  <form method="post" class="caja"><?= campo_csrf() ?><input type="hidden" name="accion" value="prueba">
    <h2>Probar el correo</h2>
    <div class="form"><label>Mandar una prueba a<input name="para" type="email" required placeholder="tu@correo.com"></label></div>
    <p><button class="btn btn--claro">Enviar prueba</button></p>
  </form>
<?php endif;
pagina_fin();
