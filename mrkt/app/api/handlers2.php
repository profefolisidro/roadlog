<?php
/**
 * Roadlog PHP · handlers (parte 2): recordatorios, próximos vencimientos,
 * adjuntos, notificaciones, auditoría, copia/restauración, CSV, importación,
 * autobackup y stubs de EVCC/passkeys.
 */
declare(strict_types=1);

// ─── odómetro actual ────────────────────────────────────────────────────────
function current_odometer(int $vid): float
{
    $a = (float)q_val('SELECT COALESCE(MAX(odometer),0) FROM fillups WHERE vehicle_id = ?', [$vid]);
    $b = (float)q_val('SELECT COALESCE(MAX(odometer),0) FROM expenses WHERE vehicle_id = ? AND odometer IS NOT NULL', [$vid]);
    return max($a, $b);
}

function km_window(array $r): float
{
    $w = (float)$r['notify_km_before'];
    return $w > 0 ? $w : 1000.0;
}

/** @return array{0:bool,1:float,2:float} [due, kmLeft, currentOdometer] */
function reminder_due_by_km(array $r): array
{
    if ($r['due_odometer'] === null) {
        return [false, 0.0, 0.0];
    }
    $cur = current_odometer((int)$r['vehicle_id']);
    if ($cur <= 0) {
        return [false, 0.0, 0.0];
    }
    $left = (float)$r['due_odometer'] - $cur;
    return [$left <= km_window($r), $left, $cur];
}

// ─── recordatorios ──────────────────────────────────────────────────────────
function h_list_reminders(int $vid): void
{
    out(array_map('reminder_out', q_all('SELECT * FROM reminders WHERE vehicle_id = ? ORDER BY done ASC, due_date ASC, id ASC', [$vid])));
}

function h_create_reminder(int $uid, int $vid): void
{
    $in = body();
    $id = q_insert('INSERT INTO reminders(vehicle_id, title, due_date, due_odometer, expense_id, notify_km_before, repeat_months, repeat_km, notify_days_before, notes, done, done_date, created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)', [
        $vid, trim((string)($in['title'] ?? '')),
        iset($in, 'dueDate') ? norm_iso((string)$in['dueDate']) : null,
        iset($in, 'dueOdometer') ? fnum($in['dueOdometer']) : null,
        iset($in, 'expenseId') ? (int)$in['expenseId'] : null,
        fnum($in['notifyKmBefore'] ?? 0), (int)($in['repeatMonths'] ?? 0), fnum($in['repeatKm'] ?? 0),
        (int)($in['notifyDaysBefore'] ?? 0) ?: 7, (string)($in['notes'] ?? ''),
        (bool)($in['done'] ?? false) ? 1 : 0,
        iset($in, 'doneDate') ? norm_iso((string)$in['doneDate']) : null, now_iso(),
    ]);
    $r = reminder_out(q_one('SELECT * FROM reminders WHERE id = ?', [$id]));
    audit_log($uid, 'create', 'reminder', $id, $r['title']);
    out($r, 201);
}

function h_update_reminder(int $uid, int $id): void
{
    $r = q_one('SELECT * FROM reminders WHERE id = ?', [$id]);
    if (!$r) {
        fail('not found', 404);
    }
    $in = body();
    q_exec('UPDATE reminders SET title = ?, due_date = ?, due_odometer = ?, repeat_months = ?, repeat_km = ?, notes = ?, notify_km_before = ?, notified_at = NULL WHERE id = ?', [
        trim((string)($in['title'] ?? '')), iset($in, 'dueDate') ? norm_iso((string)$in['dueDate']) : null,
        iset($in, 'dueOdometer') ? fnum($in['dueOdometer']) : null, (int)($in['repeatMonths'] ?? 0),
        fnum($in['repeatKm'] ?? 0), (string)($in['notes'] ?? ''), fnum($in['notifyKmBefore'] ?? 0), $id,
    ]);
    $r = reminder_out(q_one('SELECT * FROM reminders WHERE id = ?', [$id]));
    audit_log($uid, 'update', 'reminder', $id, $r['title']);
    out($r);
}

function h_delete_reminder(int $uid, int $id): void
{
    q_exec('DELETE FROM reminders WHERE id = ?', [$id]);
    audit_log($uid, 'delete', 'reminder', $id, '');
    http_response_code(204);
    exit;
}

