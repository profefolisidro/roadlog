<?php
/**
 * Roadlog PHP · handlers (parte 1): auth, preferencias, ajustes, usuarios,
 * vehículos, repostajes, gastos, estaciones, historial, dashboard y preciosGNC.
 */
declare(strict_types=1);

function body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}

function fnum($v): float
{
    if (is_string($v)) {
        $v = str_replace(',', '.', trim($v));
    }
    return (float)$v;
}

function iset(array $a, string $k): bool
{
    return array_key_exists($k, $a) && $a[$k] !== null;
}

// ─── mappers (fila SQLite -> JSON camelCase como los modelos Go) ────────────
function user_out(array $r): array
{
    return ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'email' => (string)$r['email'], 'createdAt' => $r['created_at']];
}

function vehicle_out(array $r): array
{
    return [
        'id' => (int)$r['id'], 'name' => (string)$r['name'], 'make' => (string)$r['make'],
        'model' => (string)$r['model'], 'year' => (int)$r['year'], 'plate' => (string)$r['plate'],
        'fuelType' => (string)$r['fuel_type'], 'color' => (string)$r['color'],
        'active' => (bool)(int)$r['active'], 'showInStats' => (bool)(int)$r['show_in_stats'],
        'userId' => (int)$r['user_id'], 'createdAt' => $r['created_at'],
    ];
}

function fillup_out(array $r): array
{
    return [
        'id' => (int)$r['id'], 'vehicleId' => (int)$r['vehicle_id'], 'date' => $r['date'],
        'odometer' => (float)$r['odometer'], 'fuelAmount' => (float)$r['fuel_amount'],
        'pricePerUnit' => (float)$r['price_per_unit'], 'totalCost' => (float)$r['total_cost'],
        'fullTank' => (bool)(int)$r['full_tank'], 'missedPrevious' => (bool)(int)$r['missed_previous'],
        'fuelType' => (string)($r['fuel_type'] ?? ''),
        'station' => (string)$r['station'], 'notes' => (string)$r['notes'], 'createdAt' => $r['created_at'],
    ];
}

function expense_out(array $r): array
{
    return [
        'id' => (int)$r['id'], 'vehicleId' => (int)$r['vehicle_id'], 'date' => $r['date'],
        'amount' => (float)$r['amount'], 'category' => (string)$r['category'], 'notes' => (string)$r['notes'],
        'odometer' => $r['odometer'] !== null ? (float)$r['odometer'] : null,
        'recurring' => (bool)(int)$r['recurring'], 'interval' => (string)$r['interval'],
        'nextDue' => $r['next_due'] !== null && $r['next_due'] !== '' ? $r['next_due'] : null,
        'notifyDaysBefore' => (int)$r['notify_days_before'], 'recurringActive' => (bool)(int)$r['recurring_active'],
        'notifiedAt' => $r['notified_at'] !== null && $r['notified_at'] !== '' ? $r['notified_at'] : null,
        'createdAt' => $r['created_at'],
    ];
}

function reminder_out(array $r): array
{
    return [
        'id' => (int)$r['id'], 'vehicleId' => (int)$r['vehicle_id'], 'title' => (string)$r['title'],
        'dueDate' => $r['due_date'] !== null && $r['due_date'] !== '' ? $r['due_date'] : null,
        'dueOdometer' => $r['due_odometer'] !== null ? (float)$r['due_odometer'] : null,
        'expenseId' => $r['expense_id'] !== null ? (int)$r['expense_id'] : null,
        'notifyKmBefore' => (float)$r['notify_km_before'], 'repeatMonths' => (int)$r['repeat_months'],
        'repeatKm' => (float)$r['repeat_km'], 'notifyDaysBefore' => (int)$r['notify_days_before'],
        'notes' => (string)$r['notes'], 'done' => (bool)(int)$r['done'],
        'doneDate' => $r['done_date'] !== null && $r['done_date'] !== '' ? $r['done_date'] : null,
        'notifiedAt' => $r['notified_at'] !== null && $r['notified_at'] !== '' ? $r['notified_at'] : null,
        'createdAt' => $r['created_at'],
    ];
}

function station_out(array $r): array
{
    return ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'fuelType' => (string)$r['fuel_type']];
}

function attachment_out(array $r): array
{
    return [
        'id' => (int)$r['id'], 'ownerType' => (string)$r['owner_type'], 'ownerId' => (int)$r['owner_id'],
        'filename' => (string)$r['filename'], 'mime' => (string)$r['mime'], 'size' => (int)$r['size'],
        'createdAt' => $r['created_at'],
    ];
}

// ─── auth ───────────────────────────────────────────────────────────────────
function h_version(): void
{
    out(['version' => ROADLOG_VERSION]);
}

function h_auth_config(): void
{
    out(['registration' => registration_open(), 'passkeys' => false]);
}

function h_register(): void
{
    if (!registration_open()) {
        fail('registration is disabled - ask an existing user to add you', 403);
    }
    $in = body();
    $name = trim((string)($in['name'] ?? ''));
    $email = trim((string)($in['email'] ?? ''));
    $pass = (string)($in['password'] ?? '');
    if ($name === '' || $email === '' || $pass === '') {
        fail('name, email and password are required');
    }
    if (q_one('SELECT id FROM users WHERE email = ?', [$email])) {
        fail('email already registered', 409);
    }
    $id = q_insert('INSERT INTO users(name, email, password, created_at) VALUES(?,?,?,?)',
        [$name, $email, password_hash($pass, PASSWORD_BCRYPT), now_iso()]);
    $u = q_one('SELECT * FROM users WHERE id = ?', [$id]);
    out(['token' => jwt_make($id), 'user' => user_out($u)], 201);
}

function h_login(): void
{
    $in = body();
    $email = trim((string)($in['email'] ?? ''));
    $pass = (string)($in['password'] ?? '');
    $u = q_one('SELECT * FROM users WHERE email = ?', [$email]);
    if (!$u || !password_verify($pass, (string)$u['password'])) {
        fail('invalid credentials', 401);
    }
    out(['token' => jwt_make((int)$u['id']), 'user' => user_out($u)]);
}

