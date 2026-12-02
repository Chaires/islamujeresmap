<?php
declare(strict_types=1);

/**
 * INVENTARIO, EMBUDO, MENSAJES AUTOMÁTICOS, RESEÑAS Y AJUSTES DE MARKETING
 * ---------------------------------------------------------------
 * Colecciones nuevas en privado/datos/:
 *   ajustes  → un solo registro con redes, enlaces de reseña, correo y umbral del contador
 *   cupos    → inventario: {cupon_id, fecha ('*' = todos los días), cupo, unidad}
 *   eventos  → embudo: {dia, ev, cupon, vend, n}
 *   resenas  → calificaciones que dejan los clientes después de su visita
 */

require_once __DIR__ . '/negocio.php';

/* ================================================================ Ajustes */

const AJUSTES_BASE = [
    'umbral_fomo' => 10,
    'instagram' => '', 'facebook' => '', 'tiktok' => '',
    'resena_google' => '', 'resena_tripadvisor' => '',
    'correo_activo' => false, 'correo_remitente' => '', 'correo_copia' => '',
    'recordatorio_activo' => true, 'resena_activo' => true,
];

function ajustes(): array
{
    static $cache = null;
    if ($cache === null) {
        $d = coleccion('ajustes');
        $cache = array_merge(AJUSTES_BASE, is_array($d[0] ?? null) ? $d[0] : []);
        // Si el correo ya estaba configurado en privado/config.php, se respeta
        $c = config();
        if ($cache['correo_remitente'] === '' && !empty($c['correo_remitente']) && !empty($c['correo_activo'])) {
            $cache['correo_activo'] = true;
            $cache['correo_remitente'] = (string) $c['correo_remitente'];
            $cache['correo_copia'] = (string) ($c['correo_copia'] ?? '');
        }
    }
    return $cache;
}

function guardar_ajustes(array $nuevos): void
{
    modificar('ajustes', function (array &$d) use ($nuevos) {
        $d = [array_merge(AJUSTES_BASE, is_array($d[0] ?? null) ? $d[0] : [], array_intersect_key($nuevos, AJUSTES_BASE))];
    });
}

/** Redes y enlaces que se muestran al cliente. */
function redes_publicas(): array
{
    $a = ajustes();
    return array_filter([
        'instagram' => $a['instagram'], 'facebook' => $a['facebook'], 'tiktok' => $a['tiktok'],
        'google' => $a['resena_google'], 'tripadvisor' => $a['resena_tripadvisor'],
    ]);
}

/* ================================================================ Inventario por fecha */

const UNIDADES_CUPO = ['personas' => 'Personas', 'reservas' => 'Reservas'];

/** Reglas de cupo de todos los cupones: [cupon_id => ['*' => regla, 'Y-m-d' => regla]] */
function reglas_cupo(): array
{
    $r = [];
    foreach (coleccion('cupos') as $x) {
        $r[$x['cupon_id']][$x['fecha']] = $x;
    }
    return $r;
}

/** Cupo de un cupón para una fecha (null = sin límite) y si se cuenta por personas o reservas. */
function cupo_de(array $reglas, string $cuponId, string $fecha): array
{
    $base = $reglas[$cuponId]['*'] ?? null;
    $dia = $reglas[$cuponId][$fecha] ?? null;
    $unidad = $base['unidad'] ?? 'personas';
    $cupo = $dia !== null && $dia['cupo'] !== null && $dia['cupo'] !== '' ? $dia['cupo'] : ($base['cupo'] ?? null);
    return ['cupo' => $cupo === null || $cupo === '' ? null : (int) $cupo, 'unidad' => $unidad];
}

function cuenta_lugares(array $canje, string $unidad): int
{
    return $unidad === 'reservas' ? 1 : max(1, (int) ($canje['personas'] ?? 1));
}

/** Lugares ocupados por cupón y fecha: [cupon_id][fecha] => n. Cuentan pendientes, confirmados y validados. */
function ocupados(array $canjes, array $reglas): array
{
    $o = [];
    foreach ($canjes as $c) {
        if (!in_array($c['estatus'] ?? '', ['pendiente', 'confirmado', 'usado'], true)) continue;
        $id = (string) ($c['cupon_id'] ?? '');
        if (!isset($reglas[$id])) continue;
        $unidad = $reglas[$id]['*']['unidad'] ?? 'personas';
        $o[$id][$c['fecha']] = ($o[$id][$c['fecha']] ?? 0) + cuenta_lugares($c, $unidad);
    }
    return $o;
}

