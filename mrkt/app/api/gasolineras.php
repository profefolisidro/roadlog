<?php
/**
 * Roadlog · gasolineras de la provincia de Alicante desde la API del Ministerio
 * para la Transición Ecológica y el Reto Demográfico (Geoportal de Gasolineras).
 *
 * - Descarga todas las estaciones de servicio de la provincia 03 (Alicante) y las
 *   guarda en la tabla `gasolineras` (SQLite dentro de ~/roadlog-datos).
 * - Fuente principal: EstacionesTerrestres/FiltroProvincia/03. Si el Ministerio
 *   devuelve la lista vacía (pasa en mantenimientos), recurre al histórico de los
 *   últimos días (EstacionesTerrestresHist/FiltroProvincia/{dd-mm-yyyy}/03), que
 *   no admite la fecha de hoy.
 * - El refresco es automático al consultar /gasolineras/cercanas si los datos
 *   tienen más de GASO_TTL_SEGUNDOS (6 h), o forzado con POST /gasolineras/actualizar.
 */
declare(strict_types=1);

const GASO_PROVINCIA = '03';
const GASO_MIN_ESTACIONES = 100;          // menos que esto = respuesta incompleta
const GASO_TTL_SEGUNDOS = 6 * 3600;       // refresco automático cada 6 h
const GASO_BASE_MIN = 'https://energia.serviciosmin.gob.es/ServiciosRESTCarburantes/PreciosCarburantes';
const GASO_PRODUCTOS = [
    'g95' => 'Precio Gasolina 95 E5',
    'g98' => 'Precio Gasolina 98 E5',
    'diesel_a' => 'Precio Gasoleo A',
    'diesel_premium' => 'Precio Gasoleo Premium',
    'diesel_b' => 'Precio Gasoleo B',
    'diesel_renovable' => 'Precio Diésel Renovable',
    'glp' => 'Precio Gases licuados del petróleo',
    'gnc' => 'Precio Gas Natural Comprimido',
    'biognc' => 'Precio Biogas Natural Comprimido',
    'gnl' => 'Precio Gas Natural Licuado',
];

function gaso_meta_get(string $key): ?string
{
    $v = q_val('SELECT value FROM gasolineras_meta WHERE "key" = ?', [$key]);
    return $v === false ? null : (string)$v;
}

function gaso_meta_set(string $key, string $value): void
{
    $st = db()->prepare('INSERT INTO gasolineras_meta("key", value) VALUES(?, ?) ON CONFLICT("key") DO UPDATE SET value = excluded.value');
    $st->execute([$key, $value]);
}

function gaso_http_json(string $url): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'curl no disponible'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_USERAGENT => 'roadlog/1.0 (+https://mrkt.alwaysdata.net/roadlog/)',
        CURLOPT_HTTPHEADER => ['Accept: application/json, */*;q=0.5'],
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $body = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    unset($ch); // curl_close() está deprecado en PHP 8.5
    if ($body === false) {
        return ['ok' => false, 'error' => $err !== '' ? $err : 'error de red'];
    }
    if ($http < 200 || $http >= 300) {
        return ['ok' => false, 'error' => 'HTTP ' . $http];
    }
    $d = json_decode($body, true);
    if (!is_array($d) || !isset($d['ListaEESSPrecio']) || !is_array($d['ListaEESSPrecio'])) {
        return ['ok' => false, 'error' => 'respuesta no JSON'];
    }
    return ['ok' => true, 'lista' => $d['ListaEESSPrecio'], 'fecha' => (string)($d['Fecha'] ?? '')];
}

/** Descarga la lista completa de estaciones de Alicante (actual o histórico reciente). */
function gaso_descargar(): array
{
    $urls = [GASO_BASE_MIN . '/EstacionesTerrestres/FiltroProvincia/' . GASO_PROVINCIA];
    try {
        $hoy = new DateTimeImmutable('now', new DateTimeZone('Europe/Madrid'));
    } catch (Throwable $e) {
        $hoy = new DateTimeImmutable('now');
    }
    for ($i = 1; $i <= 4; $i++) {
        $urls[] = GASO_BASE_MIN . '/EstacionesTerrestresHist/FiltroProvincia/' . $hoy->modify("-$i day")->format('d-m-Y') . '/' . GASO_PROVINCIA;
    }
    $errores = [];
    foreach ($urls as $url) {
        $r = gaso_http_json($url);
        if (!$r['ok']) {
            $errores[] = $url . ' -> ' . $r['error'];
            continue;
        }
        $n = count($r['lista']);
        if ($n < GASO_MIN_ESTACIONES) {
            $errores[] = $url . ' -> lista vacía o incompleta (' . $n . ')';
            continue;
        }
        return ['ok' => true, 'lista' => $r['lista'], 'fecha' => $r['fecha'], 'fuente' => $url];
    }
    return ['ok' => false, 'error' => implode(' | ', $errores)];
}

function gaso_num($v): ?float
{
    $s = trim((string)$v);
    if ($s === '') {
        return null;
    }
    $n = (float)str_replace(',', '.', $s);
    return $n > 0 ? $n : null;
}