// ─── idioma ─────────────────────────────────────────────────────────────────
function h_get_language(int $uid): void
{
    $v = pref_get('language_' . $uid);
    $lang = ($v !== null && in_array($v, SUPPORTED_LANGS, true)) ? $v : '';
    out(['language' => $lang]);
}

function h_put_language(int $uid): void
{
    $in = body();
    $lang = (string)($in['language'] ?? '');
    if ($lang !== '' && !in_array($lang, SUPPORTED_LANGS, true)) {
        fail('unsupported language');
    }
    pref_set('language_' . $uid, $lang);
    out(['language' => $lang]);
}

// ─── ajustes ────────────────────────────────────────────────────────────────
function h_get_settings(): void
{
    $s = [
        'prefillPrice' => true, 'prefillStation' => true, 'prefillOdometer' => true,
        'prefillPricePerStation' => true, 'currency' => 'EUR', 'volumeUnit' => 'L',
        'distanceUnit' => 'km', 'dateFormat' => 'DD/MM/YYYY', 'timezone' => '',
    ];
    $rows = q_all('SELECT "key", value FROM user_preferences WHERE "key" IN ("prefill_price","prefill_station","prefill_odometer","prefill_price_per_station","currency","volume_unit","distance_unit","date_format","timezone")');
    foreach ($rows as $r) {
        $k = $r['key'];
        $v = (string)$r['value'];
        switch ($k) {
            case 'prefill_price': $s['prefillPrice'] = $v !== 'false'; break;
            case 'prefill_station': $s['prefillStation'] = $v !== 'false'; break;
            case 'prefill_odometer': $s['prefillOdometer'] = $v !== 'false'; break;
            case 'prefill_price_per_station': $s['prefillPricePerStation'] = $v !== 'false'; break;
            case 'currency': if ($v !== '') $s['currency'] = $v; break;
            case 'volume_unit': if ($v !== '') $s['volumeUnit'] = $v; break;
            case 'distance_unit': if ($v !== '') $s['distanceUnit'] = $v; break;
            case 'date_format': if ($v !== '') $s['dateFormat'] = $v; break;
            case 'timezone': if ($v !== '') $s['timezone'] = $v; break;
        }
    }
    out($s);
}

function h_put_settings(): void
{
    $in = body();
    $s = [
        'prefillPrice' => (bool)($in['prefillPrice'] ?? false),
        'prefillStation' => (bool)($in['prefillStation'] ?? false),
        'prefillOdometer' => (bool)($in['prefillOdometer'] ?? false),
        'prefillPricePerStation' => (bool)($in['prefillPricePerStation'] ?? false),
        'currency' => (string)($in['currency'] ?? 'EUR'),
        'volumeUnit' => (string)($in['volumeUnit'] ?? 'L'),
        'distanceUnit' => (string)($in['distanceUnit'] ?? 'km'),
        'dateFormat' => (string)($in['dateFormat'] ?? 'DD/MM/YYYY'),
        'timezone' => (string)($in['timezone'] ?? ''),
    ];
    $b = fn(bool $x) => $x ? 'true' : 'false';
    pref_set('prefill_price', $b($s['prefillPrice']));
    pref_set('prefill_station', $b($s['prefillStation']));
    pref_set('prefill_odometer', $b($s['prefillOdometer']));
    pref_set('prefill_price_per_station', $b($s['prefillPricePerStation']));
    pref_set('currency', $s['currency']);
    pref_set('volume_unit', $s['volumeUnit']);
    pref_set('distance_unit', $s['distanceUnit']);
    pref_set('date_format', $s['dateFormat']);
    pref_set('timezone', $s['timezone']);
    out($s);
}

function h_get_categories(): void
{
    $list = DEFAULT_CATS;
    $v = pref_get('expense_categories');
    if ($v !== null) {
        $saved = json_decode($v, true);
        if (is_array($saved) && count($saved) > 0) {
            $list = array_values(array_map('strval', $saved));
        }
    }
    out(['categories' => $list, 'defaults' => DEFAULT_CATS]);
}

function h_put_categories(): void
{
    $in = body();
    $cats = $in['categories'] ?? null;
    if (!is_array($cats)) {
        fail('invalid categories');
    }
    $seen = [];
    $out = [];
    foreach ($cats as $c) {
        $c = trim((string)$c);
        if ($c === '' || mb_strlen($c) > 40) {
            continue;
        }
        $lc = mb_strtolower($c);
        if (isset($seen[$lc])) {
            continue;
        }
        $seen[$lc] = true;
        $out[] = $c;
    }
    if (count($out) === 0 || count($out) > 100) {
        fail('need 1 to 100 categories');
    }
    pref_set('expense_categories', json_encode($out, JSON_UNESCAPED_UNICODE));
    out(['categories' => $out]);
}

// ─── layout del dashboard ───────────────────────────────────────────────────
function h_get_dash_layout(int $uid): void
{
    $v = pref_get('dashboard_layout_' . $uid);
    out(['layout' => ($v === null || $v === '') ? null : $v]);
}

function h_put_dash_layout(int $uid): void
{
    $in = body();
    $layout = (string)($in['layout'] ?? '');
    json_decode($layout);
    if (strlen($layout) > 64 * 1024 || json_last_error() !== JSON_ERROR_NONE) {
        fail('invalid layout');
    }
    pref_set('dashboard_layout_' . $uid, $layout);
    out(['ok' => true]);
}

// ─── usuarios ───────────────────────────────────────────────────────────────
function h_list_users(): void
{
    out(array_map('user_out', q_all('SELECT * FROM users ORDER BY created_at ASC, id ASC')));
}

function h_create_user(): void
{
    $in = body();
    $name = trim((string)($in['name'] ?? ''));
    $email = trim((string)($in['email'] ?? ''));
    $pass = (string)($in['password'] ?? '');
    if ($name === '' || $email === '' || $pass === '') {
        fail('name, email and password are required');
    }
    if (q_one('SELECT id FROM users WHERE email = ?', [$email])) {
        fail('email already exists', 409);
    }
    $id = q_insert('INSERT INTO users(name, email, password, created_at) VALUES(?,?,?,?)',
        [$name, $email, password_hash($pass, PASSWORD_BCRYPT), now_iso()]);
    out(user_out(q_one('SELECT * FROM users WHERE id = ?', [$id])), 201);
}

