<?php
/**
 * Tarea programada (opcional) para cPanel → Cron Jobs, por ejemplo cada hora (reportes + correos de recordatorio y reseña):
 *   php /home/TU_USUARIO/public_html/viajeredondo.travel/mapaislamujeres/app/cron-reportes.php
 * Sin esta tarea los reportes igual se generan la primera vez que alguien entra al panel.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/reportes.php';
$creados = reportes_automaticos();
echo $creados ? 'Reportes creados: ' . implode(', ', $creados) . "\n" : "Nada nuevo.\n";
// Recordatorios y solicitudes de reseña por correo (si están activados en Marketing)
require __DIR__ . '/marketing.php';
$m = mensajes_automaticos(true);
echo 'Correos: ' . $m['recordatorios'] . ' recordatorios, ' . $m['resenas'] . " reseñas\n";