/** Disponibilidad de los próximos días, solo de cupones con cupo: [cupon_id => [fecha => quedan]] */
function disponibilidad(int $dias = 120, ?array $canjes = null): array
{
    $reglas = reglas_cupo();
    if (!$reglas) return [];
    $oc = ocupados($canjes ?? coleccion('canjes'), $reglas);
    $res = [];
    foreach ($reglas as $id => $_) {
        for ($i = 0; $i < $dias; $i++) {
            $f = date('Y-m-d', strtotime("+$i days"));
            $cp = cupo_de($reglas, $id, $f);
            if ($cp['cupo'] === null) continue;
            $res[$id][$f] = max(0, $cp['cupo'] - ($oc[$id][$f] ?? 0));
        }
    }
    return $res;
}

/** Texto del contador para el panel (el cliente lo ve traducido en la página). */
function texto_fomo(?int $quedan): string
{
    if ($quedan === null) return 'Sin límite';
    if ($quedan <= 0) return 'Agotado';
    return $quedan > (int) ajustes()['umbral_fomo'] ? '¡Últimos lugares! (' . $quedan . ')' : 'Quedan solo ' . $quedan;
}

/* ================================================================ Embudo */

const EVENTOS_EMBUDO = ['visita' => 'Visitas a la página', 'ver_cupon' => 'Abrieron un cupón', 'inicio_form' => 'Empezaron a llenar el formulario'];

function registrar_evento(string $ev, string $cupon, string $vend): void
{
    $dia = date('Y-m-d');
    modificar('eventos', function (array &$d) use ($ev, $cupon, $vend, $dia) {
        foreach ($d as $i => $x) {
            if ($x['dia'] === $dia && $x['ev'] === $ev && $x['cupon'] === $cupon && $x['vend'] === $vend) { $d[$i]['n']++; return; }
        }
        $d[] = ['dia' => $dia, 'ev' => $ev, 'cupon' => $cupon, 'vend' => $vend, 'n' => 1];
    });
}

/**
 * Embudo completo de un periodo. $canjes ya viene filtrado por cupón/vendedor.
 * Las visitas no tienen cupón: si se filtra por cupón, la primera etapa es "Abrieron este cupón".
 */
function embudo(string $desde, string $hasta, array $canjes, string $fCupon = '', string $fVendCodigo = '', bool $soloDirecta = false): array
{
    $ev = array_fill_keys(array_keys(EVENTOS_EMBUDO), 0);
    foreach (coleccion('eventos') as $x) {
        if ($x['dia'] < $desde || $x['dia'] > $hasta) continue;
        if ($fCupon !== '' && $x['ev'] !== 'visita' && $x['cupon'] !== $fCupon) continue;
        if ($fVendCodigo !== '' && strtoupper((string) $x['vend']) !== strtoupper($fVendCodigo)) continue;
        if ($soloDirecta && $x['vend'] !== '') continue;
        $ev[$x['ev']] = ($ev[$x['ev']] ?? 0) + (int) $x['n'];
    }
    $reg = array_filter($canjes, fn($c) => ($d = substr((string) $c['creado'], 0, 10)) >= $desde && $d <= $hasta);
    $val = array_filter($reg, fn($c) => $c['estatus'] === 'usado');
    $conRes = array_filter($val, fn($c) => !empty($c['resena_estrellas']));
    $etapas = [];
    if ($fCupon === '') $etapas['visita'] = ['Visitas a la página', $ev['visita']];
    $etapas['ver_cupon'] = [$fCupon === '' ? 'Abrieron un cupón' : 'Abrieron este cupón', $ev['ver_cupon']];
    $etapas['inicio_form'] = ['Empezaron el formulario', $ev['inicio_form']];
    $etapas['registro'] = ['Obtuvieron su cupón', count($reg)];
    $etapas['validado'] = ['Lo usaron (validado)', count($val)];
    $etapas['resena'] = ['Dejaron reseña', count($conRes)];
    return $etapas;
}

/* ================================================================ Correos automáticos */