function h_change_password(int $uid): void
{
    $in = body();
    $userId = (int)($in['userId'] ?? 0);
    $new = (string)($in['newPassword'] ?? '');
    if ($userId <= 0 || $new === '') {
        fail('userId and newPassword are required');
    }
    q_exec('UPDATE users SET password = ? WHERE id = ?', [password_hash($new, PASSWORD_BCRYPT), $userId]);
    audit_log($uid, 'update', 'user', $userId, 'password');
    out(['ok' => true]);
}

function h_delete_user(int $uid, int $id): void
{
    q_exec('DELETE FROM passkeys WHERE user_id = ?', [$id]);
    q_exec('DELETE FROM users WHERE id = ?', [$id]);
    audit_log($uid, 'delete', 'user', $id, '');
    http_response_code(204);
    exit;
}

// ─── vehículos ──────────────────────────────────────────────────────────────
function h_list_vehicles(): void
{
    $sql = 'SELECT * FROM vehicles';
    $params = [];
    if (($_GET['active'] ?? '') === 'true') {
        $sql .= ' WHERE active = 1';
    }
    $sql .= ' ORDER BY created_at DESC, id DESC';
    out(array_map('vehicle_out', q_all($sql, $params)));
}

function h_create_vehicle(int $uid): void
{
    $in = body();
    $active = iset($in, 'active') ? ((bool)$in['active'] ? 1 : 0) : 1;
    $show = iset($in, 'showInStats') ? ((bool)$in['showInStats'] ? 1 : 0) : 1;
    $id = q_insert('INSERT INTO vehicles(name, make, model, year, plate, fuel_type, color, active, show_in_stats, user_id, created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)', [
        trim((string)($in['name'] ?? '')), trim((string)($in['make'] ?? '')), trim((string)($in['model'] ?? '')),
        (int)($in['year'] ?? 0), trim((string)($in['plate'] ?? '')), trim((string)($in['fuelType'] ?? '')),
        trim((string)($in['color'] ?? '')), $active, $show, $uid, now_iso(),
    ]);
    $v = vehicle_out(q_one('SELECT * FROM vehicles WHERE id = ?', [$id]));
    audit_log($uid, 'create', 'vehicle', $id, $v['name']);
    out($v, 201);
}

function h_get_vehicle(int $id): void
{
    $r = q_one('SELECT * FROM vehicles WHERE id = ?', [$id]);
    if (!$r) {
        fail('not found', 404);
    }
    out(vehicle_out($r));
}

function h_update_vehicle(int $uid, int $id): void
{
    $r = q_one('SELECT * FROM vehicles WHERE id = ?', [$id]);
    if (!$r) {
        fail('not found', 404);
    }
    $in = body();
    $sets = ['name = ?', 'make = ?', 'model = ?', 'year = ?', 'plate = ?', 'fuel_type = ?', 'color = ?'];
    $vals = [
        trim((string)($in['name'] ?? '')), trim((string)($in['make'] ?? '')), trim((string)($in['model'] ?? '')),
        (int)($in['year'] ?? 0), trim((string)($in['plate'] ?? '')), trim((string)($in['fuelType'] ?? '')),
        trim((string)($in['color'] ?? '')),
    ];
    if (iset($in, 'active')) {
        $sets[] = 'active = ?';
        $vals[] = (bool)$in['active'] ? 1 : 0;
    }
    if (iset($in, 'showInStats')) {
        $sets[] = 'show_in_stats = ?';
        $vals[] = (bool)$in['showInStats'] ? 1 : 0;
    }
    $vals[] = $id;
    q_exec('UPDATE vehicles SET ' . implode(', ', $sets) . ' WHERE id = ?', $vals);
    $v = vehicle_out(q_one('SELECT * FROM vehicles WHERE id = ?', [$id]));
    audit_log($uid, 'update', 'vehicle', $id, $v['name']);
    out($v);
}

function h_delete_vehicle(int $uid, int $id): void
{
    q_exec('DELETE FROM vehicles WHERE id = ?', [$id]);
    audit_log($uid, 'delete', 'vehicle', $id, '');
    http_response_code(204);
    exit;
}

// ─── repostajes ─────────────────────────────────────────────────────────────
function h_list_fillups(int $vid): void
{
    out(array_map('fillup_out', q_all('SELECT * FROM fillups WHERE vehicle_id = ? ORDER BY date DESC, id DESC', [$vid])));
}

function h_create_fillup(int $uid, int $vid): void
{
    $in = body();
    $fuel = fnum($in['fuelAmount'] ?? 0);
    $price = fnum($in['pricePerUnit'] ?? 0);
    $total = fnum($in['totalCost'] ?? 0);
    if ($total == 0.0 && $fuel > 0 && $price > 0) {
        $total = $fuel * $price;
    }
    $id = q_insert('INSERT INTO fillups(vehicle_id, date, odometer, fuel_amount, price_per_unit, total_cost, full_tank, missed_previous, fuel_type, station, notes, created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)', [
        $vid, norm_iso((string)($in['date'] ?? now_iso())), fnum($in['odometer'] ?? 0), $fuel, $price, $total,
        (bool)($in['fullTank'] ?? false) ? 1 : 0, (bool)($in['missedPrevious'] ?? false) ? 1 : 0,
        trim((string)($in['fuelType'] ?? '')), trim((string)($in['station'] ?? '')), (string)($in['notes'] ?? ''), now_iso(),
    ]);
    $f = fillup_out(q_one('SELECT * FROM fillups WHERE id = ?', [$id]));
    audit_log($uid, 'create', 'fillup', $id, $f['station']);
    out($f, 201);
}

