<?php
/**
 * Roadlog PHP · front controller de la API (/api/...).
 *
 * En Apache: el .htaccess de la raíz reescribe /api/* a este archivo.
 * En local (php -S): router.php hace lo mismo.
 */
declare(strict_types=1);

function out($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $msg, int $status = 400): void
{
    out(['error' => $msg], $status);
}

require __DIR__ . '/lib.php';
require __DIR__ . '/handlers.php';
require __DIR__ . '/handlers2.php';
require __DIR__ . '/gasolineras.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path = rawurldecode((string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'));
// La app puede estar en la raíz del dominio o en una subcarpeta (p. ej. /roadlog):
// se quita el prefijo de la carpeta (deducido de SCRIPT_NAME) antes de enrutar.
$scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/api/index.php'));
$basePath = rtrim(dirname($scriptName, 2), '/');   // '' en la raíz, '/roadlog' en subcarpeta
if ($basePath !== '' && strpos($path, $basePath) === 0) {
    $path = substr($path, strlen($basePath));
}
if ($path === '/api' || $path === '/api/index.php') {
    $path = '/';
} elseif (strpos($path, '/api/') === 0) {
    $path = substr($path, 4);
}
$path = '/' . trim($path, '/');

// Rutas públicas (sin token): [método, patrón, handler]
$public = [
    ['GET', '#^/version$#', fn($m) => h_version()],
    ['GET', '#^/auth/config$#', fn($m) => h_auth_config()],
    ['POST', '#^/login$#', fn($m) => h_login()],
    ['POST', '#^/register$#', fn($m) => h_register()],
    ['POST', '#^/passkeys/login/begin$#', fn($m) => h_passkeys_stub()],
    ['POST', '#^/passkeys/login/finish$#', fn($m) => h_passkeys_stub()],
];