function h_reminder_done(int $uid, int $id): void
{
    $r = q_one('SELECT * FROM reminders WHERE id = ?', [$id]);
    if (!$r) {
        fail('not found', 404);
    }
    $now = now_iso();
    q_exec('UPDATE reminders SET done = 1, done_date = ? WHERE id = ?', [$now, $id]);
    $next = ($_GET['next'] ?? '') !== 'false';
    $rm = (int)$r['repeat_months'];
    $rk = (float)$r['repeat_km'];
    if ($next && ($rm > 0 || $rk > 0)) {
        $dueDate = null;
        $dueOdo = null;
        if ($rm > 0) {
            $dueDate = add_months($now, $rm);
        }
        if ($rk > 0) {
            $base = current_odometer((int)$r['vehicle_id']);
            if ($base <= 0 && $r['due_odometer'] !== null) {
                $base = (float)$r['due_odometer'];
            }
            if ($base > 0) {
                $dueOdo = $base + $rk;
            }
        }
        q_insert('INSERT INTO reminders(vehicle_id, title, due_date, due_odometer, notify_km_before, repeat_months, repeat_km, notify_days_before, notes, done, created_at) VALUES(?,?,?,?,?,?,?,?,?,0,?)', [
            (int)$r['vehicle_id'], (string)$r['title'], $dueDate, $dueOdo, (float)$r['notify_km_before'],
            $rm, $rk, (int)$r['notify_days_before'], (string)$r['notes'], $now,
        ]);
    }
    audit_log($uid, 'done', 'reminder', $id, (string)$r['title']);
    out(['ok' => true]);
}

// ─── próximos vencimientos ──────────────────────────────────────────────────
function h_due_soon(): void
{
    $now = time();
    $soon = $now + 30 * 86400;
    $vnames = [];
    foreach (q_all('SELECT id, name FROM vehicles') as $v) {
        $vnames[(int)$v['id']] = (string)$v['name'];
    }
    $reminders = [];
    foreach (q_all('SELECT * FROM reminders WHERE done = 0 ORDER BY due_date ASC, id ASC') as $r) {
        $byDate = $r['due_date'] !== null && $r['due_date'] !== '' && (strtotime((string)$r['due_date']) ?: 0) <= $soon;
        [$byKm, $left, $cur] = reminder_due_by_km($r);
        if (!$byDate && !$byKm) {
            continue;
        }
        $item = reminder_out($r);
        $item['vehicleName'] = $vnames[(int)$r['vehicle_id']] ?? '';
        if ($r['due_odometer'] !== null && $cur > 0) {
            $item['kmLeft'] = $left;
            $item['currentOdometer'] = $cur;
        }
        $reminders[] = $item;
    }
    $expenses = [];
    foreach (q_all('SELECT * FROM expenses WHERE recurring = 1 AND recurring_active = 1') as $e) {
        if ($e['next_due'] === null || $e['next_due'] === '') {
            continue;
        }
        if ((strtotime((string)$e['next_due']) ?: 0) > $soon) {
            continue;
        }
        $item = expense_out($e);
        $item['vehicleName'] = $vnames[(int)$e['vehicle_id']] ?? '';
        $expenses[] = $item;
    }
    out(['reminders' => $reminders, 'expenses' => $expenses]);
}

// ─── adjuntos (recibos) ─────────────────────────────────────────────────────
function attachment_path(int $id): string
{
    return attachments_dir() . '/' . $id;
}

function h_list_attachments(): void
{
    $type = (string)($_GET['type'] ?? '');
    $id = (int)($_GET['id'] ?? 0);
    out(array_map('attachment_out', q_all('SELECT * FROM attachments WHERE owner_type = ? AND owner_id = ? ORDER BY created_at ASC, id ASC', [$type, $id])));
}

function h_attachment_counts(): void
{
    $out = ['fillup' => new stdClass(), 'expense' => new stdClass()];
    $rows = q_all('SELECT owner_type, owner_id, COUNT(*) AS n FROM attachments GROUP BY owner_type, owner_id');
    $acc = ['fillup' => [], 'expense' => []];
    foreach ($rows as $r) {
        $t = (string)$r['owner_type'];
        $acc[$t][(string)(int)$r['owner_id']] = (int)$r['n'];
    }
    out(['fillup' => $acc['fillup'] ?: new stdClass(), 'expense' => $acc['expense'] ?: new stdClass()]);
}

