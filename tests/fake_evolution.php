<?php
declare(strict_types=1);

/**
 * Evolution API SIMULADO, solo para pruebas automaticas. Imita los endpoints documentados;
 * NO reemplaza la prueba con una instancia real de Evolution (ver docs/PRUEBAS.md).
 * Uso: FAKE_LOG=/ruta/log.jsonl php -S 127.0.0.1:8082 tests/fake_evolution.php
 */
$log = getenv('FAKE_LOG') ?: sys_get_temp_dir() . '/fake_evolution.jsonl';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$body = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
$key = $_SERVER['HTTP_APIKEY'] ?? '';

header('Content-Type: application/json');
if ($key !== 'testkey-123') {
    http_response_code(401);
    echo json_encode(['status' => 401, 'error' => 'Unauthorized', 'response' => ['message' => 'Unauthorized']]);
    return;
}
file_put_contents($log, json_encode(['method' => $method, 'path' => $path, 'query' => $_SERVER['QUERY_STRING'] ?? '', 'body' => $body]) . "\n", FILE_APPEND);

$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

if (preg_match('#^/message/(sendText|sendMedia|sendWhatsAppAudio)/velonet$#', $path) && $method === 'POST') {
    if (str_contains(json_encode($body), 'FAILME')) {
        http_response_code(500);
        echo json_encode(['status' => 500, 'error' => 'Internal Server Error', 'response' => ['message' => 'boom']]);
        return;
    }
    echo json_encode([
        'key' => ['remoteJid' => ($body['number'] ?? '') . '@s.whatsapp.net', 'fromMe' => true, 'id' => 'FAKE' . strtoupper(bin2hex(random_bytes(6)))],
        'status' => 'PENDING',
        'messageTimestamp' => (string) time(),
    ]);
    return;
}
if ($path === '/chat/getBase64FromMediaMessage/velonet' && $method === 'POST') {
    if (($body['message']['key']['id'] ?? '') === 'NODOWNLOAD') {
        http_response_code(400);
        echo json_encode(['status' => 400, 'error' => 'Bad Request', 'response' => ['message' => ['no media']]]);
        return;
    }
    echo json_encode(['mediaType' => 'imageMessage', 'fileName' => 'foto.png', 'mimetype' => 'image/png', 'base64' => base64_encode($png)]);
    return;
}
// Estado de la conexion simulado (archivo): open (por defecto) | connecting | close. POST /__scan simula que se escaneo el QR.
$stateFile = ($log) . '.state';
$state = is_file($stateFile) ? trim((string) file_get_contents($stateFile)) : 'open';
$setState = static function (string $s) use ($stateFile, &$state): void { $state = $s; file_put_contents($stateFile, $s); };

if ($path === '/__scan' && $method === 'POST') {
    $setState('open');
    echo json_encode(['state' => 'open']);
    return;
}
if ($path === '/__state' && $method === 'POST') {
    $setState((string) ($body['state'] ?? 'open'));
    echo json_encode(['state' => $state]);
    return;
}
if ($path === '/instance/connectionState/velonet' && $method === 'GET') {
    echo json_encode(['instance' => ['instanceName' => 'velonet', 'state' => $state]]);
    return;
}
if ($path === '/instance/connect/velonet' && $method === 'GET') {
    if ($state === 'open') {
        echo json_encode(['instance' => ['instanceName' => 'velonet', 'state' => 'open']]);
        return;
    }
    $setState('connecting');
    $number = $_GET['number'] ?? null;
    echo json_encode(['pairingCode' => $number ? 'WXYZ1234' : null, 'code' => '2@fakeqrstring', 'base64' => 'data:image/png;base64,' . base64_encode($png), 'count' => 1]);
    return;
}
if ($path === '/instance/logout/velonet' && $method === 'DELETE') {
    $setState('close');
    echo json_encode(['status' => 'SUCCESS', 'error' => false, 'response' => ['message' => 'Instance logged out']]);
    return;
}
if ($path === '/instance/restart/velonet' && $method === 'POST') {
    $setState('close');
    echo json_encode(['instance' => ['instanceName' => 'velonet', 'state' => 'close']]);
    return;
}
if ($path === '/group/fetchAllGroups/velonet' && $method === 'GET') {
    echo json_encode([['id' => '120363000000000001@g.us', 'subject' => 'Velonet Soporte', 'size' => 15], ['id' => '120363000000000002@g.us', 'subject' => 'Familia', 'size' => 4]]);
    return;
}
if ($path === '/instance/fetchInstances' && $method === 'GET') {
    echo json_encode([['name' => 'velonet', 'connectionStatus' => $state, 'ownerJid' => '5492302123456@s.whatsapp.net', 'profileName' => 'Velonet Soporte']]);
    return;
}
http_response_code(404);
echo json_encode(['status' => 404, 'error' => 'Not Found']);
