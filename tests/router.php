<?php
declare(strict_types=1);

/** Router para el servidor embebido de PHP (equivale a las reglas de .htaccess). php -S 127.0.0.1:8081 -t public tests/router.php */
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('#^/api/(.*)$#', $uri, $m)) {
    $_GET['r'] = $m[1];
    require __DIR__ . '/../public/api.php';
    return true;
}
return false;