function h_upload_attachment(int $uid): void
{
    $type = (string)($_GET['type'] ?? '');
    $id = (int)($_GET['id'] ?? 0);
    $ok = false;
    if ($type === 'fillup') {
        $ok = q_one('SELECT id FROM fillups WHERE id = ?', [$id]) !== null;
    } elseif ($type === 'expense') {
        $ok = q_one('SELECT id FROM expenses WHERE id = ?', [$id]) !== null;
    }
    if (!$ok) {
        fail('unknown fill-up or expense');
    }
    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        fail('no file uploaded');
    }
    $tmp = $_FILES['file']['tmp_name'];
    $name = basename((string)$_FILES['file']['name']);
    if (strlen($name) > 120) {
        $name = substr($name, -120);
    }
    $size = (int)filesize($tmp);
    if ($size > MAX_ATTACHMENT_BYTES) {
        fail('file too large (max 10 MB)');
    }
    $fino = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string)$fino->file($tmp);
    if (!in_array($mime, ALLOWED_ATTACHMENT_TYPES, true)) {
        fail('only photos (JPEG, PNG, WebP, HEIC) and PDF are accepted');
    }
    $rowId = q_insert('INSERT INTO attachments(owner_type, owner_id, filename, mime, size, created_at) VALUES(?,?,?,?,?,?)',
        [$type, $id, $name, $mime, $size, now_iso()]);
    $dest = attachment_path($rowId);
    if (!@copy($tmp, $dest)) {
        q_exec('DELETE FROM attachments WHERE id = ?', [$rowId]);
        fail('could not store file', 500);
    }
    @chmod($dest, 0644);
    audit_log($uid, 'create', 'attachment', $rowId, $type . ' ' . $id . ': ' . $name);
    out(attachment_out(q_one('SELECT * FROM attachments WHERE id = ?', [$rowId])), 201);
}

function h_get_attachment_file(int $id): void
{
    $row = q_one('SELECT * FROM attachments WHERE id = ?', [$id]);
    if (!$row) {
        fail('not found', 404);
    }
    $path = attachment_path($id);
    if (!is_file($path)) {
        fail('not found', 404);
    }
    $fname = str_replace('"', '', (string)$row['filename']);
    header('Content-Type: ' . $row['mime']);
    header('Content-Disposition: inline; filename="' . $fname . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=86400');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

function h_delete_attachment(int $uid, int $id): void
{
    $row = q_one('SELECT * FROM attachments WHERE id = ?', [$id]);
    if (!$row) {
        fail('not found', 404);
    }
    @unlink(attachment_path($id));
    q_exec('DELETE FROM attachments WHERE id = ?', [$id]);
    audit_log($uid, 'delete', 'attachment', $id, (string)$row['filename']);
    http_response_code(204);
    exit;
}

// ─── notificaciones (config) ────────────────────────────────────────────────
function notification_out(array $r): array
{
    return ['id' => (int)$r['id'], 'type' => (string)$r['type'], 'enabled' => (bool)(int)$r['enabled'], 'config' => (string)$r['config']];
}

function h_list_notifications(): void
{
    out(array_map('notification_out', q_all('SELECT * FROM notification_configs ORDER BY id ASC')));
}

function h_create_notification(): void
{
    $in = body();
    $id = q_insert('INSERT INTO notification_configs(type, enabled, config) VALUES(?,?,?)', [
        (string)($in['type'] ?? ''), (bool)($in['enabled'] ?? false) ? 1 : 0, (string)($in['config'] ?? ''),
    ]);
    out(notification_out(q_one('SELECT * FROM notification_configs WHERE id = ?', [$id])), 201);
}

function h_update_notification(int $id): void
{
    $r = q_one('SELECT * FROM notification_configs WHERE id = ?', [$id]);
    if (!$r) {
        fail('not found', 404);
    }
    $in = body();
    q_exec('UPDATE notification_configs SET type = ?, enabled = ?, config = ? WHERE id = ?', [
        (string)($in['type'] ?? ''), (bool)($in['enabled'] ?? false) ? 1 : 0, (string)($in['config'] ?? ''), $id,
    ]);
    out(notification_out(q_one('SELECT * FROM notification_configs WHERE id = ?', [$id])));
}

function h_delete_notification(int $id): void
{
    q_exec('DELETE FROM notification_configs WHERE id = ?', [$id]);
    http_response_code(204);
    exit;
}

function send_http_post(string $url, array $payload): void
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);
    curl_exec($ch);
    curl_close($ch);
}

