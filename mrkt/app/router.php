<?php
// Router para el servidor embebido de PHP (desarrollo local):
//   php -S 127.0.0.1:8090 router.php
// En Apache (producción) lo hace el .htaccess de la raíz.
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
if (strpos($uri, '/api') === 0) {
    require __DIR__ . '/api/index.php';
    return true;
}
if ($uri !== '/' && is_file(__DIR__ . $uri)) {
    return false; // archivo estático servido por el propio servidor
}
header('Content-Type: text/html; charset=utf-8');
readfile(__DIR__ . '/index.html');
return true;
