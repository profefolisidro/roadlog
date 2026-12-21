<?php
/**
 * Roadlog · backend PHP para el hosting de alwaysdata (mrkt.alwaysdata.net).
 *
 * Puerto PHP del backend Go original (gin + gorm + SQLite) para poder
 * desplegarlo en un sitio Apache + PHP sin panel de alwaysdata. Mantiene los
 * mismos endpoints/JSON que el frontend de Roadlog y añade la integración con
 * preciosGNC (datos/precios.json del panel de carburantes).
 */
declare(strict_types=1);

date_default_timezone_set('UTC');

const ROADLOG_VERSION = 'php-mrkt-1.0';
const DEFAULT_CATS = ['Insurance', 'Service', 'Repair', 'Tires', 'Car Wash', 'Parking', 'Tolls', 'Tax', 'Purchase', 'Sale', 'Other'];
const SUPPORTED_LANGS = ['en', 'es', 'de', 'sk', 'cs', 'pl'];
const MAX_ATTACHMENT_BYTES = 10 * 1024 * 1024;
const ALLOWED_ATTACHMENT_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif', 'application/pdf'];
const INTERVAL_MONTHS = ['monthly' => 1, 'quarterly' => 3, 'halfyearly' => 6, 'yearly' => 12, 'biennial' => 24];

// ─── rutas y datos ──────────────────────────────────────────────────────────
/** Directorio de datos: fuera de la raíz web en producción (/home/mrkt/roadlog-datos). */
function data_dir(): string
{
    $d = getenv('ROADLOG_DATA_DIR');
    if ($d !== false && $d !== '') {
        return rtrim($d, '/');
    }
    // Producción: app en ~/www/roadlog (api -> roadlog -> www -> home de la cuenta).
    // Desarrollo local: app en mrkt/app (api -> app -> mrkt).
    $appRoot = dirname(__DIR__, 2);
    if (str_ends_with($appRoot, '/www/roadlog')) {
        return dirname($appRoot, 2) . '/roadlog-datos';
    }
    return dirname($appRoot) . '/roadlog-datos';
}

/** Snapshot de preciosGNC (datos/precios.json). En producción:
 *  /home/mrkt/www/preciosgnc/datos/precios.json = dirname(__DIR__,2) . '/preciosgnc/datos/precios.json' */
function precios_json_path(): ?string
{
    $cands = [];
    $env = getenv('ROADLOG_PRECIOS_JSON');
    if ($env !== false && $env !== '') {
        $cands[] = $env;
    }
    $cands[] = dirname(__DIR__, 2) . '/preciosgnc/datos/precios.json';             // mrkt: ~/www/roadlog/api -> ~/www/preciosgnc/...
    $cands[] = dirname(__DIR__, 3) . '/preciosgnc/datos/precios.json';             // dev local: mrkt/app/api -> mrkt/preciosgnc/...
    foreach ($cands as $c) {
        if (is_file($c)) {
            return $c;
        }
    }
    return null;
}

function data_path(string $rel): string
{
    return data_dir() . '/' . ltrim($rel, '/');
}

function attachments_dir(): string
{
    $d = data_path('attachments');
    if (!is_dir($d)) {
        @mkdir($d, 0775, true);
    }
    return $d;
}

// ─── base de datos ──────────────────────────────────────────────────────────
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dir = data_dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $pdo = new PDO('sqlite:' . $dir . '/roadlog.db', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA journal_mode=WAL');
        $pdo->exec('PRAGMA busy_timeout=5000');
        db_schema($pdo);
    }
    return $pdo;
}

