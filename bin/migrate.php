<?php
declare(strict_types=1);

/**
 * Aplica database/migrations/*.sql en orden, una sola vez cada una. Uso: php bin/migrate.php
 * Regla: las sentencias se separan por ';' al final de linea, asi que NO usar ';' dentro de comentarios ni textos.
 */
require __DIR__ . '/../src/bootstrap.php';

use Chat\Core\Db;

ini_set('display_errors', '1'); // en consola si queremos ver los errores

$pdo = Db::pdo();
$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (name VARCHAR(190) PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
$done = array_column(Db::all('SELECT name FROM schema_migrations'), 'name');

$files = glob(ROOT . '/database/migrations/*.sql') ?: [];
sort($files);
$applied = 0;
foreach ($files as $file) {
    $name = basename($file);
    if (in_array($name, $done, true)) {
        continue;
    }
    echo "Aplicando $name ... ";
    $sql = preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($file));
    foreach (array_filter(array_map('trim', explode(';', (string) $sql))) as $stmt) {
        try {
            $pdo->exec($stmt);
        } catch (\PDOException $e) {
            // Columna / indice / tabla que ya existe: la migracion quedo a medias en un intento anterior. Se sigue.
            if (in_array((int) ($e->errorInfo[1] ?? 0), [1050, 1060, 1061], true)) {
                echo "\n  (ya existia: " . substr(preg_replace('/\s+/', ' ', $stmt), 0, 70) . "...) ";
                continue;
            }
            throw $e;
        }
    }
    Db::exec('INSERT INTO schema_migrations (name) VALUES (?)', [$name]);
    echo "ok\n";
    $applied++;
}
echo $applied ? "Listo: $applied migracion(es) aplicada(s).\n" : "Base de datos al dia.\n";
