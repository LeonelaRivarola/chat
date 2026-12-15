<?php
declare(strict_types=1);

/**
 * OLT Cloud SIMULADO para pruebas automaticas (no reemplaza la prueba con la API real: ver bin/olt-test.php).
 * Uso: OLT_FAKE_LOG=/ruta/log.jsonl php -S 127.0.0.1:8085 tests/fake_oltcloud.php
 */
const USER = 'olt-user';
const PASS = 'olt-pass';
$log = getenv('OLT_FAKE_LOG') ?: sys_get_temp_dir() . '/fake_olt.jsonl';
header('Content-Type: application/json');
$out = static function (array $d, int $code = 200): void { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); };
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
parse_str((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $q);
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
file_put_contents($log, json_encode(['path' => $path, 'q' => $q, 'method' => $_SERVER['REQUEST_METHOD']]) . "\n", FILE_APPEND);
$b64 = static fn ($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');

if ($path === '/api/token' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $b = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
    if (($b['username'] ?? '') !== USER || ($b['password'] ?? '') !== PASS) { $out(['detail' => 'No active account found with the given credentials'], 401); return; }
    $tok = $b64('{"alg":"HS256"}') . '.' . $b64(json_encode(['exp' => time() + 300, 'user' => USER])) . '.firma-valida';
    $out(['access' => $tok, 'refresh' => 'refresh-' . $tok]);
    return;
}
// Token: tiene que ser uno emitido aca (termina en .firma-valida) y no vencido
$tok = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : '';
$parts = explode('.', $tok);
$payload = count($parts) === 3 ? json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true) : null;
if (!str_ends_with($tok, '.firma-valida') || !is_array($payload) || ($payload['exp'] ?? 0) < time()) { $out(['detail' => 'Given token not valid for any token type'], 401); return; }

if ($path === '/api/health') { $out(['status' => 'ok']); return; }
if ($path === '/api/v2/ftth/equipment/list') {
    $sn = (string) ($q['serial_number'] ?? ''); $alias = (string) ($q['device_alias'] ?? '');
    if ($sn === 'HWTC00000403') { $out(['detail' => 'No tiene permiso para ver este equipo'], 403); return; }
    $db = [
        'FHTT9857d5e0' => ['id' => 7518, 'status' => 'Online', 'model' => 'HG6143D', 'device_rx' => -19.2, 'device_tx' => 2.1, 'olt_rx' => -21.4, 'temperature' => 45, 'last_signal_update' => '2026-12-03 17:58', 'olt' => 'OLT-NORTE', 'serial_number' => 'FHTT9857d5e0'],
        'FHTT00000002' => ['status' => 'Sem Energia', 'model' => 'HG6143D', 'device_rx' => null, 'olt' => 'OLT-SUR'],
    ];
    // alias: coincidencia EXACTA (como la descripcion del equipo en OLT Cloud)
    $byAlias = [
        'frota' => [['id' => 404, 'status' => 'LOS', 'model' => 'F660', 'device_rx' => -34.5, 'device_tx' => 1.5, 'olt_rx' => -36.0, 'temperature' => 40, 'olt' => 'OLT-NORTE']],
        'aresp' => [['id' => 403, 'status' => 'Offline', 'model' => 'F660', 'device_rx' => -28.9, 'device_tx' => 1.5, 'olt_rx' => -30.1, 'temperature' => 38, 'olt' => 'OLT-NORTE']],
        // valores "sin lectura" como los que devuelve OLT Cloud real
        'Diaz Claudia Beatriz' => [['id' => 5501, 'status' => 'Online', 'model' => 'HG6543C', 'serial_number' => 'FHTT9c2ae898', 'device_rx' => -99.99, 'device_tx' => 0, 'olt_rx' => -99.99, 'temperature' => 0,
            'last_signal_update' => (new DateTimeImmutable('-3 days', new DateTimeZone('America/Argentina/Buenos_Aires')))->format('Y-m-d H:i:s'), 'olt' => 'GRAL PICO']],
        'Garcia Juan' => [['status' => 'Online', 'model' => 'A'], ['status' => 'Offline', 'model' => 'B']],
    ];
    $list = $sn !== '' ? (isset($db[$sn]) ? [$db[$sn]] : []) : ($byAlias[$alias] ?? []);
    $out(['count' => count($list), 'results' => $list]);
    return;
}
// Detalle del equipo (GET /api/v2/ftth/equipment/{id}): lecturas del modulo optico
if (preg_match('#^/api/v2/ftth/equipment/(\d+)$#', (string) $path, $m)) {
    if ($m[1] === '403') { $out(['detail' => 'Sin permiso para el detalle'], 403); return; }
    $det = [
        // como la pantalla real: el listado trae -99.99 pero el detalle la medicion real (sin device_tx, como en la documentacion)
        '5501' => ['id' => 5501, 'serial_number' => 'FHTT9c2ae898', 'status' => 'Online', 'model' => 'HG6543C', 'device_rx' => -22.0, 'olt_rx' => -23.18, 'device_tx' => 2.23,
            'optical_module_temperature' => 51, 'optical_module_volt' => 3.33, 'optical_module_current' => 15.37, 'optical_module_distance' => 2931,
            'optical_module_last_alarm' => 'Sem Energia', 'optical_module_intermittency' => false, 'last_disconnection' => '03/12/2026 23:34:39', 'uptime_since' => '04/12/2026 07:45:57', 'olt' => 'GRAL PICO'],
        '7518' => ['id' => 7518, 'serial_number' => 'FHTT9857d5e0', 'status' => 'Online', 'model' => 'HG6143D', 'device_rx' => -19.542, 'olt_rx' => -22.986, 'distance' => 1248.0,
            'optical_module_temperature' => 49.234, 'optical_module_last_alarm' => 'Sem Energia', 'optical_module_intermittency' => true, 'olt' => 'OLT-NORTE'],
    ];
    if (!isset($det[$m[1]])) { $out(['detail' => 'Not found'], 404); return; }
    $out(['return' => true, 'equipment' => $det[$m[1]]]);
    return;
}
$out(['detail' => 'Not found'], 404);
