<?php
declare(strict_types=1);

/**
 * Receptor de webhooks de Evolution API.
 * Seguridad: token secreto en la URL (?token=...) comparado en tiempo constante. Configurar en Evolution:
 *   https://TU-DOMINIO/webhook.php?token=WEBHOOK_TOKEN
 * Flujo: guarda el evento crudo (idempotente), responde 200 rapido y procesa despues de cerrar la conexion.
 * Si el procesamiento falla, bin/process-events.php (cron) lo reintenta.
 */
require __DIR__ . '/../src/bootstrap.php';

use Chat\Core\Config;
use Chat\Core\Http;
use Chat\Core\Log;
use Chat\Services\ChatService;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    Http::error('Metodo no permitido', 405);
}
$expected = Config::get('WEBHOOK_TOKEN');
if (!$expected || strlen($expected) < 16) {
    Http::error('WEBHOOK_TOKEN no configurado en el servidor', 503);
}
if (!hash_equals($expected, (string) ($_GET['token'] ?? ''))) {
    Log::error('webhook', 'Token de webhook invalido', ['ip' => Http::ip()]);
    Http::error('No autorizado', 401);
}

$raw = file_get_contents('php://input') ?: '';
if (strlen($raw) > 8 * 1048576) {
    Http::error('Payload demasiado grande', 413);
}
$payload = json_decode($raw, true);
if (!is_array($payload)) {
    Http::error('JSON invalido', 400);
}

try {
    $service = new ChatService();
    $eventId = $service->storeWebhook($payload, $raw);
} catch (\Throwable $e) {
    Log::error('webhook', 'No se pudo guardar el evento: ' . $e->getMessage());
    Http::error('Error interno', 500); // Evolution podra reintentar
}

// Responder ya; procesar despues de cerrar la conexion.
ignore_user_abort(true);
@set_time_limit(120);
http_response_code(200);
header('Content-Type: application/json');
header('Connection: close');
$body = json_encode(['ok' => true, 'duplicate' => $eventId === null]);
header('Content-Length: ' . strlen($body));
echo $body;
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    while (ob_get_level() > 0) {
        @ob_end_flush();
    }
    flush();
}

if ($eventId !== null) {
    $service->processEvent($eventId);
}