function h_update_fillup(int $uid, int $id): void
{
    $r = q_one('SELECT * FROM fillups WHERE id = ?', [$id]);
    if (!$r) {
        fail('not found', 404);
    }
    $in = body();
    $fuelType = array_key_exists('fuelType', $in) ? trim((string)$in['fuelType']) : (string)($r['fuel_type'] ?? '');
    q_exec('UPDATE fillups SET date = ?, odometer = ?, fuel_amount = ?, price_per_unit = ?, total_cost = ?, station = ?, full_tank = ?, missed_previous = ?, fuel_type = ?, notes = ? WHERE id = ?', [
        norm_iso((string)($in['date'] ?? $r['date'])), fnum($in['odometer'] ?? 0), fnum($in['fuelAmount'] ?? 0),
        fnum($in['pricePerUnit'] ?? 0), fnum($in['totalCost'] ?? 0), trim((string)($in['station'] ?? '')),
        (bool)($in['fullTank'] ?? false) ? 1 : 0, (bool)($in['missedPrevious'] ?? false) ? 1 : 0,
        $fuelType, (string)($in['notes'] ?? ''), $id,
    ]);
    $f = fillup_out(q_one('SELECT * FROM fillups WHERE id = ?', [$id]));
    audit_log($uid, 'update', 'fillup', $id, $f['station']);
    out($f);
}

function delete_attachments_for(string $ownerType, array $ids): void
{
    if (!$ids) {
        return;
    }
    $rows = q_all('SELECT id FROM attachments WHERE owner_type = ? AND owner_id IN (' . in_placeholders($ids) . ')', array_merge([$ownerType], $ids));
    foreach ($rows as $r) {
        @unlink(attachments_dir() . '/' . $r['id']);
    }
    q_exec('DELETE FROM attachments WHERE owner_type = ? AND owner_id IN (' . in_placeholders($ids) . ')', array_merge([$ownerType], $ids));
}

function h_delete_fillup(int $uid, int $id): void
{
    q_exec('DELETE FROM fillups WHERE id = ?', [$id]);
    delete_attachments_for('fillup', [$id]);
    audit_log($uid, 'delete', 'fillup', $id, '');
    http_response_code(204);
    exit;
}

function h_bulk_delete_fillups(int $uid): void
{
    $in = body();
    $ids = array_values(array_map('intval', is_array($in['ids'] ?? null) ? $in['ids'] : []));
    if ($ids) {
        q_exec('DELETE FROM fillups WHERE id IN (' . in_placeholders($ids) . ')', $ids);
        delete_attachments_for('fillup', $ids);
    }
    audit_log($uid, 'delete', 'fillup', 0, 'bulk: ' . implode(',', $ids));
    out(['deleted' => count($ids)]);
}

function h_fillup_prefill(int $vid): void
{
    $settings = ['prefill_price' => true, 'prefill_station' => true, 'prefill_odometer' => true];
    foreach (q_all('SELECT "key", value FROM user_preferences WHERE "key" IN ("prefill_price","prefill_station","prefill_odometer")') as $p) {
        $settings[$p['key']] = $p['value'] !== 'false';
    }
    $odometer = null;
    $last = q_one('SELECT * FROM fillups WHERE vehicle_id = ? AND odometer > 0 ORDER BY date DESC, id DESC LIMIT 1', [$vid]);
    if ($last && $settings['prefill_odometer']) {
        $odometer = (float)$last['odometer'];
    }
    $price = null;
    $station = null;
    $fullTank = null;
    $lastFuelType = null;
    $manual = q_one("SELECT * FROM fillups WHERE vehicle_id = ? AND (notes NOT LIKE 'evcc#%' OR notes IS NULL OR notes = '') ORDER BY date DESC, id DESC LIMIT 1", [$vid]);
    if ($manual) {
        if ($settings['prefill_price']) {
            $price = (float)$manual['price_per_unit'];
        }
        if ($settings['prefill_station'] && $manual['station'] !== '') {
            $station = (string)$manual['station'];
        }
        $fullTank = (bool)(int)$manual['full_tank'];
        $lastFuelType = (string)($manual['fuel_type'] ?? '');
    }
    $saved = [];
    foreach (q_all('SELECT name FROM stations') as $s) {
        $saved[mb_strtolower(trim((string)$s['name']))] = true;
    }
    $prices = [];
    $vf = q_all("SELECT station, price_per_unit FROM fillups WHERE vehicle_id = ? AND station != '' AND (notes NOT LIKE 'evcc#%' OR notes IS NULL OR notes = '') ORDER BY date DESC, id DESC", [$vid]);
    foreach ($vf as $f) {
        $key = mb_strtolower(trim((string)$f['station']));
        if ($key === '' || !isset($saved[$key]) || array_key_exists($key, $prices)) {
            continue;
        }
        $prices[$key] = (float)$f['price_per_unit'];
    }
    out([
        'odometer' => $odometer, 'pricePerUnit' => $price, 'station' => $station,
        'fullTank' => $fullTank, 'fuelType' => $lastFuelType,
        'stationPrices' => $prices ?: new stdClass(),
    ]);
}

