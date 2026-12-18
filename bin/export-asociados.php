<?php
declare(strict_types=1);

/**
 * Exporta a CSV (para Excel) los telefonos de WhatsApp asociados a clientes de Gestion Real.
 *
 *   php bin/export-asociados.php          todos los asociados (por la IA, por operadores o automaticamente)
 *   php bin/export-asociados.php --ia     solo los que asocio la IA
 *
 * Deja el archivo en storage/exports/ y muestra la ruta. Columnas: telefono, numero de cliente, id de cliente
 * (idcustomer de Gestion Real), empresa, DNI/CUIT, nombre, quien lo asocio y cuando (hora de Argentina).
 */
require __DIR__ . '/../src/bootstrap.php';

use Chat\Core\Config;
use Chat\Core\Db;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$onlyAi = in_array('--ia', $argv, true);

$rows = Db::all(
    "SELECT phone, customer_ref, customer_number, customer_doc, customer_name, customer_link_source, customer_linked_at
     FROM contacts
     WHERE customer_ref IS NOT NULL AND customer_ref <> ''" . ($onlyAi ? " AND customer_link_source = 'ai'" : '') . '
     ORDER BY customer_linked_at'
);

$empresa = static function (int $base): string {
    $name = (string) Config::get($base === 1 ? 'GR_NAME' : 'GR' . $base . '_NAME', '');
    return $name !== '' ? $name : 'Base ' . $base;
};
$origen = ['ai' => 'IA', 'operator' => 'Operador (verificado)', 'whatsapp' => 'Automatico (telefono registrado)'];
$tz = new DateTimeZone('America/Argentina/Buenos_Aires');

$dir = ROOT . '/storage/exports';
if (!is_dir($dir)) {
    mkdir($dir, 0770, true);
}
$file = $dir . '/asociados' . ($onlyAi ? '-ia' : '') . '-' . (new DateTimeImmutable('now', $tz))->format('Y-m-d_Hi') . '.csv';
$f = fopen($file, 'w');
fwrite($f, "\xEF\xBB\xBF");   // para que Excel lea bien las tildes
fputcsv($f, ['Telefono', 'Numero de cliente', 'ID de cliente', 'Empresa', 'DNI/CUIT', 'Nombre', 'Asociado por', 'Fecha'], ';');
foreach ($rows as $r) {
    $ref = (string) $r['customer_ref'];
    $base = 1;
    if (preg_match('/^(\d):(.+)$/', $ref, $m)) {   // "2:12345" = cliente de la segunda empresa
        [$base, $ref] = [(int) $m[1], $m[2]];
    }
    $at = $r['customer_linked_at'] ? (new DateTimeImmutable($r['customer_linked_at'], new DateTimeZone('UTC')))->setTimezone($tz)->format('d/m/Y H:i') : '';
    fputcsv($f, [
        '+' . $r['phone'],
        (string) $r['customer_number'],
        $ref,
        $empresa($base),
        (string) $r['customer_doc'],
        (string) $r['customer_name'],
        $origen[$r['customer_link_source']] ?? (string) $r['customer_link_source'],
        $at,
    ], ';');
}
fclose($f);
@chmod($file, 0660);
echo count($rows) . " telefonos exportados en:\n$file\n";