function h_test_notification(): void
{
    $in = body();
    $type = (string)($in['type'] ?? '');
    $cfg = json_decode((string)($in['config'] ?? '{}'), true) ?: [];
    if ($type === 'pushover' && !empty($cfg['token']) && !empty($cfg['user'])) {
        send_http_post('https://api.pushover.net/1/messages.json', ['token' => $cfg['token'], 'user' => $cfg['user'], 'title' => '🚗 Roadlog Test', 'message' => 'Notifications are working!']);
    } elseif ($type === 'webhook' && !empty($cfg['url'])) {
        send_http_post((string)$cfg['url'], ['title' => '🚗 Roadlog Test', 'message' => 'Notifications are working!']);
    }
    out(['ok' => true]);
}

// ─── auditoría ──────────────────────────────────────────────────────────────
function h_audit(): void
{
    $limit = max(1, min(500, (int)($_GET['limit'] ?? 50)));
    $offset = max(0, (int)($_GET['offset'] ?? 0));
    $total = (int)q_val('SELECT COUNT(*) FROM audit_entries');
    $entries = q_all('SELECT * FROM audit_entries ORDER BY created_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset);
    $users = [];
    foreach (q_all('SELECT id, name FROM users') as $u) {
        $users[(int)$u['id']] = (string)$u['name'];
    }
    $veh = [];
    foreach (q_all('SELECT id, name FROM vehicles') as $v) {
        $veh[(int)$v['id']] = (string)$v['name'];
    }
    $out = [];
    foreach ($entries as $e) {
        $vid = 0;
        $t = (string)$e['entity_type'];
        if ($t === 'fillup') {
            $vid = (int)q_val('SELECT vehicle_id FROM fillups WHERE id = ?', [(int)$e['entity_id']]);
        } elseif ($t === 'expense') {
            $vid = (int)q_val('SELECT vehicle_id FROM expenses WHERE id = ?', [(int)$e['entity_id']]);
        } elseif ($t === 'reminder') {
            $vid = (int)q_val('SELECT vehicle_id FROM reminders WHERE id = ?', [(int)$e['entity_id']]);
        } elseif ($t === 'vehicle') {
            $vid = (int)$e['entity_id'];
        }
        $out[] = [
            'id' => (int)$e['id'], 'userId' => (int)$e['user_id'], 'action' => (string)$e['action'],
            'entityType' => $t, 'entityId' => (int)$e['entity_id'], 'details' => (string)$e['details'],
            'ip' => (string)$e['ip'], 'createdAt' => (string)$e['created_at'],
            'userName' => $users[(int)$e['user_id']] ?? '', 'vehicleName' => $veh[$vid] ?? '',
        ];
    }
    out(['entries' => $out, 'total' => $total]);
}

// ─── copia de seguridad / restauración / CSV ────────────────────────────────
function pref_rows_out(): array
{
    return array_map(fn($r) => ['id' => (int)$r['id'], 'key' => (string)$r['key'], 'value' => (string)$r['value']],
        q_all('SELECT * FROM user_preferences ORDER BY id ASC'));
}

function backup_payload(): array
{
    return [
        'exportedAt' => now_iso(),
        'users' => array_map('user_out', q_all('SELECT * FROM users ORDER BY id ASC')),
        'vehicles' => array_map('vehicle_out', q_all('SELECT * FROM vehicles ORDER BY id ASC')),
        'fillups' => array_map('fillup_out', q_all('SELECT * FROM fillups ORDER BY id ASC')),
        'expenses' => array_map('expense_out', q_all('SELECT * FROM expenses ORDER BY id ASC')),
        'settings' => pref_rows_out(),
    ];
}

function h_backup(): void
{
    $data = backup_payload();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename=roadlog-backup-' . gmdate('Y-m-d') . '.json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function h_restore(): void
{
    $data = body();
    if (!$data || !isset($data['vehicles'])) {
        fail('invalid backup');
    }
    $pdo = db();
    $pdo->beginTransaction();
    q_exec('DELETE FROM fillups');
    q_exec('DELETE FROM expenses');
    q_exec('DELETE FROM vehicles');
    q_exec('DELETE FROM user_preferences');
    foreach (($data['vehicles'] ?? []) as $v) {
        q_insert('INSERT INTO vehicles(id, name, make, model, year, plate, fuel_type, color, active, show_in_stats, user_id, created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)', [
            (int)($v['id'] ?? 0) ?: null, (string)($v['name'] ?? ''), (string)($v['make'] ?? ''), (string)($v['model'] ?? ''),
            (int)($v['year'] ?? 0), (string)($v['plate'] ?? ''), (string)($v['fuelType'] ?? ''), (string)($v['color'] ?? ''),
            ($v['active'] ?? true) ? 1 : 0, ($v['showInStats'] ?? true) ? 1 : 0, (int)($v['userId'] ?? 0),
            norm_iso((string)($v['createdAt'] ?? now_iso())),
        ]);
    }
    foreach (($data['fillups'] ?? []) as $f) {
        q_insert('INSERT INTO fillups(id, vehicle_id, date, odometer, fuel_amount, price_per_unit, total_cost, full_tank, missed_previous, fuel_type, station, notes, created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)', [
            (int)($f['id'] ?? 0) ?: null, (int)($f['vehicleId'] ?? 0), norm_iso((string)($f['date'] ?? now_iso())),
            fnum($f['odometer'] ?? 0), fnum($f['fuelAmount'] ?? 0), fnum($f['pricePerUnit'] ?? 0), fnum($f['totalCost'] ?? 0),
            ($f['fullTank'] ?? false) ? 1 : 0, ($f['missedPrevious'] ?? false) ? 1 : 0,
            trim((string)($f['fuelType'] ?? '')),
            (string)($f['station'] ?? ''), (string)($f['notes'] ?? ''), norm_iso((string)($f['createdAt'] ?? now_iso())),
        ]);
    }
    foreach (($data['expenses'] ?? []) as $e) {
        q_insert('INSERT INTO expenses(id, vehicle_id, date, amount, category, notes, odometer, recurring, interval, next_due, notify_days_before, recurring_active, notified_at, created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
            (int)($e['id'] ?? 0) ?: null, (int)($e['vehicleId'] ?? 0), norm_iso((string)($e['date'] ?? now_iso())),
            fnum($e['amount'] ?? 0), (string)($e['category'] ?? ''), (string)($e['notes'] ?? ''),
            isset($e['odometer']) && $e['odometer'] !== null ? fnum($e['odometer']) : null,
            ($e['recurring'] ?? false) ? 1 : 0, (string)($e['interval'] ?? ''),
            isset($e['nextDue']) && $e['nextDue'] ? norm_iso((string)$e['nextDue']) : null,
            (int)($e['notifyDaysBefore'] ?? 7) ?: 7, ($e['recurringActive'] ?? true) ? 1 : 0,
            isset($e['notifiedAt']) && $e['notifiedAt'] ? norm_iso((string)$e['notifiedAt']) : null,
            norm_iso((string)($e['createdAt'] ?? now_iso())),
        ]);
    }
    foreach (($data['settings'] ?? []) as $s) {
        if (isset($s['key'])) {
            q_exec('INSERT INTO user_preferences("key", value) VALUES(?,?) ON CONFLICT("key") DO UPDATE SET value = excluded.value',
                [(string)$s['key'], (string)($s['value'] ?? '')]);
        }
    }
    $pdo->commit();
    out(['restored' => true, 'vehicles' => count($data['vehicles'] ?? []), 'fillups' => count($data['fillups'] ?? []), 'expenses' => count($data['expenses'] ?? [])]);
}

function csv_escape(string $s): string
{
    if (strpbrk($s, ",\"\n\r") !== false) {
        return '"' . str_replace('"', '""', $s) . '"';
    }
    return $s;
}

function slugify(string $s): string
{
    return str_replace(' ', '-', mb_strtolower($s));
}

function h_export_vehicle_csv(int $vid): void
{
    $v = q_one('SELECT * FROM vehicles WHERE id = ?', [$vid]);
    if (!$v) {
        fail('not found', 404);
    }
    $out = "Date,Odometer (km),Fuel Amount (L),Price per Unit,Total Cost,Station,Full Tank,Notes\n";
    foreach (q_all('SELECT * FROM fillups WHERE vehicle_id = ? ORDER BY date ASC, id ASC', [$vid]) as $f) {
        $out .= sprintf("%s,%.0f,%.2f,%.3f,%.2f,%s,%s,%s\n",
            substr((string)$f['date'], 0, 10), (float)$f['odometer'], (float)$f['fuel_amount'],
            (float)$f['price_per_unit'], (float)$f['total_cost'], csv_escape((string)$f['station']),
            (int)$f['full_tank'] ? 'true' : 'false', csv_escape((string)$f['notes']));
    }
    $filename = 'roadlog-' . slugify((string)$v['name']) . '-' . gmdate('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=' . $filename);
    echo $out;
    exit;
}

function h_export_expenses_csv(int $vid): void
{
    $v = q_one('SELECT * FROM vehicles WHERE id = ?', [$vid]);
    if (!$v) {
        fail('not found', 404);
    }
    $out = "Date,Amount,Category,Notes,Odometer\n";
    foreach (q_all('SELECT * FROM expenses WHERE vehicle_id = ? ORDER BY date ASC, id ASC', [$vid]) as $e) {
        $odo = $e['odometer'] !== null ? sprintf('%.0f', (float)$e['odometer']) : '';
        $out .= sprintf("%s,%.2f,%s,%s,%s\n", substr((string)$e['date'], 0, 10), (float)$e['amount'],
            csv_escape((string)$e['category']), csv_escape((string)$e['notes']), $odo);
    }
    $filename = 'roadlog-expenses-' . slugify((string)$v['name']) . '-' . gmdate('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=' . $filename);
    echo $out;
    exit;
}

// ─── importación CSV ────────────────────────────────────────────────────────
function parse_import_float(string $s): float
{
    $s = trim($s);
    $s = preg_replace('/\s*(kwh|lt|ltr|litre|liter|gal|gallon|kg|km|mi|mph|l|€|\$|£|czk|pln|sek|nok|dkk|huf|chf)\s*/iu', '', $s);
    $s = str_replace(',', '.', (string)$s);
    $s = str_replace(["\u{00a0}", ' '], '', (string)$s);
    return (float)$s;
}

/** Convierte los formatos Go que manda el frontend a formatos DateTime de PHP. */
function go_date_format_to_php(string $f): string
{
    $map = [
        '2006-01-02' => 'Y-m-d', '02/01/2006' => 'd/m/Y', '01/02/2006' => 'm/d/Y',
        '02.01.2006' => 'd.m.Y', '2.1.2006' => 'j.n.Y', 'Jan 2, 2006' => 'M j, Y',
        '2006-01-02 15:04' => 'Y-m-d H:i', '2006/01/02' => 'Y/m/d',
    ];
    return $map[$f] ?? 'Y-m-d';
}

function parse_import_date(string $s, string $format): ?string
{
    $s = trim($s);
    $cands = [go_date_format_to_php($format), 'Y-m-d', 'd/m/Y', 'm/d/Y', 'Y-m-d H:i', 'd.m.Y', 'j.n.Y', 'Y/m/d', 'M j, Y'];
    foreach (array_unique($cands) as $fmt) {
        $d = DateTimeImmutable::createFromFormat('!' . $fmt, $s, new DateTimeZone('UTC'));
        $err = DateTimeImmutable::getLastErrors();
        if ($d !== false && ($err === false || ($err['warning_count'] === 0 && $err['error_count'] === 0))) {
            return $d->format('Y-m-d\TH:i:s.000\Z');
        }
    }
    try {
        $d = new DateTimeImmutable($s, new DateTimeZone('UTC'));
        return $d->format('Y-m-d\TH:i:s.000\Z');
    } catch (Exception $e) {
        return null;
    }
}

function h_import_parse(): void
{
    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        fail('no file uploaded');
    }
    $fh = fopen($_FILES['file']['tmp_name'], 'r');
    if (!$fh) {
        fail('failed to read CSV');
    }
    $headers = fgetcsv($fh, 0, ',', '"', '');
    if ($headers === false) {
        fclose($fh);
        fail('failed to read CSV');
    }
    $headers = array_map(fn($h) => trim((string)$h, " \t\n\r\0\x0B\xEF\xBB\xBF"), $headers);
    $preview = [];
    for ($i = 0; $i < 5; $i++) {
        $row = fgetcsv($fh, 0, ',', '"', '');
        if ($row === false) {
            break;
        }
        $preview[] = array_map(fn($c) => (string)$c, $row);
    }
    fclose($fh);
    out(['headers' => $headers, 'preview' => $preview]);
}