// Rutas autenticadas: [método, patrón, handler($m, $uid)]
$routes = [
    ['GET', '#^/me/language$#', fn($m, $uid) => h_get_language($uid)],
    ['PUT', '#^/me/language$#', fn($m, $uid) => h_put_language($uid)],
    ['GET', '#^/settings$#', fn($m, $uid) => h_get_settings()],
    ['PUT', '#^/settings$#', fn($m, $uid) => h_put_settings()],
    ['GET', '#^/settings/categories$#', fn($m, $uid) => h_get_categories()],
    ['PUT', '#^/settings/categories$#', fn($m, $uid) => h_put_categories()],
    ['GET', '#^/dashboard$#', fn($m, $uid) => h_dashboard()],
    ['GET', '#^/dashboard/layout$#', fn($m, $uid) => h_get_dash_layout($uid)],
    ['PUT', '#^/dashboard/layout$#', fn($m, $uid) => h_put_dash_layout($uid)],

    ['GET', '#^/users$#', fn($m, $uid) => h_list_users()],
    ['POST', '#^/users$#', fn($m, $uid) => h_create_user()],
    ['PUT', '#^/users/password$#', fn($m, $uid) => h_change_password($uid)],
    ['DELETE', '#^/users/(\d+)$#', fn($m, $uid) => h_delete_user($uid, (int)$m[1])],

    ['GET', '#^/vehicles$#', fn($m, $uid) => h_list_vehicles()],
    ['POST', '#^/vehicles$#', fn($m, $uid) => h_create_vehicle($uid)],
    ['GET', '#^/vehicles/(\d+)$#', fn($m, $uid) => h_get_vehicle((int)$m[1])],
    ['PUT', '#^/vehicles/(\d+)$#', fn($m, $uid) => h_update_vehicle($uid, (int)$m[1])],
    ['DELETE', '#^/vehicles/(\d+)$#', fn($m, $uid) => h_delete_vehicle($uid, (int)$m[1])],
    ['GET', '#^/vehicles/(\d+)/export$#', fn($m, $uid) => h_export_vehicle_csv((int)$m[1])],
    ['GET', '#^/vehicles/(\d+)/fillups$#', fn($m, $uid) => h_list_fillups((int)$m[1])],
    ['POST', '#^/vehicles/(\d+)/fillups$#', fn($m, $uid) => h_create_fillup($uid, (int)$m[1])],
    ['GET', '#^/vehicles/(\d+)/fillups/prefill$#', fn($m, $uid) => h_fillup_prefill((int)$m[1])],
    ['PUT', '#^/fillups/(\d+)$#', fn($m, $uid) => h_update_fillup($uid, (int)$m[1])],
    ['DELETE', '#^/fillups/(\d+)$#', fn($m, $uid) => h_delete_fillup($uid, (int)$m[1])],
    ['POST', '#^/fillups/bulk-delete$#', fn($m, $uid) => h_bulk_delete_fillups($uid)],
    ['GET', '#^/vehicles/(\d+)/expenses$#', fn($m, $uid) => h_list_expenses((int)$m[1])],
    ['POST', '#^/vehicles/(\d+)/expenses$#', fn($m, $uid) => h_create_expense($uid, (int)$m[1])],
    ['GET', '#^/vehicles/(\d+)/expenses/export$#', fn($m, $uid) => h_export_expenses_csv((int)$m[1])],
    ['PUT', '#^/expenses/(\d+)$#', fn($m, $uid) => h_update_expense($uid, (int)$m[1])],
    ['DELETE', '#^/expenses/(\d+)$#', fn($m, $uid) => h_delete_expense($uid, (int)$m[1])],
    ['POST', '#^/expenses/bulk-delete$#', fn($m, $uid) => h_bulk_delete_expenses($uid)],
    ['POST', '#^/expenses/(\d+)/confirm$#', fn($m, $uid) => h_confirm_expense($uid, (int)$m[1])],
    ['POST', '#^/expenses/(\d+)/end$#', fn($m, $uid) => h_end_expense($uid, (int)$m[1])],
    ['GET', '#^/vehicles/(\d+)/stats$#', fn($m, $uid) => h_vehicle_stats((int)$m[1])],
    ['GET', '#^/vehicles/(\d+)/chart$#', fn($m, $uid) => h_vehicle_chart((int)$m[1])],
    ['GET', '#^/vehicles/(\d+)/ev-stats$#', fn($m, $uid) => h_ev_stats()],

    ['GET', '#^/stations$#', fn($m, $uid) => h_list_stations()],
    ['POST', '#^/stations$#', fn($m, $uid) => h_create_station()],
    ['DELETE', '#^/stations/(\d+)$#', fn($m, $uid) => h_delete_station((int)$m[1])],

    ['GET', '#^/due-soon$#', fn($m, $uid) => h_due_soon()],
    ['GET', '#^/history$#', fn($m, $uid) => h_history()],

    ['GET', '#^/vehicles/(\d+)/reminders$#', fn($m, $uid) => h_list_reminders((int)$m[1])],
    ['POST', '#^/vehicles/(\d+)/reminders$#', fn($m, $uid) => h_create_reminder($uid, (int)$m[1])],
    ['PUT', '#^/reminders/(\d+)$#', fn($m, $uid) => h_update_reminder($uid, (int)$m[1])],
    ['DELETE', '#^/reminders/(\d+)$#', fn($m, $uid) => h_delete_reminder($uid, (int)$m[1])],
    ['POST', '#^/reminders/(\d+)/done$#', fn($m, $uid) => h_reminder_done($uid, (int)$m[1])],

    ['GET', '#^/attachments$#', fn($m, $uid) => h_list_attachments()],
    ['POST', '#^/attachments$#', fn($m, $uid) => h_upload_attachment($uid)],
    ['GET', '#^/attachments/counts$#', fn($m, $uid) => h_attachment_counts()],
    ['GET', '#^/attachments/(\d+)/file$#', fn($m, $uid) => h_get_attachment_file((int)$m[1])],
    ['DELETE', '#^/attachments/(\d+)$#', fn($m, $uid) => h_delete_attachment($uid, (int)$m[1])],

    ['POST', '#^/import/parse$#', fn($m, $uid) => h_import_parse()],
    ['POST', '#^/import$#', fn($m, $uid) => h_import_fillups($uid)],
    ['POST', '#^/import/expenses$#', fn($m, $uid) => h_import_expenses($uid)],

    ['GET', '#^/notifications$#', fn($m, $uid) => h_list_notifications()],
    ['POST', '#^/notifications$#', fn($m, $uid) => h_create_notification()],
    ['POST', '#^/notifications/test$#', fn($m, $uid) => h_test_notification()],
    ['PUT', '#^/notifications/(\d+)$#', fn($m, $uid) => h_update_notification((int)$m[1])],
    ['DELETE', '#^/notifications/(\d+)$#', fn($m, $uid) => h_delete_notification((int)$m[1])],

    ['GET', '#^/audit$#', fn($m, $uid) => h_audit()],
    ['GET', '#^/backup$#', fn($m, $uid) => h_backup()],
    ['POST', '#^/restore$#', fn($m, $uid) => h_restore()],
    ['GET', '#^/autobackup$#', fn($m, $uid) => h_get_autobackup()],
    ['PUT', '#^/autobackup$#', fn($m, $uid) => h_put_autobackup()],
    ['POST', '#^/autobackup/trigger$#', fn($m, $uid) => h_trigger_autobackup()],

    ['GET', '#^/evcc/discover$#', fn($m, $uid) => h_evcc_discover()],
    ['GET', '#^/vehicles/(\d+)/evcc$#', fn($m, $uid) => h_evcc_list((int)$m[1])],
    ['POST', '#^/vehicles/(\d+)/evcc$#', fn($m, $uid) => h_evcc_stub()],
    ['POST', '#^/vehicles/(\d+)/evcc/sync$#', fn($m, $uid) => h_evcc_sync()],
    ['PUT', '#^/evcc/(\d+)$#', fn($m, $uid) => h_evcc_stub()],
    ['DELETE', '#^/evcc/(\d+)$#', fn($m, $uid) => h_evcc_stub()],

    ['GET', '#^/passkeys$#', fn($m, $uid) => h_passkeys_list()],
    ['POST', '#^/passkeys/register/begin$#', fn($m, $uid) => h_passkeys_stub()],
    ['POST', '#^/passkeys/register/finish$#', fn($m, $uid) => h_passkeys_stub()],
    ['PUT', '#^/passkeys/(\d+)$#', fn($m, $uid) => h_passkeys_stub()],
    ['DELETE', '#^/passkeys/(\d+)$#', fn($m, $uid) => h_passkeys_stub()],

    ['GET', '#^/preciosgnc$#', fn($m, $uid) => h_preciosgnc()],
    ['GET', '#^/gasolineras/cercanas$#', fn($m, $uid) => h_gasolineras_cercanas()],
    ['POST', '#^/gasolineras/actualizar$#', fn($m, $uid) => h_gasolineras_actualizar()],
];

try {
    foreach ($public as [$m, $re, $fn]) {
        if ($m === $method && preg_match($re, $path, $mm)) {
            $fn($mm);
            exit;
        }
    }
    foreach ($routes as [$m, $re, $fn]) {
        if ($m === $method && preg_match($re, $path, $mm)) {
            $uid = auth_user_id();
            $fn($mm, $uid);
            exit;
        }
    }
    fail('not found', 404);
} catch (Throwable $e) {
    @file_put_contents(data_path('php_error.log'), date('c') . ' ' . $method . ' ' . $path . ' ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n", FILE_APPEND);
    fail('server error: ' . $e->getMessage(), 500);
}