/** Coordenada: admite valores negativos (longitud oeste de Alicante). */
function gaso_coord($v): ?float
{
    $s = trim((string)$v);
    if ($s === '') {
        return null;
    }
    return (float)str_replace(',', '.', $s);
}

/**
 * Actualiza la tabla `gasolineras` desde el Ministerio.
 * Si falla la descarga conserva los datos anteriores.
 */
function gaso_actualizar(bool $forzar = false): array
{
    $totalActual = (int)q_val('SELECT COUNT(*) FROM gasolineras');
    if (!$forzar && $totalActual > 0) {
        $act = gaso_meta_get('actualizado');
        if ($act !== null && (time() - (int)strtotime($act . ' UTC')) < GASO_TTL_SEGUNDOS) {
            return ['ok' => true, 'actualizado' => false, 'total' => $totalActual, 'fecha' => gaso_meta_get('fecha'), 'motivo' => 'datos vigentes'];
        }
    }
    $lockPath = data_path('gasolineras.lock');
    $fp = @fopen($lockPath, 'c');
    if ($fp !== false && !flock($fp, LOCK_EX | LOCK_NB)) {
        fclose($fp);
        return ['ok' => $totalActual > 0, 'actualizado' => false, 'total' => $totalActual, 'fecha' => gaso_meta_get('fecha'), 'motivo' => 'actualización en curso'];
    }
    try {
        $desc = gaso_descargar();
        if (!$desc['ok']) {
            gaso_meta_set('ultimo_error', (string)$desc['error']);
            gaso_meta_set('ultimo_intento', gmdate('Y-m-d H:i:s'));
            return ['ok' => false, 'actualizado' => false, 'error' => $desc['error'], 'total' => $totalActual, 'fecha' => gaso_meta_get('fecha')];
        }
        $ahora = gmdate('Y-m-d H:i:s');
        $pdo = db();
        $cols = array_merge(
            ['ideess', 'rotulo', 'direccion', 'localidad', 'municipio', 'cp', 'lat', 'lon', 'horario', 'margen', 'tipo_venta', 'id_municipio'],
            array_keys(GASO_PRODUCTOS),
            ['fecha', 'actualizado']
        );
        $sql = 'INSERT INTO gasolineras(' . implode(',', $cols) . ') VALUES(' . implode(',', array_fill(0, count($cols), '?')) . ')';
        $pdo->beginTransaction();
        try {
            $pdo->exec('DELETE FROM gasolineras');
            $st = $pdo->prepare($sql);
            $n = 0;
            foreach ($desc['lista'] as $e) {
                if (!is_array($e)) {
                    continue;
                }
                $lat = gaso_coord($e['Latitud'] ?? '');
                $lon = gaso_coord(($e['Longitud (WGS84)'] ?? $e['Longitud'] ?? ''));
                // Las coordenadas de Alicante son ~38, -0.7: descartamos filas sin posición válida.
                if ($lat === null || $lon === null || $lat < 37 || $lat > 39.5 || $lon < -1.5 || $lon > 1) {
                    continue;
                }
                $limpio = fn($x): string => trim(preg_replace('/\s+/u', ' ', (string)$x));
                $vals = [
                    trim((string)($e['IDEESS'] ?? '')),
                    $limpio($e['Rótulo'] ?? ''),
                    $limpio($e['Dirección'] ?? ''),
                    $limpio($e['Localidad'] ?? ''),
                    $limpio($e['Municipio'] ?? ''),
                    $limpio($e['C.P.'] ?? ''),
                    $lat,
                    $lon,
                    $limpio($e['Horario'] ?? ''),
                    $limpio($e['Margen'] ?? ''),
                    $limpio($e['Tipo Venta'] ?? ''),
                    $limpio($e['IDMunicipio'] ?? ''),
                ];
                foreach (GASO_PRODUCTOS as $col => $campo) {
                    $vals[] = gaso_num($e[$campo] ?? '');
                }
                $vals[] = (string)$desc['fecha'];
                $vals[] = $ahora;
                $st->execute($vals);
                $n++;
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $ex;
        }
        gaso_meta_set('fecha', (string)$desc['fecha']);
        gaso_meta_set('fuente', (string)$desc['fuente']);
        gaso_meta_set('actualizado', $ahora);
        gaso_meta_set('total', (string)$n);
        gaso_meta_set('ultimo_error', '');
        return ['ok' => true, 'actualizado' => true, 'total' => $n, 'fecha' => (string)$desc['fecha'], 'fuente' => (string)$desc['fuente']];
    } catch (Throwable $ex) {
        return ['ok' => false, 'actualizado' => false, 'error' => $ex->getMessage(), 'total' => $totalActual, 'fecha' => gaso_meta_get('fecha')];
    } finally {
        if ($fp !== false) {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
}

function gaso_fuel_canonico(string $fuel): string
{
    $f = mb_strtolower(trim($fuel));
    if ($f === '') {
        return 'Petrol';
    }
    if (str_contains($f, 'cng') || str_contains($f, 'gnc')) {
        return 'CNG';
    }
    if (str_contains($f, 'diesel') || str_contains($f, 'gasoleo') || str_contains($f, 'gasóleo')) {
        return 'Diesel';
    }
    if ($f === 'lpg' || $f === 'glp' || str_contains($f, 'licuado')) {
        return 'LPG';
    }
    return 'Petrol';
}

/** Precio del combustible pedido según los productos publicados por la estación. */
function gaso_precio_fuel(array $r, string $fuel): ?float
{
    $v = fn(string $k): ?float => (isset($r[$k]) && $r[$k] !== null && (float)$r[$k] > 0) ? (float)$r[$k] : null;
    switch ($fuel) {
        case 'CNG':
            $c = array_values(array_filter([$v('gnc'), $v('biognc')], fn($x) => $x !== null));
            return $c ? min($c) : null;
        case 'Diesel':
            return $v('diesel_a') ?? $v('diesel_renovable');
        case 'LPG':
            return $v('glp');
        default:
            return $v('g95') ?? $v('g98');
    }
}

function gaso_distancia_km(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $r = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    return $r * 2 * atan2(sqrt($a), sqrt(max(0.0, 1 - $a)));
}

function gaso_estacion_out(array $r, float $dist, string $fuel, float $precio): array
{
    $v = fn(string $k): ?float => (isset($r[$k]) && $r[$k] !== null && (float)$r[$k] > 0) ? (float)$r[$k] : null;
    return [
        'ideess' => (string)$r['ideess'],
        'rotulo' => (string)$r['rotulo'],
        'direccion' => (string)$r['direccion'],
        'localidad' => (string)$r['localidad'],
        'municipio' => (string)$r['municipio'],
        'cp' => (string)$r['cp'],
        'lat' => (float)$r['lat'],
        'lon' => (float)$r['lon'],
        'horario' => (string)$r['horario'],
        'distancia' => round($dist, 2),
        'fuel' => $fuel,
        'precio' => $precio,
        'precioTexto' => number_format($precio, 3, ',', ''),
        'precios' => [
            'gasolina95' => $v('g95'),
            'gasolina98' => $v('g98'),
            'gasoleoA' => $v('diesel_a'),
            'gasoleoPremium' => $v('diesel_premium'),
            'glp' => $v('glp'),
            'gnc' => $v('gnc'),
            'biognc' => $v('biognc'),
        ],
        'fecha' => (string)$r['fecha'],
    ];
}

// ─── handlers ───────────────────────────────────────────────────────────────
function h_gasolineras_cercanas(): void
{
    $lat = isset($_GET['lat']) ? (float)$_GET['lat'] : null;
    $lon = isset($_GET['lon']) ? (float)$_GET['lon'] : null;
    if ($lat === null || $lon === null || is_nan($lat) || is_nan($lon) || abs($lat) > 90 || abs($lon) > 180) {
        fail('lat y lon son obligatorios');
    }
    $fuel = gaso_fuel_canonico((string)($_GET['fuel'] ?? 'Petrol'));
    $limit = (int)($_GET['limit'] ?? 10);
    if ($limit < 1) {
        $limit = 10;
    }
    if ($limit > 50) {
        $limit = 50;
    }
    $total = (int)q_val('SELECT COUNT(*) FROM gasolineras');
    $act = gaso_meta_get('actualizado');
    $vigente = $total > 0 && $act !== null && (time() - (int)strtotime($act . ' UTC')) < GASO_TTL_SEGUNDOS;
    if (!$vigente) {
        gaso_actualizar(false);
        $total = (int)q_val('SELECT COUNT(*) FROM gasolineras');
    }
    $rows = q_all('SELECT * FROM gasolineras');
    $res = [];
    $vistos = [];
    foreach ($rows as $r) {
        $p = gaso_precio_fuel($r, $fuel);
        if ($p === null) {
            continue;
        }
        // El Ministerio publica a veces la misma estación con dos IDEESS (mismos rótulo,
        // dirección y coordenadas): nos quedamos solo con una.
        $firma = mb_strtolower(trim((string)$r['rotulo']) . '|' . trim((string)$r['direccion']) . '|' . trim((string)$r['municipio']));
        if (isset($vistos[$firma])) {
            continue;
        }
        $vistos[$firma] = true;
        $d = gaso_distancia_km($lat, $lon, (float)$r['lat'], (float)$r['lon']);
        $res[] = gaso_estacion_out($r, $d, $fuel, $p);
    }
    usort($res, fn($a, $b) => $a['distancia'] <=> $b['distancia']);
    $conCombustible = count($res);
    out([
        'ok' => true,
        'fuel' => $fuel,
        'fecha' => gaso_meta_get('fecha'),
        'actualizado' => gaso_meta_get('actualizado'),
        'fuente' => gaso_meta_get('fuente'),
        'total_gasolineras' => $total,
        'total' => $conCombustible,
        'estaciones' => array_slice($res, 0, $limit),
    ]);
}

function h_gasolineras_actualizar(): void
{
    $r = gaso_actualizar(true);
    if (!$r['ok']) {
        out(['ok' => false, 'error' => $r['error'] ?? 'no se pudieron descargar las gasolineras', 'total' => $r['total'] ?? 0], 502);
    }
    out($r);
}