function h_import_fillups(int $uid): void
{
    $in = body();
    $vid = (int)($in['vehicleId'] ?? 0);
    $mapping = is_array($in['mapping'] ?? null) ? $in['mapping'] : [];
    $rows = is_array($in['data'] ?? null) ? $in['data'] : [];
    $clearFirst = (bool)($in['clearFirst'] ?? false);
    $dateFormat = (string)($in['dateFormat'] ?? '2006-01-02');
    if ($clearFirst) {
        q_exec('DELETE FROM fillups WHERE vehicle_id = ?', [$vid]);
    }
    $imported = 0;
    $errors = [];
    foreach ($rows as $i => $row) {
        if (!isset($mapping['date']) || !array_key_exists($mapping['date'], $row)) {
            continue;
        }
        $date = parse_import_date((string)$row[$mapping['date']], $dateFormat);
        if ($date === null) {
            $errors[] = 'row ' . ($i + 1) . ": invalid date '" . $row[$mapping['date']] . "'";
            continue;
        }
        if (!isset($mapping['fuelAmount']) || !array_key_exists($mapping['fuelAmount'], $row)) {
            continue;
        }
        $fuel = parse_import_float((string)$row[$mapping['fuelAmount']]);
        if ($fuel == 0.0) {
            continue;
        }
        $odo = isset($mapping['odometer']) ? parse_import_float((string)($row[$mapping['odometer']] ?? 0)) : 0.0;
        $price = isset($mapping['pricePerUnit']) ? parse_import_float((string)($row[$mapping['pricePerUnit']] ?? 0)) : 0.0;
        $total = isset($mapping['totalCost']) ? parse_import_float((string)($row[$mapping['totalCost']] ?? 0)) : 0.0;
        $station = isset($mapping['station']) ? trim((string)($row[$mapping['station']] ?? '')) : '';
        $notes = isset($mapping['notes']) ? trim((string)($row[$mapping['notes']] ?? '')) : '';
        $full = false;
        if (isset($mapping['fullTank'])) {
            $v = strtolower(trim((string)($row[$mapping['fullTank']] ?? '')));
            $full = in_array($v, ['1', 'true', 'yes', 'full'], true);
        }
        if ($total == 0.0 && $fuel > 0 && $price > 0) {
            $total = $fuel * $price;
        }
        if (!$clearFirst) {
            $ex = q_one('SELECT id FROM fillups WHERE vehicle_id = ? AND date = ? AND odometer = ?', [$vid, $date, $odo]);
            if ($ex) {
                continue;
            }
        }
        q_insert('INSERT INTO fillups(vehicle_id, date, odometer, fuel_amount, price_per_unit, total_cost, full_tank, missed_previous, station, notes, created_at) VALUES(?,?,?,?,?,?,?,0,?,?,?)', [
            $vid, $date, $odo, $fuel, $price, $total, $full ? 1 : 0, $station, $notes, now_iso(),
        ]);
        $imported++;
    }
    audit_log($uid, 'import', 'fillup', $vid, "$imported");
    out(['imported' => $imported, 'errors' => $errors]);
}