function db_schema(PDO $pdo): void
{
    $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS users (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL DEFAULT '',
  email TEXT NOT NULL UNIQUE,
  password TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL DEFAULT ''
);
CREATE TABLE IF NOT EXISTS vehicles (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL DEFAULT '',
  make TEXT NOT NULL DEFAULT '',
  model TEXT NOT NULL DEFAULT '',
  year INTEGER NOT NULL DEFAULT 0,
  plate TEXT NOT NULL DEFAULT '',
  fuel_type TEXT NOT NULL DEFAULT '',
  color TEXT NOT NULL DEFAULT '',
  active INTEGER NOT NULL DEFAULT 1,
  show_in_stats INTEGER NOT NULL DEFAULT 1,
  user_id INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL DEFAULT ''
);
CREATE TABLE IF NOT EXISTS fillups (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  vehicle_id INTEGER NOT NULL,
  date TEXT NOT NULL DEFAULT '',
  odometer REAL NOT NULL DEFAULT 0,
  fuel_amount REAL NOT NULL DEFAULT 0,
  price_per_unit REAL NOT NULL DEFAULT 0,
  total_cost REAL NOT NULL DEFAULT 0,
  full_tank INTEGER NOT NULL DEFAULT 1,
  missed_previous INTEGER NOT NULL DEFAULT 0,
  fuel_type TEXT NOT NULL DEFAULT '',
  station TEXT NOT NULL DEFAULT '',
  notes TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL DEFAULT ''
);
CREATE TABLE IF NOT EXISTS expenses (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  vehicle_id INTEGER NOT NULL,
  date TEXT NOT NULL DEFAULT '',
  amount REAL NOT NULL DEFAULT 0,
  category TEXT NOT NULL DEFAULT '',
  notes TEXT NOT NULL DEFAULT '',
  odometer REAL NULL,
  recurring INTEGER NOT NULL DEFAULT 0,
  interval TEXT NOT NULL DEFAULT '',
  next_due TEXT NULL,
  notify_days_before INTEGER NOT NULL DEFAULT 7,
  recurring_active INTEGER NOT NULL DEFAULT 1,
  notified_at TEXT NULL,
  created_at TEXT NOT NULL DEFAULT ''
);
CREATE TABLE IF NOT EXISTS user_preferences (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  "key" TEXT NOT NULL UNIQUE,
  value TEXT NOT NULL DEFAULT ''
);
CREATE TABLE IF NOT EXISTS stations (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL DEFAULT '',
  fuel_type TEXT NOT NULL DEFAULT ''
);
CREATE TABLE IF NOT EXISTS gasolineras (
  ideess TEXT PRIMARY KEY,
  rotulo TEXT NOT NULL DEFAULT '',
  direccion TEXT NOT NULL DEFAULT '',
  localidad TEXT NOT NULL DEFAULT '',
  municipio TEXT NOT NULL DEFAULT '',
  cp TEXT NOT NULL DEFAULT '',
  lat REAL NOT NULL DEFAULT 0,
  lon REAL NOT NULL DEFAULT 0,
  horario TEXT NOT NULL DEFAULT '',
  margen TEXT NOT NULL DEFAULT '',
  tipo_venta TEXT NOT NULL DEFAULT '',
  id_municipio TEXT NOT NULL DEFAULT '',
  g95 REAL NULL,
  g98 REAL NULL,
  diesel_a REAL NULL,
  diesel_premium REAL NULL,
  diesel_b REAL NULL,
  diesel_renovable REAL NULL,
  glp REAL NULL,
  gnc REAL NULL,
  biognc REAL NULL,
  gnl REAL NULL,
  fecha TEXT NOT NULL DEFAULT '',
  actualizado TEXT NOT NULL DEFAULT ''
);
CREATE TABLE IF NOT EXISTS gasolineras_meta (
  "key" TEXT PRIMARY KEY,
  value TEXT NOT NULL DEFAULT ''
);
CREATE TABLE IF NOT EXISTS vehicle_evccs (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  vehicle_id INTEGER NOT NULL,
  url TEXT NOT NULL DEFAULT '',
  evcc_vehicle TEXT NOT NULL DEFAULT '',
  evcc_loadpoint TEXT NOT NULL DEFAULT '',
  label TEXT NOT NULL DEFAULT '',
  sync_since TEXT NOT NULL DEFAULT '',
  last_synced_session_id INTEGER NOT NULL DEFAULT 0,
  auto_sync INTEGER NOT NULL DEFAULT 0,
  sync_time TEXT NOT NULL DEFAULT '',
  fallback_price REAL NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL DEFAULT ''
);
CREATE TABLE IF NOT EXISTS reminders (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  vehicle_id INTEGER NOT NULL,
  title TEXT NOT NULL DEFAULT '',
  due_date TEXT NULL,
  due_odometer REAL NULL,
  expense_id INTEGER NULL,
  notify_km_before REAL NOT NULL DEFAULT 0,
  repeat_months INTEGER NOT NULL DEFAULT 0,
  repeat_km REAL NOT NULL DEFAULT 0,
  notify_days_before INTEGER NOT NULL DEFAULT 7,
  notes TEXT NOT NULL DEFAULT '',
  done INTEGER NOT NULL DEFAULT 0,
  done_date TEXT NULL,
  notified_at TEXT NULL,
  created_at TEXT NOT NULL DEFAULT ''
);
CREATE TABLE IF NOT EXISTS notification_configs (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  type TEXT NOT NULL DEFAULT '',
  enabled INTEGER NOT NULL DEFAULT 0,
  config TEXT NOT NULL DEFAULT ''
);
CREATE TABLE IF NOT EXISTS audit_entries (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL DEFAULT 0,
  action TEXT NOT NULL DEFAULT '',
  entity_type TEXT NOT NULL DEFAULT '',
  entity_id INTEGER NOT NULL DEFAULT 0,
  details TEXT NOT NULL DEFAULT '',
  ip TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL DEFAULT ''
);
CREATE TABLE IF NOT EXISTS backup_configs (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  enabled INTEGER NOT NULL DEFAULT 0,
  type TEXT NOT NULL DEFAULT '',
  schedule TEXT NOT NULL DEFAULT '',
  time TEXT NOT NULL DEFAULT '',
  weekday INTEGER NOT NULL DEFAULT 0,
  day_of_month INTEGER NOT NULL DEFAULT 1,
  retain INTEGER NOT NULL DEFAULT 0,
  url TEXT NOT NULL DEFAULT '',
  username TEXT NOT NULL DEFAULT '',
  password TEXT NOT NULL DEFAULT '',
  path TEXT NOT NULL DEFAULT '',
  last_run TEXT NULL,
  last_status TEXT NOT NULL DEFAULT ''
);
CREATE TABLE IF NOT EXISTS passkeys (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  name TEXT NOT NULL DEFAULT '',
  credential_id TEXT NOT NULL DEFAULT '',
  data TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL DEFAULT '',
  last_used_at TEXT NULL
);
CREATE TABLE IF NOT EXISTS attachments (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  owner_type TEXT NOT NULL DEFAULT '',
  owner_id INTEGER NOT NULL DEFAULT 0,
  filename TEXT NOT NULL DEFAULT '',
  mime TEXT NOT NULL DEFAULT '',
  size INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL DEFAULT ''
);
SQL);
    // Migración: columna fuel_type en fillups (vehículos bi-fuel: cada repostaje guarda su combustible).
    try {
        $cols = $pdo->query('PRAGMA table_info(fillups)')->fetchAll();
        $has = false;
        foreach ($cols as $c) {
            if (($c['name'] ?? '') === 'fuel_type') {
                $has = true;
            }
        }
        if (!$has) {
            $pdo->exec("ALTER TABLE fillups ADD COLUMN fuel_type TEXT NOT NULL DEFAULT ''");
        }
    } catch (Throwable $e) {
    }
}