function h_vehicle_stats(int $vid): void
{
    $from = (string)($_GET['from'] ?? '');
    $to = (string)($_GET['to'] ?? '');
    $veh = q_one('SELECT fuel_type FROM vehicles WHERE id = ?', [$vid]);
    $vehFuel = $veh ? (string)$veh['fuel_type'] : '';
    $sql = 'SELECT * FROM fillups WHERE vehicle_id = ? AND odometer > 0';
    $params = [$vid];
    if ($from !== '' && $to !== '') {
        $sql .= ' AND date >= ? AND date <= ?';
        array_push($params, $from . 'T00:00:00Z', $to . 'T23:59:59Z');
    } elseif ($from !== '') {
        $sql .= ' AND date >= ?';
        $params[] = $from . 'T00:00:00Z';
    }
    $sql .= ' ORDER BY odometer ASC, id ASC';
    $fillups = q_all($sql, $params);
    $totalSpent = 0.0;
    foreach ($fillups as $f) {
        $totalSpent += (float)$f['total_cost'];
    }
    $n = count($fillups);
    $totalDistance = 0.0;
    if ($n > 1) {
        $first = 0.0;
        $last = 0.0;
        foreach ($fillups as $f) {
            $o = (float)$f['odometer'];
            if ($o > 0) {
                if ($first == 0.0) {
                    $first = $o;
                }
                $last = $o;
            }
        }
        if ($first > 0 && $last > $first) {
            $totalDistance = $last - $first;
        }
    }
    // Consumo por combustible: cada serie compara un repostaje con el anterior DEL MISMO combustible
    // (bi-fuel GNC + gasolina: las distancias de una serie no se mezclan con la otra).
    $fuel_of = function (array $f) use ($vehFuel): string {
        $ft = (string)($f['fuel_type'] ?? '');
        if ($ft !== '') {
            return $ft;
        }
        return $vehFuel === 'Bifuel' ? 'CNG' : $vehFuel;
    };
    $groups = [];
    foreach ($fillups as $f) {
        $groups[$fuel_of($f)][] = $f;
    }
    $byFuel = [];
    foreach ($groups as $ft => $list) {
        $m = count($list);
        $gSpent = 0.0;
        foreach ($list as $f) {
            $gSpent += (float)$f['total_cost'];
        }
        $gDist = 0.0;
        $gAmt = 0.0;
        $gAvg = 0.0;
        if ($m > 1) {
            $firstO = (float)$list[0]['odometer'];
            $lastO = (float)$list[$m - 1]['odometer'];
            if ($lastO > $firstO) {
                $gDist = $lastO - $firstO;
            }
            for ($i = 1; $i < $m; $i++) {
                $gAmt += (float)$list[$i]['fuel_amount'];
            }
            if ($gAmt > 0 && $gDist > 0) {
                $gAvg = $gAmt / $gDist * 100.0;
            }
        }
        $byFuel[] = [
            'fuelType' => $ft, 'fillups' => $m, 'totalSpent' => $gSpent, 'totalAmount' => $gAmt,
            'totalDistance' => $gDist, 'avgConsumption' => $gAvg,
        ];
    }
    usort($byFuel, fn($a, $b) => $b['fillups'] <=> $a['fillups']);
    $avg = (count($byFuel) === 1) ? $byFuel[0]['avgConsumption'] : 0.0;
    out([
        'totalFillups' => $n, 'totalSpent' => $totalSpent,
        'avgConsumption' => $avg, 'totalDistance' => $totalDistance,
        'byFuel' => $byFuel,
    ]);
}

function h_vehicle_chart(int $vid): void
{
    $from = (string)($_GET['from'] ?? '');
    $to = (string)($_GET['to'] ?? '');
    $veh = q_one('SELECT fuel_type FROM vehicles WHERE id = ?', [$vid]);
    $vehFuel = $veh ? (string)$veh['fuel_type'] : '';
    $sql = 'SELECT * FROM fillups WHERE vehicle_id = ?';
    $params = [$vid];
    if ($from !== '' && $to !== '') {
        $sql .= ' AND date >= ? AND date <= ?';
        array_push($params, $from . 'T00:00:00Z', $to . 'T23:59:59Z');
    } elseif ($from !== '') {
        $sql .= ' AND date >= ?';
        $params[] = $from . 'T00:00:00Z';
    }
    $sql .= ' ORDER BY date ASC, id ASC';
    $fillups = q_all($sql, $params);
    // Consumo por serie de combustible: se compara con el repostaje anterior del mismo combustible.
    $prevOdo = [];
    $points = [];
    foreach ($fillups as $f) {
        $ft = (string)($f['fuel_type'] ?? '');
        if ($ft === '') {
            $ft = $vehFuel === 'Bifuel' ? 'CNG' : $vehFuel;
        }
        $p = [
            'date' => substr((string)$f['date'], 0, 10),
            'consumption' => 0.0,
            'pricePerUnit' => (float)$f['price_per_unit'],
            'totalCost' => (float)$f['total_cost'],
            'fuelAmount' => (float)$f['fuel_amount'],
            'fuelType' => $ft,
        ];
        if (isset($prevOdo[$ft]) && (int)$f['full_tank'] && !(int)$f['missed_previous']) {
            $dist = (float)$f['odometer'] - $prevOdo[$ft];
            if ($dist > 0) {
                $p['consumption'] = (float)$f['fuel_amount'] / $dist * 100.0;
            }
        }
        if ((float)$f['odometer'] > 0) {
            $prevOdo[$ft] = (float)$f['odometer'];
        }
        $points[] = $p;
    }
    out($points);
}

// ─── gastos ─────────────────────────────────────────────────────────────────
function h_list_expenses(int $vid): void
{
    out(array_map('expense_out', q_all('SELECT * FROM expenses WHERE vehicle_id = ? ORDER BY date DESC, id DESC', [$vid])));
}

function h_create_expense(int $uid, int $vid): void
{
    $in = body();
    $recurring = (bool)($in['recurring'] ?? false);
    $notify = (int)($in['notifyDaysBefore'] ?? 0);
    if ($recurring && $notify === 0) {
        $notify = 7;
    }
    $odo = iset($in, 'odometer') ? fnum($in['odometer']) : null;
    $nextDue = iset($in, 'nextDue') ? norm_iso((string)$in['nextDue']) : null;
    $id = q_insert('INSERT INTO expenses(vehicle_id, date, amount, category, notes, odometer, recurring, interval, next_due, notify_days_before, recurring_active, created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)', [
        $vid, norm_iso((string)($in['date'] ?? now_iso())), fnum($in['amount'] ?? 0),
        trim((string)($in['category'] ?? '')), (string)($in['notes'] ?? ''), $odo,
        $recurring ? 1 : 0, (string)($in['interval'] ?? ''), $nextDue, $notify, 1, now_iso(),
    ]);
    $e = expense_out(q_one('SELECT * FROM expenses WHERE id = ?', [$id]));
    audit_log($uid, 'create', 'expense', $id, $e['category']);
    out($e, 201);
}