function h_import_expenses(int $uid): void
{
    $in = body();
    $vid = (int)($in['vehicleId'] ?? 0);
    $mapping = is_array($in['mapping'] ?? null) ? $in['mapping'] : [];
    $rows = is_array($in['data'] ?? null) ? $in['data'] : [];
    $clearFirst = (bool)($in['clearFirst'] ?? false);
    $dateFormat = (string)($in['dateFormat'] ?? '2006-01-02');
    if ($clearFirst) {
        q_exec('DELETE FROM expenses WHERE vehicle_id = ?', [$vid]);
    }
    $imported = 0;
    $errors = [];
    foreach ($rows as $i => $row) {
        if (!isset($mapping['date']) || !array_key_exists($mapping['date'], $row)) {
            continue;
        }
        $date = parse_import_date((string)$row[$mapping['date']], $dateFormat);
        if ($date === null) {
            $errors[] = 'row ' . ($i + 1) . ": invalid date '" . $row[$mapping['date']] . "'";
            continue;
        }
        if (!isset($mapping['amount']) || !array_key_exists($mapping['amount'], $row)) {
            continue;
        }
        $amount = parse_import_float((string)$row[$mapping['amount']]);
        if ($amount == 0.0) {
            continue;
        }
        $category = isset($mapping['category']) ? trim((string)($row[$mapping['category']] ?? '')) : '';
        $notes = isset($mapping['notes']) ? trim((string)($row[$mapping['notes']] ?? '')) : '';
        $odo = null;
        if (isset($mapping['odometer'])) {
            $v = parse_import_float((string)($row[$mapping['odometer']] ?? ''));
            if ($v > 0) {
                $odo = $v;
            }
        }
        if (!$clearFirst) {
            $ex = q_one('SELECT id FROM expenses WHERE vehicle_id = ? AND date = ? AND amount = ?', [$vid, $date, $amount]);
            if ($ex) {
                continue;
            }
        }
        q_insert('INSERT INTO expenses(vehicle_id, date, amount, category, notes, odometer, recurring, recurring_active, created_at) VALUES(?,?,?,?,?,?,0,1,?)', [
            $vid, $date, $amount, $category, $notes, $odo, now_iso(),
        ]);
        $imported++;
    }
    audit_log($uid, 'import', 'expense', $vid, "$imported");
    out(['imported' => $imported, 'errors' => $errors]);
}