// ─── helpers SQL ────────────────────────────────────────────────────────────
function q_all(string $sql, array $params = []): array
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

function q_one(string $sql, array $params = []): ?array
{
    $st = db()->prepare($sql);
    $st->execute($params);
    $r = $st->fetch();
    return $r === false ? null : $r;
}

function q_val(string $sql, array $params = [])
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st->fetchColumn();
}

function q_exec(string $sql, array $params = []): int
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st->rowCount();
}

function q_insert(string $sql, array $params = []): int
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return (int)db()->lastInsertId();
}

function in_placeholders(array $ids): string
{
    return implode(',', array_fill(0, max(count($ids), 1), '?'));
}

// ─── preferencias (clave/valor) ─────────────────────────────────────────────
function pref_get(string $key): ?string
{
    $v = q_val('SELECT value FROM user_preferences WHERE "key" = ?', [$key]);
    return $v === false ? null : (string)$v;
}

function pref_set(string $key, string $value): void
{
    $st = db()->prepare('INSERT INTO user_preferences("key", value) VALUES(?, ?) ON CONFLICT("key") DO UPDATE SET value = excluded.value');
    $st->execute([$key, $value]);
}

// ─── fechas ────────────────────────────────────────────────────────────────
function now_iso(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

/** Normaliza una fecha/hora recibida a ISO-8601 UTC ("YYYY-MM-DDTHH:MM:SS.000Z"). */
function norm_iso(?string $s): ?string
{
    if ($s === null) {
        return null;
    }
    $s = trim($s);
    if ($s === '') {
        return null;
    }
    try {
        $d = new DateTimeImmutable($s, new DateTimeZone('UTC'));
        $d = $d->setTimezone(new DateTimeZone('UTC'));
        return $d->format('Y-m-d\TH:i:s.000\Z');
    } catch (Exception $e) {
        return $s;
    }
}

/** Añade N meses a una fecha ISO (como Go AddDate(0, n, 0)). */
function add_months(?string $iso, int $months): ?string
{
    if ($iso === null || $iso === '') {
        return null;
    }
    try {
        $d = new DateTimeImmutable($iso, new DateTimeZone('UTC'));
        $y = (int)$d->format('Y');
        $m = (int)$d->format('n') + $months;
        while ($m > 12) { $m -= 12; $y++; }
        while ($m < 1) { $m += 12; $y--; }
        $day = min((int)$d->format('j'), (int)(new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m)))->format('t'));
        return $d->setDate($y, $m, $day)->format('Y-m-d\TH:i:s.000\Z');
    } catch (Exception $e) {
        return $iso;
    }
}