function correo_listo(): bool
{
    $a = ajustes();
    return !empty($a['correo_activo']) && filter_var($a['correo_remitente'], FILTER_VALIDATE_EMAIL);
}

function enlace_resena(array $canje): string
{
    return rtrim((string) config()['url_sitio'], '/') . '/resena.php?c=' . rawurlencode($canje['codigo']) . '&t=' . token_codigo($canje['codigo']);
}

/** Envía un correo HTML con el diseño de la marca. */
function enviar_correo(string $para, string $asunto, string $cuerpo): bool
{
    if (!correo_listo() || !filter_var($para, FILTER_VALIDATE_EMAIL)) return false;
    $a = ajustes();
    $negocio = (string) (config()['nombre_negocio'] ?? 'Isla Mujeres Pass');
    $html = '<div style="font-family:Arial,sans-serif;max-width:520px;margin:auto;color:#12324a">' . $cuerpo . html_redes_correo()
        . '<p style="color:#4f6b80;font-size:12px">' . e($negocio) . '</p></div>';
    $cab = ['MIME-Version: 1.0', 'Content-Type: text/html; charset=UTF-8',
        'From: =?UTF-8?B?' . base64_encode($negocio) . '?= <' . $a['correo_remitente'] . '>', 'Reply-To: ' . $a['correo_remitente']];
    if (filter_var($a['correo_copia'], FILTER_VALIDATE_EMAIL)) $cab[] = 'Bcc: ' . $a['correo_copia'];
    return @mail($para, '=?UTF-8?B?' . base64_encode($asunto) . '?=', $html, implode("\r\n", $cab), '-f' . $a['correo_remitente']);
}

function html_redes_correo(): string
{
    $r = array_intersect_key(redes_publicas(), array_flip(['instagram', 'facebook', 'tiktok']));
    if (!$r) return '';
    $h = '<p style="margin-top:22px">Síguenos · Follow us: ';
    foreach ($r as $k => $url) $h .= '<a href="' . e($url) . '" style="color:#0bb5b5;font-weight:bold;margin-right:10px">' . ucfirst($k) . '</a>';
    return $h . '</p>';
}

/** Textos de los correos en español o inglés (según el idioma en que el cliente usó la página). */
function texto_correo(array $canje, string $clave): string
{
    $en = ($canje['idioma'] ?? 'es') !== 'es';
    $nombre = e(explode(' ', (string) $canje['nombre'])[0]);
    $cupon = e((string) ($canje['cupon_cliente'] ?? '') ?: (string) $canje['cupon']);
    $fecha = e(fecha_larga((string) $canje['fecha']));
    $codigo = e((string) $canje['codigo']);
    $boton = fn($url, $txt) => '<p><a href="' . e($url) . '" style="display:inline-block;background:#0bb5b5;color:#fff;padding:12px 22px;border-radius:30px;text-decoration:none;font-weight:bold">' . $txt . '</a></p>';
    return match ($clave) {
        'rec_asunto' => $en ? 'Reminder: your coupon for tomorrow · ' . $canje['codigo'] : 'Recordatorio: tu cupón es para mañana · ' . $canje['codigo'],
        'rec_cuerpo' => $en
            ? "<h2 style=\"color:#0bb5b5\">See you tomorrow, $nombre! 🌴</h2><p>Your coupon <b>$cupon</b> is for <b>$fecha</b>.</p><p style=\"font-size:22px;font-family:monospace;letter-spacing:3px;background:#fff8ec;padding:10px;text-align:center\">$codigo</p><p>Show this code at the business. Need to change something? Just reply to this email.</p>"
            : "<h2 style=\"color:#0bb5b5\">¡Nos vemos mañana, $nombre! 🌴</h2><p>Tu cupón <b>$cupon</b> es para el <b>$fecha</b>.</p><p style=\"font-size:22px;font-family:monospace;letter-spacing:3px;background:#fff8ec;padding:10px;text-align:center\">$codigo</p><p>Presenta este código en el negocio. ¿Necesitas cambiar algo? Responde este correo.</p>",
        'res_asunto' => $en ? 'How was your visit? ⭐' : '¿Cómo te fue en tu visita? ⭐',
        'res_cuerpo' => $en
            ? "<h2 style=\"color:#0bb5b5\">Thanks for visiting, $nombre!</h2><p>We hope you loved <b>$cupon</b>. It takes 10 seconds to tell us how it went:</p>" . $boton(enlace_resena($canje), '⭐ Rate your visit')
            : "<h2 style=\"color:#0bb5b5\">¡Gracias por tu visita, $nombre!</h2><p>Esperamos que hayas disfrutado <b>$cupon</b>. Cuéntanos cómo te fue, toma 10 segundos:</p>" . $boton(enlace_resena($canje), '⭐ Calificar mi visita'),
        default => '',
    };
}

