<?php
declare(strict_types=1);

/** Embudo: la página avisa cuando alguien entra, abre un cupón o empieza el formulario (sin datos personales). */
require __DIR__ . '/../app/marketing.php';

$d = json_decode((string) file_get_contents('php://input'), true);
$ev = (string) ($d['ev'] ?? '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset(EVENTOS_EMBUDO[$ev])) {
    responder_json(['ok' => false], 400);
}
$cupon = preg_replace('/[^a-z0-9-]/', '', strtolower((string) ($d['cupon'] ?? '')));
if ($cupon !== '' && !cupon_por_id($cupon)) $cupon = '';
if ($ev === 'visita') $cupon = '';
$vend = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($d['vendedor'] ?? '')));
if ($vend !== '' && !vendedor_por_codigo($vend)) $vend = '';
try {
    registrar_evento($ev, $cupon, $vend);
    if ($ev === 'visita') mensajes_automaticos();
} catch (Throwable $e) {
    error_log('evento: ' . $e->getMessage());
}
responder_json(['ok' => true]);