function interval_months(string $interval): int
{
    if (isset(INTERVAL_MONTHS[$interval])) {
        return INTERVAL_MONTHS[$interval];
    }
    if (preg_match('/^months:(\d+)$/', $interval, $m)) {
        $n = (int)$m[1];
        return ($n >= 1 && $n <= 120) ? $n : 0;
    }
    return 0;
}

// ─── autenticación (JWT HS256) ──────────────────────────────────────────────
function jwt_secret(): string
{
    static $secret = null;
    if ($secret !== null) {
        return $secret;
    }
    $env = getenv('ROADLOG_JWT_SECRET');
    if ($env !== false && strlen($env) >= 16) {
        return $secret = $env;
    }
    $path = data_path('jwt_secret');
    if (is_file($path)) {
        $s = trim((string)file_get_contents($path));
        if (strlen($s) >= 32) {
            return $secret = $s;
        }
    }
    if (!is_dir(data_dir())) {
        @mkdir(data_dir(), 0775, true);
    }
    $s = bin2hex(random_bytes(32));
    @file_put_contents($path, $s . "\n");
    @chmod($path, 0600);
    return $secret = $s;
}

function b64url_encode(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function b64url_decode(string $s): string
{
    $pad = strlen($s) % 4;
    if ($pad) {
        $s .= str_repeat('=', 4 - $pad);
    }
    return base64_decode(strtr($s, '-_', '+/')) ?: '';
}

function jwt_make(int $uid): string
{
    $head = b64url_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $body = b64url_encode(json_encode(['uid' => $uid, 'exp' => time() + 30 * 24 * 3600]));
    $sig = b64url_encode(hash_hmac('sha256', $head . '.' . $body, jwt_secret(), true));
    return $head . '.' . $body . '.' . $sig;
}

function jwt_read(string $token): ?array
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        return null;
    }
    [$head, $body, $sig] = $parts;
    $esperado = b64url_encode(hash_hmac('sha256', $head . '.' . $body, jwt_secret(), true));
    if (!hash_equals($esperado, $sig)) {
        return null;
    }
    $data = json_decode(b64url_decode($body), true);
    if (!is_array($data) || !isset($data['uid'])) {
        return null;
    }
    if (isset($data['exp']) && time() >= (int)$data['exp']) {
        return null;
    }
    return $data;
}

/** Devuelve el id del usuario autenticado o corta con 401. */
function auth_user_id(): int
{
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($h === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strtolower($k) === 'authorization') {
                $h = $v;
            }
        }
    }
    if (!preg_match('/^Bearer\s+(.+)$/i', trim($h), $m)) {
        out(['error' => 'unauthorized'], 401);
    }
    $data = jwt_read(trim($m[1]));
    if ($data === null) {
        out(['error' => 'invalid token'], 401);
    }
    return (int)$data['uid'];
}

function registration_open(): bool
{
    $env = strtolower((string)getenv('ALLOW_REGISTRATION'));
    if (in_array($env, ['1', 'true', 'yes'], true)) {
        return true;
    }
    $n = (int)q_val('SELECT COUNT(*) FROM users');
    return $n === 0;
}

function audit_log(int $uid, string $action, string $entityType, int $entityId, string $details = ''): void
{
    $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? ($_SERVER['REMOTE_ADDR'] ?? '');
    if (str_contains((string)$ip, ',')) {
        $ip = trim(explode(',', (string)$ip)[0]);
    }
    q_insert('INSERT INTO audit_entries(user_id, action, entity_type, entity_id, details, ip, created_at) VALUES(?,?,?,?,?,?,?)',
        [$uid, $action, $entityType, $entityId, $details, (string)$ip, now_iso()]);
}
