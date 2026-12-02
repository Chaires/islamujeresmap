<?php
declare(strict_types=1);

/** Lugares que quedan por fecha (solo cupones con inventario). La página lo usa para el contador. */
require __DIR__ . '/../app/marketing.php';

header('Cache-Control: no-store');
try {
    $unidades = [];
    foreach (reglas_cupo() as $id => $r) $unidades[$id] = $r['*']['unidad'] ?? 'personas';
    responder_json(['ok' => true, 'umbral' => (int) ajustes()['umbral_fomo'], 'unidades' => $unidades, 'cupos' => disponibilidad(120)]);
} catch (Throwable $e) {
    error_log('disponibilidad: ' . $e->getMessage());
    responder_json(['ok' => true, 'umbral' => 10, 'cupos' => []]);
}
