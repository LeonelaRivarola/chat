<?php
declare(strict_types=1);

/** Crea (o actualiza la contrasena de) un administrador. Uso: php bin/create-admin.php "Nombre" email@dominio.com */
require __DIR__ . '/../src/bootstrap.php';

use Chat\Core\Db;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
[$script, $name, $email] = array_pad($argv, 3, null);
if (!$name || !$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Uso: php bin/create-admin.php \"Nombre\" email@dominio.com\n");
    exit(1);
}
$pass = getenv('ADMIN_PASSWORD') ?: '';
if ($pass === '') {
    fwrite(STDOUT, 'Contrasena (min. 10 caracteres): ');
    if (function_exists('posix_isatty') && posix_isatty(STDIN)) {
        system('stty -echo');
    }
    $pass = trim((string) fgets(STDIN));
    if (function_exists('posix_isatty') && posix_isatty(STDIN)) {
        system('stty echo');
    }
    echo "\n";
}
if (strlen($pass) < 10) {
    fwrite(STDERR, "La contrasena debe tener al menos 10 caracteres.\n");
    exit(1);
}
$email = strtolower($email);
Db::exec(
    "INSERT INTO operators (name, email, password_hash, role) VALUES (?,?,?, 'admin')
     ON DUPLICATE KEY UPDATE name = VALUES(name), password_hash = VALUES(password_hash), role = 'admin', is_active = 1",
    [$name, $email, password_hash($pass, PASSWORD_DEFAULT)]
);
echo "Administrador $email listo.\n";
