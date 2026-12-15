<?php
declare(strict_types=1);

/**
 * Prueba de OLT Cloud desde consola (usa el .env):
 *   php bin/olt-test.php                 -> token + /api/health
 *   php bin/olt-test.php FHTT9857d5e0    -> ademas, busca esa ONU por serie
 *   php bin/olt-test.php --alias "Perez Juan"
 *   php bin/olt-test.php --raw FHTT9c2ae898   -> respuesta COMPLETA del listado y de TR-069 (ACS) para esa serie,
 *                                               para ver en que campos viene la potencia
 * No muestra la clave ni el token.
 */
require __DIR__ . '/../src/bootstrap.php';

use Chat\Integrations\OLTCloudAdapter;
use Chat\Integrations\OltCloud\OltCloudClient;
use Chat\Integrations\OltCloud\OltCloudException;

try {
    $c = OltCloudClient::fromConfig();
    $c->token(true);
    echo "1) Token: OK\n";
    try {
        $h = $c->health();
        echo '2) Health: ' . json_encode($h, JSON_UNESCAPED_UNICODE) . "\n";
    } catch (OltCloudException $e) {
        echo '2) Health: ' . $e->getMessage() . "\n";
    }
    if (($argv[1] ?? '') === '--raw') {
        $sn = trim($argv[2] ?? '');
        if ($sn === '') { fwrite(STDERR, "Uso: php bin/olt-test.php --raw SERIE\n"); exit(1); }
        $pretty = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        echo "\n=== Listado: /api/v2/ftth/equipment/list?serial_number=$sn ===\n";
        try { echo json_encode($c->get('/api/v2/ftth/equipment/list?serial_number=' . rawurlencode($sn)), $pretty) . "\n"; }
        catch (OltCloudException $e) { echo $e->getMessage() . "\n"; }
        try {
            $list = $c->get('/api/v2/ftth/equipment/list?serial_number=' . rawurlencode($sn));
            $id = $list['results'][0]['id'] ?? null;
            if ($id !== null) {
                echo "\n=== Detalle: /api/v2/ftth/equipment/$id (lecturas del modulo optico) ===\n";
                echo json_encode($c->get('/api/v2/ftth/equipment/' . rawurlencode((string) $id)), $pretty) . "\n";
            }
        } catch (OltCloudException $e) { echo $e->getMessage() . "\n"; }
        echo "\n=== TR-069 (ACS): /api/v2/acs/$sn/info ===\n";
        try { echo json_encode($c->acsInfo($sn), $pretty) . "\n"; }
        catch (OltCloudException $e) { echo $e->getMessage() . "\n"; }
        exit(0);
    }
    if (isset($argv[1])) {
        $alias = $argv[1] === '--alias';
        $q = $alias ? ($argv[2] ?? '') : $argv[1];
        $r = $alias ? $c->onuByAlias($q) : $c->onu($q);
        echo '3) ONU ' . ($alias ? 'alias' : 'SN') . " \"$q\": " . ($r === null ? "no existe en OLT Cloud\n" : "\n" . json_encode(OLTCloudAdapter::normalize($r, $alias ? 'alias' : 'sn'), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
    }
} catch (OltCloudException $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