function h_update_expense(int $uid, int $id): void
{
    $r = q_one('SELECT * FROM expenses WHERE id = ?', [$id]);
    if (!$r) {
        fail('not found', 404);
    }
    $in = body();
    $odo = iset($in, 'odometer') ? fnum($in['odometer']) : null;
    $nextDue = iset($in, 'nextDue') ? norm_iso((string)$in['nextDue']) : null;
    q_exec('UPDATE expenses SET date = ?, amount = ?, category = ?, notes = ?, interval = ?, next_due = ?, notify_days_before = ?, odometer = ? WHERE id = ?', [
        norm_iso((string)($in['date'] ?? $r['date'])), fnum($in['amount'] ?? 0), trim((string)($in['category'] ?? '')),
        (string)($in['notes'] ?? ''), (string)($in['interval'] ?? $r['interval']), $nextDue,
        (int)($in['notifyDaysBefore'] ?? 0) ?: 7, $odo, $id,
    ]);
    $e = expense_out(q_one('SELECT * FROM expenses WHERE id = ?', [$id]));
    audit_log($uid, 'update', 'expense', $id, $e['category']);
    out($e);
}

function h_delete_expense(int $uid, int $id): void
{
    q_exec('DELETE FROM expenses WHERE id = ?', [$id]);
    delete_attachments_for('expense', [$id]);
    q_exec('DELETE FROM reminders WHERE expense_id = ? AND done = 0', [$id]);
    audit_log($uid, 'delete', 'expense', $id, '');
    http_response_code(204);
    exit;
}

function h_bulk_delete_expenses(int $uid): void
{
    $in = body();
    $ids = array_values(array_map('intval', is_array($in['ids'] ?? null) ? $in['ids'] : []));
    if ($ids) {
        q_exec('DELETE FROM expenses WHERE id IN (' . in_placeholders($ids) . ')', $ids);
        delete_attachments_for('expense', $ids);
    }
    audit_log($uid, 'delete', 'expense', 0, 'bulk: ' . implode(',', $ids));
    out(['deleted' => count($ids)]);
}

function h_confirm_expense(int $uid, int $id): void
{
    $tmpl = q_one('SELECT * FROM expenses WHERE id = ?', [$id]);
    if (!$tmpl) {
        fail('not found', 404);
    }
    $in = body();
    $amount = iset($in, 'amount') ? fnum($in['amount']) : (float)$tmpl['amount'];
    q_insert('INSERT INTO expenses(vehicle_id, date, amount, category, notes, recurring, notify_days_before, recurring_active, created_at) VALUES(?,?,?,?,?,0,7,1,?)', [
        (int)$tmpl['vehicle_id'], now_iso(), $amount, (string)$tmpl['category'], (string)$tmpl['notes'], now_iso(),
    ]);
    $nextDue = $tmpl['next_due'];
    $n = interval_months((string)$tmpl['interval']);
    if ($n > 0 && $nextDue !== null && $nextDue !== '') {
        $nextDue = add_months((string)$nextDue, $n);
    }
    q_exec('UPDATE expenses SET next_due = ?, notified_at = NULL WHERE id = ?', [$nextDue, $id]);
    audit_log($uid, 'confirm', 'expense', $id, (string)$tmpl['category']);
    out(expense_out(q_one('SELECT * FROM expenses WHERE id = ?', [$id])));
}

function h_end_expense(int $uid, int $id): void
{
    $e = q_one('SELECT * FROM expenses WHERE id = ?', [$id]);
    if (!$e) {
        fail('not found', 404);
    }
    q_exec('UPDATE expenses SET recurring_active = 0 WHERE id = ?', [$id]);
    audit_log($uid, 'end', 'expense', $id, (string)$e['category']);
    out(['ok' => true]);
}

// ─── estaciones ─────────────────────────────────────────────────────────────
function h_list_stations(): void
{
    $fuel = (string)($_GET['fuelType'] ?? '');
    if ($fuel !== '') {
        out(array_map('station_out', q_all('SELECT * FROM stations WHERE fuel_type = ? ORDER BY name ASC', [$fuel])));
    }
    out(array_map('station_out', q_all('SELECT * FROM stations ORDER BY name ASC')));
}

function h_create_station(): void
{
    $in = body();
    $name = trim((string)($in['name'] ?? ''));
    $fuel = trim((string)($in['fuelType'] ?? ''));
    $ex = q_one('SELECT * FROM stations WHERE name = ? AND fuel_type = ?', [$name, $fuel]);
    if ($ex) {
        out(station_out($ex));
    }
    $id = q_insert('INSERT INTO stations(name, fuel_type) VALUES(?,?)', [$name, $fuel]);
    out(station_out(q_one('SELECT * FROM stations WHERE id = ?', [$id])), 201);
}

function h_delete_station(int $id): void
{
    q_exec('DELETE FROM stations WHERE id = ?', [$id]);
    http_response_code(204);
    exit;
}

// ─── historial ──────────────────────────────────────────────────────────────
function h_history(): void
{
    $veh = [];
    foreach (q_all('SELECT id, name, color FROM vehicles') as $v) {
        $veh[(int)$v['id']] = $v;
    }
    $items = [];
    foreach (q_all('SELECT * FROM fillups ORDER BY date DESC, id DESC') as $f) {
        $v = $veh[(int)$f['vehicle_id']] ?? ['name' => '', 'color' => ''];
        $items[] = [
            'type' => 'fillup', 'id' => (int)$f['id'], 'vehicleId' => (int)$f['vehicle_id'],
            'vehicleName' => (string)$v['name'], 'vehicleColor' => (string)$v['color'],
            'date' => $f['date'], 'amount' => (float)$f['total_cost'], 'station' => (string)$f['station'],
            'fuelType' => (string)($f['fuel_type'] ?? ''),
            'category' => '', 'pricePerUnit' => (float)$f['price_per_unit'],
            'fuelAmount' => (float)$f['fuel_amount'], 'notes' => (string)$f['notes'],
        ];
    }
    foreach (q_all('SELECT * FROM expenses ORDER BY date DESC, id DESC') as $e) {
        if (!expense_is_payment($e)) {
            continue;
        }
        $v = $veh[(int)$e['vehicle_id']] ?? ['name' => '', 'color' => ''];
        $items[] = [
            'type' => 'expense', 'id' => (int)$e['id'], 'vehicleId' => (int)$e['vehicle_id'],
            'vehicleName' => (string)$v['name'], 'vehicleColor' => (string)$v['color'],
            'date' => $e['date'], 'amount' => (float)$e['amount'], 'station' => '',
            'category' => (string)$e['category'], 'pricePerUnit' => 0.0,
            'fuelAmount' => 0.0, 'notes' => (string)$e['notes'],
        ];
    }
    usort($items, function ($a, $b) {
        return strcmp((string)$b['date'], (string)$a['date']);
    });
    out($items);
}

