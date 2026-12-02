<?php
declare(strict_types=1);

/** Reseña después de la visita: el cliente califica de 1 a 5 y, si le fue bien, lo invitamos a reseñar en público y a seguirnos. */
require __DIR__ . '/app/marketing.php';

header('X-Frame-Options: DENY');
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');

$codigo = strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', (string) ($_REQUEST['c'] ?? '')));
$token = (string) ($_REQUEST['t'] ?? '');
$canje = $codigo !== '' && hash_equals(token_codigo($codigo), $token) ? buscar('canjes', 'codigo', $codigo) : null;
$en = $canje ? ($canje['idioma'] ?? 'es') !== 'es' : (str_starts_with((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? 'es'), 'en'));
$T = fn($es, $en_) => $en ? $en_ : $es;
$redes = redes_publicas();
$negocio = (string) (config()['nombre_negocio'] ?? 'Isla Mujeres Pass');

$paso = 'calificar';
$previa = $canje ? ($canje['resena_estrellas'] ?? null) : null;
if ($canje && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['estrellas'])) {
    $est = max(1, min(5, (int) $_POST['estrellas']));
    $coment = mb_substr(trim(strip_tags((string) ($_POST['comentario'] ?? ''))), 0, 600);
    modificar('resenas', function (array &$d) use ($canje, $est, $coment) {
        foreach ($d as $i => $r) if ($r['codigo'] === $canje['codigo']) { $d[$i] = array_merge($r, ['estrellas' => $est, 'comentario' => $coment, 'creado' => date('c')]); return; }
        $d[] = ['id' => nuevo_id('rs'), 'codigo' => $canje['codigo'], 'cupon_id' => $canje['cupon_id'], 'cupon' => $canje['cupon'], 'nombre' => $canje['nombre'],
            'telefono' => $canje['telefono'], 'vendedor_id' => $canje['vendedor_id'] ?? null, 'estrellas' => $est, 'comentario' => $coment, 'publica' => false, 'creado' => date('c')];
    });
    actualizar('canjes', 'id', $canje['id'], ['resena_estrellas' => $est]);
    $previa = $est;
    $paso = 'gracias';
} elseif ($canje && isset($_GET['publica'])) {
    actualizar('resenas', 'codigo', $canje['codigo'], ['publica' => true]);
    $destino = $_GET['publica'] === 'tripadvisor' ? ($redes['tripadvisor'] ?? '') : ($redes['google'] ?? '');
    if ($destino) { header('Location: ' . $destino); exit; }
}
if ($previa && $paso === 'calificar' && !isset($_GET['editar'])) $paso = 'gracias';
$base = 'resena.php?c=' . rawurlencode($codigo) . '&t=' . rawurlencode($token);
?><!doctype html>
<html lang="<?= $en ? 'en' : 'es' ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($T('Califica tu visita', 'Rate your visit')) ?> · <?= e($negocio) ?></title><meta name="robots" content="noindex">
<link rel="icon" href="assets/img/icono.png">
<style>
:root{--turquesa:#0bb5b5;--marino:#12324a;--gris:#4f6b80;--fondo:#fff8ec}
*{box-sizing:border-box}body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:var(--fondo);color:var(--marino);display:grid;place-items:center;min-height:100vh;padding:16px}
.t{background:#fff;border-radius:22px;box-shadow:0 10px 30px rgba(0,0,0,.08);padding:26px 22px;max-width:440px;width:100%;text-align:center}
h1{font-size:1.5rem;margin:6px 0}p{color:var(--gris)}
.estrellas{display:flex;flex-direction:row-reverse;justify-content:center;gap:6px;margin:16px 0}
.estrellas input{display:none}.estrellas label{font-size:2.6rem;cursor:pointer;filter:grayscale(1);opacity:.4;transition:.15s}
.estrellas input:checked~label,.estrellas label:hover,.estrellas label:hover~label{filter:none;opacity:1}
textarea{width:100%;min-height:90px;border:2px solid #e7eef2;border-radius:14px;padding:10px;font:inherit}
.btn{display:block;width:100%;padding:14px;border-radius:999px;border:0;font-weight:800;font-size:1rem;text-decoration:none;margin-top:10px;cursor:pointer;background:var(--turquesa);color:#fff}
.btn--claro{background:#fff;color:var(--marino);border:2px solid #e7eef2}
.redes{display:flex;gap:8px;flex-wrap:wrap;margin-top:6px}.redes .btn{flex:1 1 110px}
</style></head><body><main class="t">
<div style="font-size:2rem">🐢</div>
<?php if (!$canje): ?>
  <h1><?= e($T('Enlace no válido', 'Invalid link')) ?></h1><p><?= e($T('Revisa que el enlace esté completo.', 'Please check the link is complete.')) ?></p>
<?php elseif ($paso === 'calificar'): ?>
  <h1><?= e($T('¿Cómo te fue, ', 'How was it, ') . explode(' ', (string) $canje['nombre'])[0] . '?') ?></h1>
  <p><?= e(($canje['cupon_cliente'] ?? '') ?: $canje['cupon']) ?></p>
  <form method="post" action="<?= e($base) ?>">
    <div class="estrellas"><?php for ($i = 5; $i >= 1; $i--): ?><input type="radio" name="estrellas" id="e<?= $i ?>" value="<?= $i ?>" required <?= (int) $previa === $i ? 'checked' : '' ?>><label for="e<?= $i ?>" title="<?= $i ?>">⭐</label><?php endfor; ?></div>
    <textarea name="comentario" maxlength="600" placeholder="<?= e($T('Cuéntanos algo (opcional)', 'Tell us more (optional)')) ?>"></textarea>
    <button class="btn"><?= e($T('Enviar', 'Send')) ?></button>
  </form>
<?php else: ?>
  <h1><?= e($T('¡Gracias!', 'Thank you!')) ?> 🙌</h1>
  <?php if ((int) $previa >= 4 && (isset($redes['google']) || isset($redes['tripadvisor']))): ?>
    <p><?= e($T('¿Nos ayudas con una reseña pública? Toma un minuto y ayuda muchísimo a otros viajeros.', 'Would you help us with a public review? It takes a minute and helps other travelers a lot.')) ?></p>
    <?php if (isset($redes['google'])): ?><a class="btn" href="<?= e($base) ?>&publica=google">⭐ <?= e($T('Reseña en Google', 'Review on Google')) ?></a><?php endif; ?>
    <?php if (isset($redes['tripadvisor'])): ?><a class="btn btn--claro" href="<?= e($base) ?>&publica=tripadvisor">🦉 TripAdvisor</a><?php endif; ?>
  <?php elseif ((int) $previa <= 3): ?>
    <p><?= e($T('Lamentamos que no haya sido perfecto. Tu comentario ya nos llegó y te contactaremos para mejorar.', "We're sorry it wasn't perfect. We got your comment and will reach out.")) ?></p>
  <?php endif; ?>
  <?php $sociales = array_intersect_key($redes, array_flip(['instagram', 'facebook', 'tiktok'])); if ($sociales): ?>
    <p style="margin-top:18px"><b><?= e($T('Síguenos para más promos', 'Follow us for more deals')) ?></b></p>
    <div class="redes"><?php foreach ($sociales as $k => $url): ?><a class="btn btn--claro" href="<?= e($url) ?>" target="_blank" rel="noopener"><?= ['instagram' => 'Instagram', 'facebook' => 'Facebook', 'tiktok' => 'TikTok'][$k] ?></a><?php endforeach; ?></div>
  <?php endif; ?>
  <p><a href="<?= e($base) ?>&editar=1" style="color:var(--gris);font-size:.85rem"><?= e($T('Cambiar mi calificación', 'Change my rating')) ?></a> · <a href="./" style="color:var(--turquesa);font-size:.85rem"><?= e($T('Ver más cupones', 'See more coupons')) ?></a></p>
<?php endif; ?>
</main></body></html>
