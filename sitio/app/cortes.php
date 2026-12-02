<?php
declare(strict_types=1);

/**
 * CONCILIACIÓN Y CORTES
 * ---------------------------------------------------------------
 * Supuesto de cómo se mueve el dinero (sin pagos en línea):
 *   el cliente paga en el negocio el precio con cupón → el negocio nos paga nuestra comisión (acuerdo por cupón)
 *   → nosotros le pagamos al vendedor su comisión.
 * Un corte junta todas las ventas validadas que aún no estaban en otro corte, hasta una fecha.
 * Colecciones: acuerdos {cupon_id, negocio, comision_pct} y cortes.
 */
require_once __DIR__ . '/metricas.php';

function acuerdos(): array
{
    $a = [];
    foreach (catalogo('cupones') as $c) $a[$c['id']] = ['cupon_id' => $c['id'], 'negocio' => $c['titulo'], 'comision_pct' => null];
    foreach (coleccion('acuerdos') as $x) if (isset($a[$x['cupon_id']])) $a[$x['cupon_id']] = $x + $a[$x['cupon_id']];
    return $a;
}

/** Ventas validadas que todavía no entran a un corte (hasta una fecha). */
function ventas_sin_corte(?string $hasta = null, ?array $canjes = null): array
{
    $hasta ??= date('Y-m-d');
    return array_values(array_filter($canjes ?? coleccion('canjes'), fn($c) => $c['estatus'] === 'usado' && empty($c['corte_id']) && dia_venta($c) <= $hasta));
}

/** Calcula las líneas de un corte (por negocio y por vendedor) a partir de sus ventas. */
function calcular_corte(array $ventas): array
{
    $acu = acuerdos();
    $nombres = array_column(coleccion('usuarios'), null, 'id');
    $neg = [];
    $ven = [];
    $tot = ['n' => 0, 'venta' => 0, 'cobrar' => 0.0, 'pagar' => 0.0];
    foreach ($ventas as $c) {
        $vc = venta_y_comision($c);
        $a = $acu[$c['cupon_id']] ?? ['negocio' => $c['cupon'], 'comision_pct' => null];
        $clave = mb_strtolower(trim((string) $a['negocio'])) ?: $c['cupon_id'];
        $pct = $a['comision_pct'] === null || $a['comision_pct'] === '' ? 0.0 : (float) $a['comision_pct'];
        $cobrar = round($vc['venta'] * $pct / 100, 2);
        $neg[$clave] ??= ['clave' => $clave, 'negocio' => $a['negocio'], 'n' => 0, 'venta' => 0, 'cobrar' => 0.0, 'sin_acuerdo' => false, 'cobrado' => false, 'cobrado_en' => null, 'ref' => ''];
        $neg[$clave]['n']++;
        $neg[$clave]['venta'] += $vc['venta'];
        $neg[$clave]['cobrar'] += $cobrar;
        if ($a['comision_pct'] === null || $a['comision_pct'] === '') $neg[$clave]['sin_acuerdo'] = true;
        if (!empty($c['vendedor_id'])) {
            $id = $c['vendedor_id'];
            $ven[$id] ??= ['vendedor_id' => $id, 'nombre' => $nombres[$id]['nombre'] ?? '¿?', 'codigo' => $c['vendedor_codigo'] ?? '', 'n' => 0, 'venta' => 0, 'comision' => 0.0, 'pagado' => false, 'pagado_en' => null, 'ref' => ''];
            $ven[$id]['n']++;
            $ven[$id]['venta'] += $vc['venta'];
            $ven[$id]['comision'] += $vc['comision'];
        }
        $tot['n']++;
        $tot['venta'] += $vc['venta'];
        $tot['cobrar'] += $cobrar;
        $tot['pagar'] += $vc['comision'];
    }
    uasort($neg, fn($a, $b) => $b['venta'] <=> $a['venta']);
    uasort($ven, fn($a, $b) => $b['comision'] <=> $a['comision']);
    return ['negocios' => array_values($neg), 'vendedores' => array_values($ven), 'totales' => $tot];
}