/** Réplica de Expense.IsPayment() de Go. */
function expense_is_payment(array $e): bool
{
    if (!(int)$e['recurring']) {
        return true;
    }
    if ($e['next_due'] === null || $e['next_due'] === '') {
        return true;
    }
    return (string)$e['next_due'] !== (string)$e['date'];
}

// ─── dashboard ──────────────────────────────────────────────────────────────
function h_dashboard(): void
{
    $from = (string)($_GET['from'] ?? '');
    $to = (string)($_GET['to'] ?? '');
    $bucket = ($_GET['bucket'] ?? '') === 'day' ? '%Y-%m-%d' : '%Y-%m';

    $vehicles = q_all('SELECT * FROM vehicles ORDER BY id ASC');
    $statsIds = [];
    foreach ($vehicles as $v) {
        if ((int)$v['show_in_stats']) {
            $statsIds[] = (int)$v['id'];
        }
    }
    $resp = [
        'totalVehicles' => count($statsIds), 'totalFillups' => 0, 'totalSpent' => 0.0,
        'fuelSpent' => 0.0, 'expenseSpent' => 0.0, 'recurringSpent' => 0.0, 'totalDistance' => 0.0,
        'monthly' => [], 'perVehicle' => [],
    ];
    $fillups = [];
    $expenses = [];
    if ($statsIds) {
        $ph = in_placeholders($statsIds);
        $fsql = 'SELECT * FROM fillups WHERE vehicle_id IN (' . $ph . ')';
        $fpar = $statsIds;
        $esql = 'SELECT * FROM expenses WHERE vehicle_id IN (' . $ph . ')';
        $epar = $statsIds;
        if ($from !== '' && $to !== '') {
            $fsql .= ' AND date >= ? AND date <= ?';
            array_push($fpar, $from . 'T00:00:00Z', $to . 'T23:59:59Z');
            $esql .= ' AND date >= ? AND date <= ?';
            array_push($epar, $from . 'T00:00:00Z', $to . 'T23:59:59Z');
        } elseif ($from !== '') {
            $fsql .= ' AND date >= ?';
            $fpar[] = $from . 'T00:00:00Z';
            $esql .= ' AND date >= ?';
            $epar[] = $from . 'T00:00:00Z';
        }
        $fsql .= ' ORDER BY date DESC, id DESC';
        $esql .= ' ORDER BY date DESC, id DESC';
        $fillups = q_all($fsql, $fpar);
        $allExp = q_all($esql, $epar);
        foreach ($allExp as $e) {
            if (expense_is_payment($e)) {
                $expenses[] = $e;
            }
        }
    }
    $resp['totalFillups'] = count($fillups);

    $monthly = [];
    $vOdoMin = [];
    $vOdoMax = [];
    $mk = function (string $key) use (&$monthly): array {
        if (!isset($monthly[$key])) {
            $monthly[$key] = ['month' => $key, 'totalSpent' => 0.0, 'fuelSpent' => 0.0, 'expenseSpent' => 0.0, 'fillups' => 0, 'liters' => 0.0, 'distance' => 0.0];
        }
        return $monthly[$key];
    };
    foreach ($fillups as $f) {
        $tc = (float)$f['total_cost'];
        $resp['totalSpent'] += $tc;
        $resp['fuelSpent'] += $tc;
        $key = substr((string)$f['date'], 0, 7);
        if ($bucket === '%Y-%m-%d') {
            $key = substr((string)$f['date'], 0, 10);
        }
        if (!isset($monthly[$key])) {
            $monthly[$key] = ['month' => $key, 'totalSpent' => 0.0, 'fuelSpent' => 0.0, 'expenseSpent' => 0.0, 'fillups' => 0, 'liters' => 0.0, 'distance' => 0.0];
        }
        $monthly[$key]['totalSpent'] += $tc;
        $monthly[$key]['fuelSpent'] += $tc;
        $monthly[$key]['fillups']++;
        $monthly[$key]['liters'] += (float)$f['fuel_amount'];
        $odo = (float)$f['odometer'];
        if ($odo > 0) {
            $vid = (int)$f['vehicle_id'];
            if (!isset($vOdoMin[$vid]) || $odo < $vOdoMin[$vid]) {
                $vOdoMin[$vid] = $odo;
            }
            if (!isset($vOdoMax[$vid]) || $odo > $vOdoMax[$vid]) {
                $vOdoMax[$vid] = $odo;
            }
        }
    }
    foreach ($vOdoMax as $vid => $max) {
        $resp['totalDistance'] += $max - ($vOdoMin[$vid] ?? $max);
    }
    foreach ($expenses as $e) {
        $am = (float)$e['amount'];
        $resp['totalSpent'] += $am;
        $resp['expenseSpent'] += $am;
        $key = substr((string)$e['date'], 0, 7);
        if ($bucket === '%Y-%m-%d') {
            $key = substr((string)$e['date'], 0, 10);
        }
        if (!isset($monthly[$key])) {
            $monthly[$key] = ['month' => $key, 'totalSpent' => 0.0, 'fuelSpent' => 0.0, 'expenseSpent' => 0.0, 'fillups' => 0, 'liters' => 0.0, 'distance' => 0.0];
        }
        $monthly[$key]['totalSpent'] += $am;
        $monthly[$key]['expenseSpent'] += $am;
    }
    $rows = array_values($monthly);
    usort($rows, fn($a, $b) => strcmp((string)$b['month'], (string)$a['month']));
    $resp['monthly'] = array_slice($rows, 0, 24);

    foreach ($vehicles as $v) {
        if (!(int)$v['show_in_stats']) {
            continue;
        }
        $vid = (int)$v['id'];
        $vm = [];
        $get = function (string $key) use (&$vm): void {
            if (!isset($vm[$key])) {
                $vm[$key] = ['month' => $key, 'totalSpent' => 0.0, 'fuelSpent' => 0.0, 'expenseSpent' => 0.0, 'fillups' => 0, 'liters' => 0.0, 'distance' => 0.0];
            }
        };
        $vf = [];
        foreach ($fillups as $f) {
            if ((int)$f['vehicle_id'] !== $vid) {
                continue;
            }
            $key = ($bucket === '%Y-%m-%d') ? substr((string)$f['date'], 0, 10) : substr((string)$f['date'], 0, 7);
            $get($key);
            $vm[$key]['totalSpent'] += (float)$f['total_cost'];
            $vm[$key]['fuelSpent'] += (float)$f['total_cost'];
            $vm[$key]['fillups']++;
            if ((float)$f['odometer'] > 0) {
                $vf[] = $f;
            }
        }
        foreach ($expenses as $e) {
            if ((int)$e['vehicle_id'] !== $vid) {
                continue;
            }
            $key = ($bucket === '%Y-%m-%d') ? substr((string)$e['date'], 0, 10) : substr((string)$e['date'], 0, 7);
            $get($key);
            $vm[$key]['totalSpent'] += (float)$e['amount'];
            $vm[$key]['expenseSpent'] += (float)$e['amount'];
        }
        usort($vf, fn($a, $b) => strcmp((string)$a['date'], (string)$b['date']));
        for ($i = 1, $n = count($vf); $i < $n; $i++) {
            $dist = (float)$vf[$i]['odometer'] - (float)$vf[$i - 1]['odometer'];
            if ($dist > 0 && $dist < 100000) {
                $key = ($bucket === '%Y-%m-%d') ? substr((string)$vf[$i]['date'], 0, 10) : substr((string)$vf[$i]['date'], 0, 7);
                $get($key);
                $vm[$key]['distance'] += $dist;
            }
        }
        $list = array_values($vm);
        usort($list, fn($a, $b) => strcmp((string)$b['month'], (string)$a['month']));
        $resp['perVehicle'][] = [
            'vehicleId' => $vid, 'vehicleName' => (string)$v['name'], 'color' => (string)$v['color'], 'monthly' => $list,
        ];
    }
    out($resp);
}