// ─── auto-backup ────────────────────────────────────────────────────────────
function autobackup_out(?array $r): array
{
    $base = [
        'id' => 0, 'enabled' => false, 'type' => 'webdav', 'schedule' => 'daily', 'time' => '03:00',
        'weekday' => 1, 'dayOfMonth' => 1, 'retain' => 7, 'url' => '', 'username' => '', 'password' => '',
        'path' => '', 'lastRun' => null, 'lastStatus' => '',
    ];
    if (!$r) {
        return $base;
    }
    $base['id'] = (int)$r['id'];
    $base['enabled'] = (bool)(int)$r['enabled'];
    $base['type'] = (string)$r['type'] ?: 'webdav';
    $base['schedule'] = (string)$r['schedule'] ?: 'daily';
    $base['time'] = (string)$r['time'] ?: '03:00';
    $base['weekday'] = (int)$r['weekday'];
    $base['dayOfMonth'] = (int)$r['day_of_month'];
    $base['retain'] = (int)$r['retain'];
    $base['url'] = (string)$r['url'];
    $base['username'] = (string)$r['username'];
    $base['password'] = (string)$r['password'];
    $base['path'] = (string)$r['path'];
    $base['lastRun'] = $r['last_run'] ?: null;
    $base['lastStatus'] = (string)$r['last_status'];
    return $base;
}