/** Mensajes de WhatsApp listos para mandar a mano desde el panel (gratis). */
function texto_whatsapp(array $canje, string $tipo): string
{
    $en = ($canje['idioma'] ?? 'es') !== 'es';
    $n = explode(' ', (string) $canje['nombre'])[0];
    $cupon = (string) ($canje['cupon_cliente'] ?? '') ?: (string) $canje['cupon'];
    return match ($tipo) {
        'confirmacion' => $en
            ? "Hi $n! 🌴 Your coupon {$canje['codigo']} for $cupon on " . fecha_larga((string) $canje['fecha']) . " is confirmed. Show this code at the business. See you soon!"
            : "¡Hola $n! 🌴 Tu cupón {$canje['codigo']} de $cupon para el " . fecha_larga((string) $canje['fecha']) . " está confirmado. Presenta este código en el negocio. ¡Te esperamos!",
        'recordatorio' => $en
            ? "Hi $n! Friendly reminder: your coupon {$canje['codigo']} for $cupon is for tomorrow. See you there! 🌴"
            : "¡Hola $n! Te recordamos que tu cupón {$canje['codigo']} de $cupon es para mañana. ¡Te esperamos! 🌴",
        'resena' => ($en
            ? "Hi $n! Thanks for visiting 🙌 How was $cupon? Rate it here (10 sec): "
            : "¡Hola $n! Gracias por tu visita 🙌 ¿Qué tal estuvo $cupon? Califícanos aquí (10 seg): ") . enlace_resena($canje),
        default => '',
    };
}

/**
 * Corre los envíos pendientes. Se llama solo (máximo una vez cada 30 min) cuando alguien abre la
 * página o el panel, o desde la tarea programada de cPanel. Devuelve cuántos correos mandó.
 */
function mensajes_automaticos(bool $forzar = false): array
{
    $hechos = ['recordatorios' => 0, 'resenas' => 0];
    if (!correo_listo()) return $hechos;
    $marca = RUTA_DATOS . '/.mensajes';
    if (!$forzar && is_file($marca) && filemtime($marca) > time() - 1800) return $hechos;
    @touch($marca);
    $a = ajustes();
    $manana = date('Y-m-d', strtotime('+1 day'));
    $hoy = date('Y-m-d');
    $enviar = [];
    foreach (coleccion('canjes') as $c) {
        if (empty($c['correo'])) continue;
        if ($a['recordatorio_activo'] && in_array($c['estatus'], ['pendiente', 'confirmado'], true) && empty($c['recordatorio_enviado'])
            && ($c['fecha'] === $manana || ($c['fecha'] === $hoy && date('H') < '11'))) {
            $enviar[] = [$c, 'rec'];
        }
        if ($a['resena_activo'] && $c['estatus'] === 'usado' && empty($c['resena_enviada']) && empty($c['resena_estrellas'])
            && !empty($c['validado_en']) && strtotime((string) $c['validado_en']) < time() - 3 * 3600 && strtotime((string) $c['validado_en']) > time() - 10 * 86400) {
            $enviar[] = [$c, 'res'];
        }
    }
    foreach (array_slice($enviar, 0, 40) as [$c, $tipo]) {
        $ok = enviar_correo((string) $c['correo'], texto_correo($c, $tipo . '_asunto'), texto_correo($c, $tipo . '_cuerpo'));
        if ($ok) {
            actualizar('canjes', 'id', $c['id'], [$tipo === 'rec' ? 'recordatorio_enviado' : 'resena_enviada' => date('Y-m-d H:i:s')]);
            $hechos[$tipo === 'rec' ? 'recordatorios' : 'resenas']++;
        }
    }
    return $hechos;
}