// ─── integración con preciosGNC ─────────────────────────────────────────────
function h_preciosgnc(): void
{
    $path = precios_json_path();
    if ($path === null) {
        out(['ok' => false, 'error' => 'sin datos de preciosGNC', 'gnc' => [], 'gasolina95' => [], 'gasolina95Min' => null]);
    }
    $d = json_decode((string)file_get_contents($path), true);
    if (!is_array($d)) {
        out(['ok' => false, 'error' => 'snapshot de preciosGNC no válido', 'gnc' => [], 'gasolina95' => [], 'gasolina95Min' => null]);
    }
    $parse = function (string $s): float {
        return (float)str_replace(',', '.', trim($s));
    };
    $gnc = [];
    foreach (($d['gnc'] ?? []) as $e) {
        $p = $parse((string)($e['PrecioProducto'] ?? ''));
        if ($p <= 0) {
            continue;
        }
        $gnc[] = [
            'rotulo' => (string)($e['Rótulo'] ?? ''), 'localidad' => (string)($e['Localidad'] ?? ''),
            'direccion' => (string)($e['Dirección'] ?? ''), 'precio' => $p,
            'precioTexto' => (string)($e['PrecioProducto'] ?? ''), 'tipo' => (string)($e['_tipo'] ?? 'GNC'),
            'ideess' => (string)($e['IDEESS'] ?? ''),
        ];
    }
    usort($gnc, fn($a, $b) => $a['precio'] <=> $b['precio']);
    $g95 = [];
    foreach (($d['gas95'] ?? []) as $e) {
        $p = $parse((string)($e['PrecioProducto'] ?? ''));
        if ($p <= 0) {
            continue;
        }
        $g95[] = [
            'rotulo' => (string)($e['Rótulo'] ?? ''), 'localidad' => (string)($e['Localidad'] ?? ''),
            'direccion' => (string)($e['Dirección'] ?? ''), 'precio' => $p,
            'precioTexto' => (string)($e['PrecioProducto'] ?? ''),
            'municipio' => (string)($e['Municipio'] ?? ''), 'idMunicipio' => (string)($e['IDMunicipio'] ?? ''),
            'ideess' => (string)($e['IDEESS'] ?? ''),
        ];
    }
    usort($g95, fn($a, $b) => $a['precio'] <=> $b['precio']);
    $min = $g95[0] ?? null;
    // Gasolina 95 más barata del municipio de Elche (Elche/Elx, IDMunicipio 203)
    $elche = null;
    foreach ($g95 as $g) {
        $esElche = $g['idMunicipio'] === '203'
            || str_contains(mb_strtoupper($g['localidad']), 'ELCHE')
            || str_contains(mb_strtoupper($g['municipio']), 'ELCHE');
        if ($esElche) {
            $elche = $g;
            break;
        }
    }
    // HAM Crevillente: primera entrada GNC de HAM en Crevillent (o None)
    $ham = null;
    foreach ($gnc as $g) {
        $l = mb_strtolower($g['localidad']);
        if (preg_match('/\bham\b/i', $g['rotulo']) && str_contains($l, 'crevill')) {
            $ham = $g;
            break;
        }
    }
    $pick = fn(?array $x): ?array => $x ? [
        'precio' => $x['precio'], 'precioTexto' => $x['precioTexto'], 'localidad' => $x['localidad'],
        'rotulo' => $x['rotulo'], 'direccion' => $x['direccion'],
        'ideess' => $x['ideess'] ?? '',
    ] : null;
    out([
        'ok' => (bool)($d['ok'] ?? false),
        'generado' => $d['generado'] ?? null,
        'datosActualizados' => $d['datos_actualizados'] ?? null,
        'fuentes' => $d['fuentes'] ?? [],
        'gnc' => $gnc,
        'hamCrevillente' => $pick($ham),
        'gasolina95Min' => $pick($min),
        'gasolina95Elche' => $pick($elche),
        'gasolina95' => array_slice($g95, 0, 60),
    ]);
}
