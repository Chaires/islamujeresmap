<?php
declare(strict_types=1);

date_default_timezone_set('America/Cancun');

const RUTA_PRIVADA = __DIR__ . '/../privado';

function config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $archivo = RUTA_PRIVADA . '/config.php';
        if (!is_file($archivo)) {
            responder_json(['ok' => false, 'error' => 'Falta privado/config.php en el servidor.'], 500);
        }
        $cfg = require $archivo;
    }
    return $cfg;
}

require_once __DIR__ . '/almacen.php';

function responder_json(array $datos, int $codigo = 200): void
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

function token_codigo(string $codigo): string
{
    return substr(hash_hmac('sha256', $codigo, (string) config()['secreto']), 0, 20);
}

function wallet_configurado(): bool
{
    $c = config();
    return !empty($c['wallet_issuer_id']) && is_file(RUTA_PRIVADA . '/' . ($c['wallet_llave_json'] ?? ''));
}

function generar_codigo(): string
{
    $letras = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $c = 'IM-';
    for ($i = 0; $i < 6; $i++) {
        $c .= $letras[random_int(0, strlen($letras) - 1)];
    }
    return $c;
}

/**
 * Dirección pública del sitio, sin "/" al final (ej. https://viajeredondo.travel/mapaislamujeres).
 * Se detecta sola: cada vez que un Superadmin o Administrador abre el panel se guarda la dirección real
 * en privado/datos/.url_sitio. Así, si el sitio se cambia de dominio o de carpeta, ligas de vendedor,
 * QR, correos y Google Wallet se actualizan solos. Si aún no hay ninguna guardada, se usa la de config.php.
 */
function url_sitio(): string
{
    static $url = null;
    if ($url === null) {
        $guardada = trim((string) @file_get_contents(RUTA_DATOS . '/.url_sitio'));
        $url = rtrim(preg_match('#^https?://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#', $guardada) ? $guardada : (string) (config()['url_sitio'] ?? ''), '/');
    }
    return $url;
}

/** Dirección real de esta petición (esquema + dominio + carpeta del sitio). */
function url_detectada(): ?string
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if (!preg_match('/^[a-z0-9.-]+(:\d+)?$/', $host)) return null;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || ($_SERVER['SERVER_PORT'] ?? '') == 443;
    $raiz = realpath(__DIR__ . '/..');
    $archivo = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    if (!$raiz || !$archivo || !str_starts_with($archivo, $raiz)) return null;
    $relativo = str_replace(DIRECTORY_SEPARATOR, '/', substr($archivo, strlen($raiz)));
    if (!str_ends_with($script, $relativo)) return null;
    return ($https ? 'https' : 'http') . '://' . $host . rtrim(substr($script, 0, -strlen($relativo)), '/');
}

/** Guarda la dirección real (solo se llama con un Superadmin o Administrador dentro del panel). */
function recordar_url_sitio(): void
{
    $u = url_detectada();
    if ($u && $u !== url_sitio() && is_dir(RUTA_DATOS)) {
        @file_put_contents(RUTA_DATOS . '/.url_sitio', $u);
    }
}

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function fecha_larga(string $iso): string
{
    $dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
    $meses = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    $t = strtotime($iso . ' 12:00:00');
    if ($t === false) return $iso;
    return $dias[(int) date('w', $t)] . ' ' . date('j', $t) . ' de ' . $meses[(int) date('n', $t)] . ' de ' . date('Y', $t);
}