function crear_corte(string $hasta, array $quien, string $nota = ''): ?array
{
    $ventas = ventas_sin_corte($hasta);
    if (!$ventas) return null;
    $folio = count(coleccion('cortes')) + 1;
    $corte = ['id' => nuevo_id('ct'), 'folio' => $folio, 'desde' => min(array_map('dia_venta', $ventas)), 'hasta' => $hasta,
        'creado' => date('c'), 'creado_por' => $quien['id'], 'creado_por_nombre' => $quien['nombre'], 'nota' => $nota,
        'canjes' => array_column($ventas, 'id')] + calcular_corte($ventas);
    insertar('cortes', $corte);
    $ids = array_flip($corte['canjes']);
    modificar('canjes', function (array &$d) use ($ids, $corte) {
        foreach ($d as $i => $c) if (isset($ids[$c['id']]) && empty($c['corte_id'])) $d[$i]['corte_id'] = $corte['id'];
    });
    return $corte;
}

function deshacer_corte(string $id): bool
{
    $c = buscar('cortes', 'id', $id);
    if (!$c || corte_tiene_pagos($c)) return false;
    modificar('canjes', function (array &$d) use ($id) {
        foreach ($d as $i => $x) if (($x['corte_id'] ?? '') === $id) unset($d[$i]['corte_id']);
    });
    modificar('cortes', function (array &$d) use ($id) {
        $d = array_values(array_filter($d, fn($x) => $x['id'] !== $id));
    });
    return true;
}

function corte_tiene_pagos(array $c): bool
{
    foreach ($c['negocios'] as $n) if (!empty($n['cobrado'])) return true;
    foreach ($c['vendedores'] as $v) if (!empty($v['pagado'])) return true;
    return false;
}

/** Marca una línea como cobrada / pagada (o la regresa a pendiente). */
function marcar_linea(string $corteId, string $tipo, string $clave, bool $hecho, string $ref): bool
{
    return (bool) modificar('cortes', function (array &$d) use ($corteId, $tipo, $clave, $hecho, $ref) {
        foreach ($d as $i => $c) {
            if ($c['id'] !== $corteId) continue;
            $lista = $tipo === 'negocio' ? 'negocios' : 'vendedores';
            $campo = $tipo === 'negocio' ? 'clave' : 'vendedor_id';
            $flag = $tipo === 'negocio' ? 'cobrado' : 'pagado';
            foreach ($c[$lista] as $j => $l) {
                if ($l[$campo] !== $clave) continue;
                $d[$i][$lista][$j][$flag] = $hecho;
                $d[$i][$lista][$j][$flag . '_en'] = $hecho ? date('Y-m-d') : null;
                $d[$i][$lista][$j]['ref'] = $ref;
                return true;
            }
        }
        return false;
    });
}

/** Estado general de la conciliación. */
function conciliacion(?array $canjes = null): array
{
    $canjes ??= coleccion('canjes');
    $sin = ventas_sin_corte(null, $canjes);
    $calc = calcular_corte($sin);
    $porId = array_column($canjes, null, 'id');
    $r = ['sin_corte' => $calc['totales'], 'por_cobrar' => 0.0, 'cobrado' => 0.0, 'por_pagar' => 0.0, 'pagado' => 0.0, 'diferencias' => [], 'cortes' => 0];
    foreach (coleccion('cortes') as $c) {
        $r['cortes']++;
        foreach ($c['negocios'] as $n) $r[!empty($n['cobrado']) ? 'cobrado' : 'por_cobrar'] += $n['cobrar'];
        foreach ($c['vendedores'] as $v) $r[!empty($v['pagado']) ? 'pagado' : 'por_pagar'] += $v['comision'];
        foreach ($c['canjes'] as $id) {
            $x = $porId[$id] ?? null;
            if (!$x || $x['estatus'] !== 'usado') {
                $r['diferencias'][] = ['corte' => $c, 'canje' => $x, 'id' => $id];
            }
        }
    }
    return $r;
}