function h_get_autobackup(): void
{
    out(autobackup_out(q_one('SELECT * FROM backup_configs WHERE id = 1')));
}

function h_put_autobackup(): void
{
    $in = body();
    $cur = q_one('SELECT * FROM backup_configs WHERE id = 1');
    $vals = [
        'enabled' => (bool)($in['enabled'] ?? false) ? 1 : 0, 'type' => (string)($in['type'] ?? 'webdav'),
        'schedule' => (string)($in['schedule'] ?? 'daily'), 'time' => (string)($in['time'] ?? '03:00'),
        'weekday' => (int)($in['weekday'] ?? 0), 'day_of_month' => (int)($in['dayOfMonth'] ?? 1),
        'retain' => (int)($in['retain'] ?? 7), 'url' => (string)($in['url'] ?? ''),
        'username' => (string)($in['username'] ?? ''), 'password' => (string)($in['password'] ?? ''),
        'path' => (string)($in['path'] ?? ''),
    ];
    if ($cur) {
        q_exec('UPDATE backup_configs SET enabled=?, type=?, schedule=?, time=?, weekday=?, day_of_month=?, retain=?, url=?, username=?, password=?, path=? WHERE id = 1',
            array_merge(array_values($vals), []));
    } else {
        q_insert('INSERT INTO backup_configs(id, enabled, type, schedule, time, weekday, day_of_month, retain, url, username, password, path) VALUES(1,?,?,?,?,?,?,?,?,?,?,?)', array_values($vals));
    }
    out(autobackup_out(q_one('SELECT * FROM backup_configs WHERE id = 1')));
}

function h_trigger_autobackup(): void
{
    $dir = data_path('backups');
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $file = $dir . '/roadlog-backup-' . gmdate('Y-m-d-His') . '.json';
    file_put_contents($file, json_encode(backup_payload(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $now = now_iso();
    if (q_one('SELECT id FROM backup_configs WHERE id = 1')) {
        q_exec('UPDATE backup_configs SET last_run = ?, last_status = ? WHERE id = 1', [$now, 'ok']);
    }
    out(['ok' => true]);
}

// ─── stubs: EVCC, passkeys, ev-stats ────────────────────────────────────────
function h_evcc_discover(): void
{
    fail('EVCC no está disponible en esta instalación', 400);
}

function h_evcc_list(int $vid): void
{
    out([]);
}

function h_evcc_stub(): void
{
    fail('EVCC no está disponible en esta instalación', 400);
}

function h_evcc_sync(): void
{
    out(['ok' => true, 'sessions' => 0]);
}

function h_ev_stats(): void
{
    out([
        'totalEnergy' => 0.0, 'totalCost' => 0.0, 'totalSaved' => 0.0, 'solarEnergy' => 0.0,
        'gridEnergy' => 0.0, 'avgSolarPercent' => 0.0, 'costPerKm' => 0.0, 'totalDistance' => 0.0,
        'sessions' => 0, 'monthly' => [],
    ]);
}

function h_passkeys_list(): void
{
    out([]);
}

function h_passkeys_stub(): void
{
    fail('Las passkeys no están disponibles en esta instalación', 400);
}
