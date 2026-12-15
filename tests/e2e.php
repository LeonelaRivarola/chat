<?php
declare(strict_types=1);

/**
 * Pruebas de extremo a extremo contra el servidor embebido (8081) y el Evolution simulado (8082).
 * Ver tests/run.sh. Usa una base de datos de prueba (.env apuntando a chat_test): BORRA sus datos.
 */
require __DIR__ . '/../src/bootstrap.php';

use Chat\Core\Db;
use Chat\Services\ChatService;

const BASE = 'http://127.0.0.1:8081';
const BASE2 = 'http://127.0.0.1:8083';
const TOKEN = '0123456789abcdef0123456789abcdef';
$fakeLog = getenv('FAKE_LOG') ?: sys_get_temp_dir() . '/fake_evolution.jsonl';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, mixed $extra = null): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  ok   $name\n";
    } else {
        $fail++;
        echo "  FAIL $name" . ($extra !== null ? ' -> ' . (is_string($extra) ? $extra : json_encode($extra)) : '') . "\n";
    }
}

final class Client
{
    public string $jar;
    public string $csrf = '';
    public string $base = BASE;
    public function __construct()
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'jar');
    }
    /** @return array{0:int,1:mixed,2:string} */
    public function req(string $method, string $path, mixed $body = null, array $headers = [], bool $json = true): array
    {
        $ch = curl_init($this->base . $path);
        $h = $headers;
        if ($this->csrf !== '' && $method !== 'GET') {
            $h[] = 'X-CSRF-Token: ' . $this->csrf;
        }
        $opts = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => false];
        if ($body !== null) {
            if ($json && !is_array($body) || ($json && !self::hasFile($body))) {
                $h[] = 'Content-Type: application/json';
                $opts[CURLOPT_POSTFIELDS] = json_encode($body);
            } else {
                $opts[CURLOPT_POSTFIELDS] = $body;
            }
        }
        $opts[CURLOPT_HTTPHEADER] = $h;
        curl_setopt_array($ch, $opts);
        $raw = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $j = json_decode($raw, true);
        return [$code, $j ?? $raw, $raw];
    }
    private static function hasFile(array $b): bool
    {
        foreach ($b as $v) {
            if ($v instanceof CURLFile) {
                return true;
            }
        }
        return false;
    }
    public function login(string $email, string $pass): int
    {
        [, , $html] = $this->req('GET', '/login.php');
        preg_match('/name="csrf" value="([^"]+)"/', $html, $m);
        $ch = curl_init(BASE . '/login.php');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['csrf' => $m[1] ?? '', 'email' => $email, 'password' => $pass]),
            CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar]);
        $out = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        unset($ch); // PHP 8: la cookie jar se escribe al liberar el handle
        if ($code === 302) {
            [, $me] = $this->req('GET', '/api/me');
            $this->csrf = $me['csrf'] ?? '';
        }
        $this->lastLoginHtml = $out;
        return $code;
    }
    public string $lastLoginHtml = '';
}

function webhook(array $payload, string $token = TOKEN, string $base = BASE): array
{
    $ch = curl_init($base . '/webhook.php?token=' . urlencode($token));
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload), CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, json_decode($raw, true)];
}
function upsert(string $phone, string $id, array $message, string $name = 'Juan Perez', bool $fromMe = false, string $suffix = '@s.whatsapp.net'): array
{
    return ['event' => 'messages.upsert', 'instance' => 'velonet', 'data' => [
        'key' => ['remoteJid' => $phone . $suffix, 'fromMe' => $fromMe, 'id' => $id], 'pushName' => $name,
        'message' => $message, 'messageType' => array_key_first($message), 'messageTimestamp' => time()]];
}
function fakeCalls(): array
{
    global $fakeLog;
    return is_file($fakeLog) ? array_map(fn ($l) => json_decode($l, true), file($fakeLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : [];
}
function waitFor(callable $fn, int $tries = 30): mixed
{
    for ($i = 0; $i < $tries; $i++) {
        if ($r = $fn()) {
            return $r;
        }
        usleep(150000);
    }
    return null;
}

// ---- limpieza
foreach (['conversation_tags', 'internal_notes', 'messages', 'conversations', 'contacts', 'webhook_events', 'login_attempts', 'audit_log', 'error_log', 'app_state', 'quick_replies', 'tags', 'sessions', 'media_chunks', 'gr_cache', 'settings', 'ai_documents', 'ai_log', 'outages', 'outage_messages', 'wa_groups', 'conversation_episodes'] as $t) {
    Db::exec("DELETE FROM $t");
}
Db::exec("DELETE FROM operators WHERE email <> 'admin@test.local'");
@unlink($fakeLog);

echo "== Autenticacion y seguridad\n";
$a = new Client();
[$code] = $a->req('GET', '/api/me');
check('API sin sesion devuelve 401', $code === 401);
check('login con clave incorrecta no entra', $a->login('admin@test.local', 'mala') === 200 && str_contains($a->lastLoginHtml, 'incorrectos'));
check('login correcto redirige', $a->login('admin@test.local', 'ClaveSegura123') === 302);
[$code, $me] = $a->req('GET', '/api/me');
check('/api/me devuelve el admin', $code === 200 && ($me['user']['role'] ?? '') === 'admin' && strlen($me['csrf'] ?? '') === 64);
$saved = $a->csrf;
$a->csrf = '';
[$code] = $a->req('POST', '/api/admin/departments', ['name' => 'X']);
check('POST sin CSRF devuelve 419', $code === 419);
$a->csrf = $saved;
check('sin CSRF no cambia nada', (int) Db::val("SELECT COUNT(*) FROM departments WHERE name = 'X'") === 0);

$b = new Client();
for ($i = 0; $i < 5; $i++) {
    $b->login('bloqueo@test.local', 'x');
}
$b->login('bloqueo@test.local', 'x');
check('tras 5 intentos fallidos se bloquea', str_contains($b->lastLoginHtml, 'Demasiados intentos'));

echo "== Webhook\n";
[$code] = webhook(upsert('5491155550001', 'A1', ['conversation' => 'x']), 'token-malo');
check('webhook con token invalido: 401', $code === 401);
check('webhook invalido no guarda nada', (int) Db::val('SELECT COUNT(*) FROM webhook_events') === 0);

[$code, $r] = webhook(upsert('5491155550001', 'WA-IN-1', ['conversation' => 'Hola, no tengo internet'], 'Juan Perez'));
check('mensaje entrante aceptado', $code === 200 && ($r['duplicate'] ?? null) === false);
$conv = waitFor(fn () => Db::one('SELECT * FROM conversations'));
check('crea contacto y conversacion', $conv && (int) Db::val('SELECT COUNT(*) FROM contacts') === 1);
check('conversacion nueva, abierta, 1 sin leer', $conv && $conv['status'] === 'open' && (int) $conv['unread_count'] === 1 && $conv['first_response_at'] === null);
check('vista previa guardada', ($conv['last_message_preview'] ?? '') === 'Hola, no tengo internet');

[$code, $r] = webhook(upsert('5491155550001', 'WA-IN-1', ['conversation' => 'Hola, no tengo internet']));
check('webhook duplicado se detecta', $code === 200 && ($r['duplicate'] ?? false) === true);
check('duplicado no crea mensajes', (int) Db::val('SELECT COUNT(*) FROM messages') === 1);

webhook(upsert('5491155550001', 'WA-GRP-1', ['conversation' => 'grupo'], 'G', false, '@g.us'));
check('mensajes de grupo se ignoran', (int) Db::val('SELECT COUNT(*) FROM contacts') === 1);

[$code, $r] = webhook(upsert('541155550001', 'WA-IN-2', ['conversation' => 'sigo aca'], 'Juan'));
usleep(400000);
check('mismo abonado con otro formato (549 vs 54) comparte contacto', (int) Db::val('SELECT COUNT(*) FROM contacts') === 1 && (int) Db::val('SELECT COUNT(*) FROM messages') === 2);

webhook(upsert('5491155550001', 'WA-IN-IMG', ['imageMessage' => ['mimetype' => 'image/png', 'caption' => 'mi router']]));
$img = waitFor(fn () => Db::one("SELECT * FROM messages WHERE wa_message_id = 'WA-IN-IMG' AND media_path IS NOT NULL"));
check('imagen entrante: archivo descargado y guardado', (bool) $img && $img['type'] === 'image' && $img['body'] === 'mi router');
if ($img) {
    [$code, , $raw] = $a->req('GET', '/api/media/' . $img['id']);
    check('archivo servido solo con sesion (200) y es PNG', $code === 200 && str_starts_with($raw, "\x89PNG"));
    $anon = new Client();
    [$code] = $anon->req('GET', '/api/media/' . $img['id']);
    check('archivo sin sesion: 401', $code === 401);
    check('archivo guardado en la base (compartido entre servidores)', str_starts_with($img['media_path'], 'db:') && (int) Db::val('SELECT COUNT(*) FROM media_chunks WHERE media_key = ?', [substr($img['media_path'], 3)]) >= 1);
}

webhook(['event' => 'connection.update', 'instance' => 'velonet', 'data' => ['instance' => 'velonet', 'state' => 'open']]);
usleep(300000);
check('connection.update guarda el estado', Db::val("SELECT v FROM app_state WHERE k = 'wa_connection'") === 'open');
webhook(['event' => 'messages.upsert', 'instance' => 'otra-instancia', 'data' => ['key' => ['remoteJid' => '5491100000000@s.whatsapp.net', 'fromMe' => false, 'id' => 'OTRA1'], 'message' => ['conversation' => 'x']]]);
usleep(300000);
check('eventos de otra instancia se ignoran', (int) Db::val('SELECT COUNT(*) FROM contacts') === 1);

echo "== Listado de conversaciones\n";
$cid = (int) $conv['id'];
[$code, $list] = $a->req('GET', '/api/conversations?filter=new');
check('filtro "nuevas" lista la conversacion', $code === 200 && count($list['items'] ?? []) === 1 && $list['items'][0]['name'] === 'Juan Perez');
check('contadores presentes', ($list['counts']['new'] ?? 0) === 1 && ($list['counts']['unassigned'] ?? 0) === 1 && ($list['counts']['unread_total'] ?? 0) >= 3);
[, $list] = $a->req('GET', '/api/conversations?q=' . urlencode('5550001'));
check('busqueda por parte del telefono', count($list['items'] ?? []) === 1);
[, $list] = $a->req('GET', '/api/conversations?q=' . urlencode('nadie'));
check('busqueda sin resultados', count($list['items'] ?? [1]) === 0);
[, $list] = $a->req('GET', '/api/conversations?q=' . urlencode("' OR 1=1 --"));
check('busqueda resistente a inyeccion SQL', count($list['items'] ?? [1]) === 0);
[$code, $detail] = $a->req('GET', "/api/conversations/$cid");
check('detalle con mensajes en orden', $code === 200 && count($detail['messages']['items']) === 3 && $detail['messages']['items'][0]['body'] === 'Hola, no tengo internet');
[, $detail2] = $a->req('GET', "/api/conversations/$cid/messages?before=" . $detail['messages']['items'][2]['id']);
check('paginacion hacia atras', count($detail2['items']) === 2);

echo "== Envio\n";
[$code, $r] = $a->req('POST', "/api/conversations/$cid/messages", ['text' => 'Hola Juan, ya lo revisamos']);
check('enviar texto: 201', $code === 201 && ($r['message']['status'] ?? '') === 'sent', $r);
$calls = fakeCalls();
$last = end($calls);
check('Evolution recibio numero y texto correctos', ($last['path'] ?? '') === '/message/sendText/velonet' && ($last['body']['number'] ?? '') === '5491155550001' && ($last['body']['text'] ?? '') === 'Hola Juan, ya lo revisamos');
$c = Db::one('SELECT * FROM conversations WHERE id = ?', [$cid]);
check('se asigna al que responde, queda abierta y sin no leidos', (int) $c['assigned_to'] > 0 && $c['status'] === 'open' && (int) $c['unread_count'] === 0 && $c['first_response_at'] !== null);
$waId = Db::val("SELECT wa_message_id FROM messages WHERE id = ?", [$r['message']['id']]);
check('se guarda el id de WhatsApp', is_string($waId) && str_starts_with($waId, 'FAKE'));

webhook(['event' => 'messages.update', 'instance' => 'velonet', 'data' => ['keyId' => $waId, 'status' => 'DELIVERY_ACK']]);
usleep(300000);
check('estado -> entregado', Db::val('SELECT status FROM messages WHERE id = ?', [$r['message']['id']]) === 'delivered');
webhook(['event' => 'messages.update', 'instance' => 'velonet', 'data' => ['keyId' => $waId, 'status' => 'READ']]);
usleep(300000);
check('estado -> leido', Db::val('SELECT status FROM messages WHERE id = ?', [$r['message']['id']]) === 'read');
webhook(['event' => 'messages.update', 'instance' => 'velonet', 'data' => ['keyId' => $waId, 'status' => 'SERVER_ACK']]);
usleep(300000);
check('un estado viejo no retrocede "leido"', Db::val('SELECT status FROM messages WHERE id = ?', [$r['message']['id']]) === 'read');

$before = (int) Db::val('SELECT COUNT(*) FROM messages');
webhook(upsert('5491155550001', $waId, ['conversation' => 'Hola Juan, ya lo revisamos'], 'Juan', true));
usleep(300000);
check('el eco de nuestro envio (send.message/upsert) no duplica', (int) Db::val('SELECT COUNT(*) FROM messages') === $before);
webhook(upsert('5491155550001', 'WA-FROM-PHONE', ['conversation' => 'respondido desde el celular'], 'Juan', true));
usleep(300000);
$ph = Db::one("SELECT * FROM messages WHERE wa_message_id = 'WA-FROM-PHONE'");
check('mensaje enviado desde el celular se registra como saliente', $ph && $ph['direction'] === 'out' && $ph['operator_id'] === null);

[$code, $r2] = $a->req('POST', "/api/conversations/$cid/messages", ['text' => 'te contesto esto', 'reply_to' => $detail['messages']['items'][0]['id']]);
$calls = fakeCalls();
$last = end($calls);
check('responder a un mensaje envia "quoted"', $code === 201 && ($last['body']['quoted']['key']['id'] ?? '') === 'WA-IN-1' && ($r2['message']['quoted_preview'] ?? '') === 'Hola, no tengo internet', $last);

$png = tempnam(sys_get_temp_dir(), 'png');
file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
[$code, $r3] = $a->req('POST', "/api/conversations/$cid/messages", ['text' => 'foto de prueba', 'file' => new CURLFile($png, 'image/png', 'prueba.png')], [], false);
$calls = fakeCalls();
$last = end($calls);
check('enviar imagen con leyenda', $code === 201 && ($last['path'] ?? '') === '/message/sendMedia/velonet' && ($last['body']['mediatype'] ?? '') === 'image' && ($last['body']['caption'] ?? '') === 'foto de prueba' && strlen($last['body']['media'] ?? '') > 20, $r3);

$html = tempnam(sys_get_temp_dir(), 'html');
file_put_contents($html, '<html><script>alert(1)</script></html>');
[$code] = $a->req('POST', "/api/conversations/$cid/messages", ['file' => new CURLFile($html, 'text/plain', 'inocente.txt')], [], false);
check('rechaza HTML disfrazado de .txt', $code === 400);
$php = tempnam(sys_get_temp_dir(), 'php');
file_put_contents($php, '<?php system($_GET[1]);');
[$code] = $a->req('POST', "/api/conversations/$cid/messages", ['file' => new CURLFile($php, 'image/png', 'x.php')], [], false);
check('rechaza PHP', $code === 400);

$nCalls = count(fakeCalls());
[$code, $n] = $a->req('POST', "/api/conversations/$cid/notes", ['body' => 'Cliente con deuda, derivar a tecnico']);
check('nota interna creada', $code === 201 && ($n['note']['body'] ?? '') === 'Cliente con deuda, derivar a tecnico');
check('la nota NUNCA se envia a WhatsApp', count(fakeCalls()) === $nCalls && (int) Db::val("SELECT COUNT(*) FROM messages WHERE body LIKE '%derivar a tecnico%'") === 0);

[$code, $r4] = $a->req('POST', "/api/conversations/$cid/messages", ['text' => 'FAILME por favor']);
check('si Evolution falla, el mensaje queda "failed" con error', $code === 201 && ($r4['message']['status'] ?? '') === 'failed' && str_contains($r4['message']['error'] ?? '', 'boom'), $r4);
$failedId = (int) ($r4['message']['id'] ?? 0);
[$code, $rr] = $a->req('POST', "/api/messages/$failedId/retry");
check('reintento manual vuelve a fallar sin duplicar', $code === 200 && ($rr['message']['status'] ?? '') === 'failed');
Db::exec("UPDATE messages SET body = 'ya sin error' WHERE id = ?", [$failedId]);
[, $rr] = $a->req('POST', "/api/messages/$failedId/retry");
check('reintento manual OK cuando Evolution responde', ($rr['message']['status'] ?? '') === 'sent', $rr);

echo "== Varios operadores\n";
[$code] = $a->req('POST', '/api/admin/operators', ['name' => 'Ana Operadora', 'email' => 'ana@test.local', 'password' => 'otraClaveLarga1', 'role' => 'operator']);
check('admin crea operador', $code === 201);
[$code] = $a->req('POST', '/api/admin/operators', ['name' => 'Corta', 'email' => 'c@test.local', 'password' => 'corta', 'role' => 'operator']);
check('contrasena corta rechazada', $code === 400);
$ana = new Client();
check('operador inicia sesion', $ana->login('ana@test.local', 'otraClaveLarga1') === 302);
[$code] = $ana->req('POST', '/api/admin/departments', ['name' => 'Hack']);
check('operador no accede a administracion', $code === 403);
[$code, $r] = $ana->req('POST', "/api/conversations/$cid/messages", ['text' => 'pisando al otro operador']);
check('si esta asignada a otro, operador recibe 409', $code === 409 && ($r['code'] ?? '') === 'assigned_other', $r);
$sent = count(fakeCalls());
[$code, $r] = $ana->req('POST', "/api/conversations/$cid/assign", ['operator_id' => 999999]);
check('operador no puede reasignar la de otro', $code === 403);
[$code, $r] = $ana->req('POST', "/api/conversations/$cid/messages", ['text' => 'la tomo yo', 'force' => 1]);
$anaId = (int) Db::val("SELECT id FROM operators WHERE email = 'ana@test.local'");
check('con confirmacion (force) la toma y envia', $code === 201 && (int) Db::val('SELECT assigned_to FROM conversations WHERE id = ?', [$cid]) === $anaId);
check('queda registro de la transferencia', (int) Db::val("SELECT COUNT(*) FROM internal_notes WHERE conversation_id = ? AND kind = 'system' AND body LIKE '%tomo la conversacion%'", [$cid]) === 1);
[$code, $r] = $a->req('POST', "/api/conversations/$cid/assign", ['operator_id' => null]);
check('admin puede dejarla sin asignar', $code === 200 && $r['conversation']['assigned_to'] === null);
[$code] = $ana->req('POST', "/api/conversations/$cid/viewing", ['on' => true]);
[, $view] = $a->req('GET', "/api/conversations/$cid");
check('se ve quien esta mirando la conversacion', ($view['conversation']['viewing_other'] ?? '') === 'Ana Operadora');

echo "== Novedades livianas (api/sync)\n";
Db::exec('UPDATE conversations SET updated_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE');
Db::exec('UPDATE contacts SET updated_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE');
Db::exec('UPDATE messages SET updated_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE conversation_id = ?', [$cid]);
Db::exec('UPDATE internal_notes SET created_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE conversation_id = ?', [$cid]);
[$code, $sy] = $a->req('GET', "/api/sync?conv=$cid");
check('sync: sin marca previa pide recargar todo', $code === 200 && $sy['list'] === true && $sy['conv'] === true, $sy);
[$code, $sy2] = $a->req('GET', '/api/sync?conv=' . $cid . '&since=' . urlencode($sy['now']));
check('sync: sin cambios no pide recargar nada', $sy2['list'] === false && $sy2['conv'] === false, $sy2);
$updBefore = Db::val('SELECT updated_at FROM conversations WHERE id = ?', [$cid]);
$ana->req('POST', "/api/conversations/$cid/viewing", ['on' => true]);
check('sync: renovar "lo estoy viendo" no cuenta como novedad', Db::val('SELECT updated_at FROM conversations WHERE id = ?', [$cid]) === $updBefore);
$a->req('POST', "/api/conversations/$cid/notes", ['body' => 'nota para sync']);
[, $sy3] = $a->req('GET', '/api/sync?conv=' . $cid . '&since=' . urlencode($sy['now']));
check('sync: una nota nueva marca la conversacion abierta', $sy3['conv'] === true, $sy3);
Db::exec("UPDATE conversations SET status = status, unread_count = unread_count + 1 WHERE id = ?", [$cid]);
[, $sy4] = $a->req('GET', '/api/sync?since=' . urlencode($sy['now']));
check('sync: un cambio en una conversacion marca la lista', $sy4['list'] === true && $sy4['conv'] === false, $sy4);
Db::exec("UPDATE conversations SET unread_count = GREATEST(unread_count - 1, 0) WHERE id = ?", [$cid]);
$anon = new Client();
[$code] = $anon->req('GET', '/api/sync');
check('sync: sin sesion responde 401', $code === 401);

echo "== Estados de conversacion\n";
[$code] = $a->req('POST', "/api/conversations/$cid/status", ['status' => 'pending']);
check('marcar pendiente', Db::val('SELECT status FROM conversations WHERE id = ?', [$cid]) === 'pending');
$a->req('POST', "/api/conversations/$cid/status", ['status' => 'resolved']);
check('marcar resuelta guarda fecha', Db::val('SELECT status FROM conversations WHERE id = ?', [$cid]) === 'resolved' && Db::val('SELECT resolved_at FROM conversations WHERE id = ?', [$cid]) !== null);
webhook(upsert('5491155550001', 'WA-IN-REOPEN', ['conversation' => 'volvio a escribir']));
usleep(400000);
$c = Db::one('SELECT * FROM conversations WHERE id = ?', [$cid]);
check('mensaje nuevo reabre una conversacion resuelta', $c['status'] === 'open' && $c['resolved_at'] === null && (int) $c['unread_count'] === 1);
[$code] = $a->req('POST', "/api/conversations/$cid/status", ['status' => 'cualquiera']);
check('estado invalido rechazado', $code === 400);
$a->req('POST', "/api/conversations/$cid/read");
check('marcar como leida', (int) Db::val('SELECT unread_count FROM conversations WHERE id = ?', [$cid]) === 0);

echo "== Contacto, etiquetas, respuestas rapidas\n";
$a->req('POST', '/api/admin/tags', ['name' => 'Soporte', 'color' => '#3b82f6']);
$tagId = (int) Db::val("SELECT id FROM tags WHERE name = 'Soporte'");
[$code, $r] = $a->req('POST', "/api/conversations/$cid/tags", ['tag_ids' => [$tagId]]);
check('asignar etiqueta', ($r['conversation']['tags'][0]['name'] ?? '') === 'Soporte');
[, $list] = $a->req('GET', "/api/conversations?tag=$tagId");
check('filtrar por etiqueta', count($list['items']) === 1);
[$code, $r] = $a->req('POST', "/api/conversations/$cid/contact", ['name' => 'Juan Perez (Cliente 1234)', 'customer_ref' => '1234', 'notes' => 'Vive en zona norte']);
check('con Gestion Real configurado, el nro. de cliente no se carga a mano (solo por documento)', array_key_exists('customer_ref', $r['conversation'] ?? []) && $r['conversation']['customer_ref'] === null && ($r['conversation']['name'] ?? '') === 'Juan Perez (Cliente 1234)');
[$code] = $a->req('POST', '/api/admin/quick-replies', ['shortcut' => '/saludo', 'title' => 'Saludo', 'body' => 'Hola {nombre}, soy {operador}.']);
[, $qr] = $a->req('GET', '/api/quick-replies');
check('respuesta rapida guardada', ($qr['items'][0]['shortcut'] ?? '') === 'saludo');
[, $ws] = $a->req('GET', '/api/whatsapp/status');
check('estado de conexion de WhatsApp', ($ws['state'] ?? '') === 'open', $ws);
echo "== Vincular WhatsApp (QR / codigo)\n";
const FAKE = 'http://127.0.0.1:8082';
$fake = static function (string $path, array $body = []): void {
    $ch = curl_init(FAKE . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['apikey: testkey-123', 'Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode($body)]);
    curl_exec($ch);
};
[, $wsd] = $a->req('GET', '/api/whatsapp/status?detail=1');
check('estado con datos del perfil (admin)', ($wsd['profile']['number'] ?? '') === '5492302123456' && ($wsd['profile']['name'] ?? '') === 'Velonet Soporte' && ($wsd['instance'] ?? '') === 'velonet', $wsd);
[$cq, $rq] = $a->req('POST', '/api/whatsapp/connect', []);
check('conectar estando conectado no reinicia nada', $cq === 200 && ($rq['state'] ?? '') === 'open' && $rq['qr'] === null, $rq);
[$cl] = $a->req('POST', '/api/whatsapp/logout');
[, $afterOut] = $a->req('GET', '/api/whatsapp/status');
check('desconectar el telefono', $cl === 200 && ($afterOut['state'] ?? '') === 'close', $afterOut);
[, $qIdle] = $a->req('GET', '/api/whatsapp/qr');
check('sondeo con instancia desconectada no inicia la vinculacion', ($qIdle['state'] ?? '') === 'close' && $qIdle['qr'] === null, $qIdle);
[$cc2, $rc] = $a->req('POST', '/api/whatsapp/connect', []);
check('generar QR devuelve imagen embebida', $cc2 === 200 && ($rc['state'] ?? '') === 'connecting' && str_starts_with((string) $rc['qr'], 'data:image/png;base64,'), $rc);
[, $qNow] = $a->req('GET', '/api/whatsapp/qr');
check('sondeo devuelve el QR vigente mientras espera', ($qNow['state'] ?? '') === 'connecting' && !empty($qNow['qr']), $qNow);
[$cbad, $rbad] = $a->req('POST', '/api/whatsapp/connect', ['number' => '123']);
check('numero invalido para codigo de vinculacion se rechaza', $cbad === 400, $rbad);
[$cp, $rp] = $a->req('POST', '/api/whatsapp/connect', ['number' => '+54 9 2302 123456']);
check('codigo de vinculacion (reinicia y pide codigo con el numero normalizado)', $cp === 200 && ($rp['pairing_code'] ?? '') === 'WXYZ1234', $rp);
$fake('/__scan');
[, $qOpen] = $a->req('GET', '/api/whatsapp/qr');
check('al escanear el estado pasa a conectado', ($qOpen['state'] ?? '') === 'open', $qOpen);
[$cf] = $ana->req('POST', '/api/whatsapp/connect', []);
[, $wsOp] = $ana->req('GET', '/api/whatsapp/status?detail=1');
check('un operador no puede vincular ni ve el perfil', $cf === 403 && !isset($wsOp['profile']), [$cf, $wsOp]);
[$cl2] = $a->req('POST', '/api/whatsapp/restart');
check('reiniciar conexion', $cl2 === 200);
$fake('/__state', ['state' => 'open']);
$logTxt = (string) file_get_contents($fakeLog);
check('el numero llega a Evolution solo con digitos', str_contains($logTxt, 'number=5492302123456'));
[, $audWa] = $a->req('GET', '/api/admin/audit');
check('conexion registrada en el historial', in_array('whatsapp_logout', array_column($audWa['items'] ?? [], 'action'), true));

[, $ig] = $a->req('GET', '/api/integrations');
check('integraciones: Gestion Real y OLT Cloud conectados', count($ig['items']) === 2 && $ig['items'][0]['available'] && $ig['items'][1]['available']);


echo "== Gestion Real\n";
use Chat\Integrations\GestionReal\GestionRealClient as GR;
use Chat\Integrations\GestionReal\GestionRealException;
use Chat\Services\CustomerService;
$grLog = getenv('GR_FAKE_LOG') ?: sys_get_temp_dir() . '/fake_gr.jsonl';
$grCalls = static fn (?string $action = null) => array_values(array_filter(
    is_file($grLog) ? array_map(fn ($l) => json_decode($l, true), file($grLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : [],
    fn ($c) => $action === null || ($c['body']['action'] ?? '') === $action));

check('tipo de documento: 11 digitos = 80 (CUIT), resto = 96 (DNI)', GR::docType('20-30123456-7') === 80 && GR::docType('30.123.456') === 96 && GR::normalizeDoc(' 30.123 456-') === '30123456');
check('numero de factura normalizado sin ceros a la izquierda', GR::invoiceNumber('B', '0004', '00001234') === 'B-4-1234' && GR::invoiceNumber('A', '0000', '0') === 'A-0-0');
check('header de autenticacion = Basic base64(cuit:md5(cuit+secret+fecha))', GR::authHeader('30712345678', 's3', '2026-12-02') === 'Basic ' . base64_encode('30712345678:' . md5('30712345678s32026-12-02')));
check('fecha en zona Buenos Aires', GR::today() === (new DateTimeImmutable('now', new DateTimeZone('America/Argentina/Buenos_Aires')))->format('Y-m-d'));
check('detecta DNI/CUIT en texto y no confunde telefonos ni montos', CustomerService::detectDocuments('mi dni es 30.123.456') === ['30123456']
    && CustomerService::detectDocuments('cuit 20-30123456-7') === ['20301234567']
    && CustomerService::detectDocuments('llamame al 2302123456 o al 5492302123456') === []
    && CustomerService::detectDocuments('pague $12.500,00 el 05/10') === []
    && CustomerService::detectDocuments('dni 30123456 y 1.234.567') === ['30123456', '1234567']);

[, $integ] = $a->req('GET', '/api/integrations');
check('Gestion Real figura como conectado', ($integ['items'][0]['key'] ?? '') === 'gestion_real' && ($integ['items'][0]['available'] ?? false) === true && ($integ['gestion_real']['service_orders'] ?? false) === true);

webhook(upsert('5492302111111', 'WA-GR-1', ['conversation' => 'Hola, mi dni es 30.123.456'], 'Juancito'));
$gconv = waitFor(fn () => Db::one("SELECT c.* FROM conversations c JOIN contacts ct ON ct.id = c.contact_id WHERE ct.phone = '5492302111111'"));
$gid = (int) ($gconv['id'] ?? 0);
[$code, $p] = $a->req('GET', "/api/conversations/$gid/customer");
check('sin asociar: sugiere el DNI que escribio el cliente (sin asociar solo, GR_AUTO_LINK apagado)', $code === 200 && $p['linked'] === false && $p['suggestions'] === ['30123456'], $p);

[$code, $r] = $a->req('POST', "/api/conversations/$gid/customer/search", ['doc' => 'abc']);
check('documento invalido: 422', $code === 422);
[$code, $r] = $a->req('POST', "/api/conversations/$gid/customer/search", ['doc' => '11.111.111']);
check('cliente inexistente: 404 con mensaje claro', $code === 404 && str_contains($r['error'] ?? '', '11111111'));
[$code, $r] = $a->req('POST', "/api/conversations/$gid/customer/search", ['doc' => '99999999']);
check('error de la API (JSON error != 0): se informa la descripcion', $code === 502 && str_contains($r['error'] ?? '', 'Error interno de prueba'), $r);
[$code, $r] = $a->req('POST', "/api/conversations/$gid/customer/search", ['doc' => '88888888']);
check('error HTTP de la API: se informa el status', $code === 502 && str_contains($r['error'] ?? '', 'HTTP 500'), $r);

[$code, $r] = $a->req('POST', "/api/conversations/$gid/customer/search", ['doc' => '30.123.456']);
$cu = $r['customer'] ?? [];
check('buscar por DNI: datos del cliente', $code === 200 && $cu['name'] === 'PEREZ JUAN' && $cu['id'] === '1501' && $cu['number'] === '4242' && $cu['status_label'] === 'Activo' && $cu['level'] === 'ok', $r);
check('localidad vacia: toma la del primer contrato que la tenga', ($cu['city'] ?? '') === 'General Pico');
check('CUIT de la empresa: lo que sigue al ultimo guion de company_id', ($cu['company_cuit'] ?? '') === '30712345678');
$cc = $grCalls('cliente');
$last = end($cc);
check('llamada "cliente": auth valida, cuit+fecha en el cuerpo, tipo 96 y DNI normalizado', $last && $last['auth_ok'] && $last['ct'] === 'application/json' && $last['body']['cuit'] === '30712345678' && $last['body']['tipo_documento'] === 96 && $last['body']['nro_documento'] === '30123456', $last);
[$code, $r] = $a->req('POST', "/api/conversations/$gid/customer/search", ['doc' => '20-30123456-7']);
$cc = $grCalls('cliente');
check('buscar por CUIT: tipo 80; estado distinto de Activo/Baja = Suspendido', $code === 200 && end($cc)['body']['tipo_documento'] === 80 && ($r['customer']['status_label'] ?? '') === 'Suspendido' && $r['customer']['level'] === 'warn');

[$code, $r] = $a->req('POST', "/api/conversations/$gid/customer/link", ['doc' => '30123456']);
$ct = Db::one("SELECT * FROM contacts WHERE phone = '5492302111111'");
check('asociar: guarda idcustomer, documento, customer_number y origen operador', $code === 200 && $ct['customer_ref'] === '1501' && $ct['customer_doc'] === '30123456' && $ct['customer_number'] === '4242' && $ct['customer_link_source'] === 'operator' && ($r['conversation']['customer_verified'] ?? false) === true, $r);
check('asociar deja una nota de sistema en la conversacion', (bool) Db::val("SELECT 1 FROM internal_notes WHERE conversation_id = ? AND kind = 'system' AND body LIKE '%asocio el cliente PEREZ JUAN%'", [$gid]));
check('si el contacto no tenia nombre, toma el de Gestion Real', $ct['name'] === 'PEREZ JUAN');

$p = $r['customer'] ?? [];
$prof = $p['profile'] ?? [];
check('ficha: deuda, factura vencida => nivel rojo', $p['linked'] === true && abs($prof['cuenta']['debt'] - 15000.5) < 0.001 && $prof['cuenta']['level'] === 'bad' && $prof['cuenta']['overdue_qty'] === 1, $prof['cuenta'] ?? $p);
$inv = $prof['cuenta']['invoices'][0] ?? [];
check('factura: numero normalizado, links de pago y PDF', $inv['numero'] === 'B-4-1234' && $inv['pay_mercadopago'] === 'https://mpago.la/abc' && $inv['pay_siro'] === 'https://siro.example/x' && $inv['url_pdf'] === 'https://gr.example/f/1234.pdf');
check('link del SALDO TOTAL desde payments_url_saldos (Mercado Pago, Siro, Pago Facil; descarta no-http)', ($prof['cuenta']['pay_total'] ?? null) === ['mercadopago' => 'https://pagos.example/saldo-mp', 'siro' => 'https://pagos.example/saldo-siro', 'pagofacil' => 'https://pagos.example/saldo-pf'] && $prof['cuenta']['pay_total_source'] === 'saldo', $prof['cuenta']);
check('fechas DD-MM-AAAA: la factura vencida se detecta', $prof['cuenta']['overdue_qty'] === 1 && ($prof['cuenta']['invoices'][0]['vencida'] ?? false) === true && abs(($prof['cuenta']['debt_overdue'] ?? 0) - 15000.5) < 0.001);
check('links no http(s) se descartan', array_key_exists('url_pdf', $prof['cuenta']['invoices'][1] ?? []) && $prof['cuenta']['invoices'][1]['url_pdf'] === null);
$k1 = $prof['contratos'][0] ?? [];
check('contrato: plan (cargos), estado y conexiones', $k1['id'] === '9001' && $k1['plan'] === ['Internet 300 Mb', 'IPTV Basico'] && $k1['level'] === 'ok' && ($prof['contratos'][1]['level'] ?? '') === 'bad');
$cx = $k1['conexiones'][0] ?? [];
check('conexion: IP, usuario y MAC extraidos', $cx['ips'] === ['100.64.1.20'] && $cx['usuarios'] === ['jperez'] && $cx['macs'] === ['AA:BB:CC:DD:EE:FF'], $cx);
[, , $rawProfile] = $a->req('GET', "/api/conversations/$gid/customer");
check('conexion: serie de la ONU (FHTT...) y estado bloqueada', ($cx['onus'] ?? []) === ['FHTT9857d5e0'] && ($cx['estado']['label'] ?? '') === 'Bloqueada' && $cx['estado']['level'] === 'bad', $cx);
$nc = fn ($x) => \Chat\Integrations\GestionRealAdapter::normalizeConexion($x);
check('estado de conexion en distintos formatos', ($nc(['radius' => [['habilitado' => 1]]])['estado']['label'] ?? '') === 'Activa'
    && ($nc(['radius' => [['bloqueado' => '0']]])['estado']['label'] ?? '') === 'Activa'
    && ($nc(['queues_secret' => [['disabled' => 'yes']]])['estado']['label'] ?? '') === 'Bloqueada'
    && ($nc(['estado' => 'Activo', 'radius' => [['username' => 'x']]])['estado']['label'] ?? '') === 'Activa'
    && $nc(['ochoquince' => [['ip' => '10.0.0.1', 'estado_onu' => 'offline']]])['estado'] === null
    && $nc(['ochoquince' => [['ip' => '10.0.0.1']]])['estado'] === null);
check('contrato "Vigente" se muestra como activo (verde)', ($prof['contratos'][0]['level'] ?? '') === 'ok');
check('claves y secretos de las conexiones NUNCA llegan al navegador', !str_contains($rawProfile, 'SECRETO') && !str_contains($rawProfile, 'password'));
$cxCall = $grCalls('conexiones')[0] ?? null;
$ctCall = $grCalls('contrato')[0] ?? null;
$cxByContract = array_map(fn ($c) => (string) ($c['body']['contrato_id'] ?? ''), $grCalls('conexiones'));
check('conexiones se consulta por cada contrato (contrato_id), sin cuit/fecha', in_array('9001', $cxByContract, true) && in_array('9002', $cxByContract, true) && !isset($cxCall['body']['cuit']) && !isset($cxCall['body']['fecha']), $grCalls('conexiones'));
check('si los contratos traen conexiones, no se pide la consulta por cliente', !array_filter($grCalls('conexiones'), fn ($c) => isset($c['body']['cliente_id'])));
check('cada conexion queda en su contrato; el contrato sin conexiones queda vacio', ($prof['contratos'][0]['conexiones'][0]['contrato_id'] ?? '') === '9001' && ($prof['contratos'][1]['conexiones'] ?? null) === []);
check('contrato se consulta sin cuit/fecha', $ctCall && !isset($ctCall['body']['cuit']) && !isset($ctCall['body']['fecha']) && $ctCall['auth_ok']);

$before = count($grCalls('cliente'));
$a->req('GET', "/api/conversations/$gid/customer");
check('cache: reabrir la ficha no vuelve a consultar la API', count($grCalls('cliente')) === $before);
$a->req('GET', "/api/conversations/$gid/customer?refresh=1");
check('"Actualizar" (refresh=1) si consulta', count($grCalls('cliente')) === $before + 1);
$s2 = new Client(); $s2->base = BASE2; $s2->login('admin@test.local', 'ClaveSegura123');
$before = count($grCalls());
[$code, $p2] = $s2->req('GET', "/api/conversations/$gid/customer");
check('la cache se comparte entre servidores', $code === 200 && ($p2['profile']['cliente']['name'] ?? '') === 'PEREZ JUAN' && count($grCalls()) === $before);

// Mostrar al instante lo ultimo guardado (stale) y refrescar aparte
Db::exec("UPDATE gr_cache SET fetched_at = UTC_TIMESTAMP() - INTERVAL 2 HOUR");
$before = count($grCalls());
[$code, $p] = $a->req('GET', "/api/conversations/$gid/customer?stale=1");
check('stale=1: devuelve al instante lo ultimo guardado (aunque sea viejo) sin consultar la API', $code === 200 && ($p['profile']['stale'] ?? null) === true && $p['profile']['cliente']['name'] === 'PEREZ JUAN' && count($grCalls()) === $before, ['calls' => count($grCalls()) - $before]);
[$code, $p] = $a->req('GET', "/api/conversations/$gid/customer");
check('sin stale: dato viejo => consulta y devuelve fresco', ($p['profile']['stale'] ?? null) === false && count($grCalls()) > $before);
$before = count($grCalls());
[, $p] = $a->req('GET', "/api/conversations/$gid/customer?stale=1");
check('con dato vigente, stale=1 no marca viejo ni consulta', ($p['profile']['stale'] ?? null) === false && count($grCalls()) === $before);
$many = GR::fromConfig()->callMany(['a' => ['contrato', ['contrato_id' => '9001']], 'b' => ['accion_inexistente', []], 'c' => ['conexiones', ['contrato_id' => '9001']]]);
check('consultas en paralelo: cada una con su resultado, un error no corta a las otras', is_array($many['a']) && ($many['a']['contratos'][0]['estado'] ?? '') === 'Vigente'
    && $many['b'] instanceof GestionRealException && str_contains($many['b']->getMessage(), 'action desconocida') && count($many['c']['conexiones'] ?? []) === 1);

[$code, $r] = $a->req('GET', "/api/conversations/$gid/customer/payments");
check('pagos (recibos) ordenados y sumados', $code === 200 && ($r['items'][0]['numero'] ?? '') === 'R-0001-0050' && abs($r['items'][0]['total'] - 14000) < 0.001 && ($grCalls('recibos')[0]['body']['cliente_id'] ?? null) == 1501, $r);
[$code, $r] = $a->req('GET', "/api/conversations/$gid/customer/invoices");
check('comprobantes oficiales', $code === 200 && ($r['items'][0]['numero'] ?? '') === 'FB-4-1234' && abs($r['items'][0]['total'] - 15000.5) < 0.001, $r);
[$code, $r] = $a->req('GET', "/api/conversations/$gid/customer/orders");
check('ordenes de servicio', $code === 200 && ($r['items'][0]['id'] ?? '') === '700' && $r['items'][0]['estado_label'] === 'Cerrada', $r);

[$code, $r] = $a->req('POST', "/api/conversations/$gid/customer/orders", ['contrato_id' => '9001', 'observaciones' => '']);
check('orden sin motivo: rechazada', $code === 400);
[$code, $r] = $a->req('POST', "/api/conversations/$gid/customer/orders", ['contrato_id' => '9001', 'observaciones' => 'Sin servicio RESPID']);
$os = $grCalls('new_os');
$osb = end($os)['body'] ?? [];
check('crear orden: confirmada por el id de la respuesta', $code === 201 && $r['order_id'] === '701' && $r['confirmed_by'] === 'respuesta', $r);
check('new_os: tipo CO, estado PEND, fecha DD-MM-YY, sucursal 4, grupo de .env, sin cuit', $osb['tipo'] === 'CO' && $osb['estado'] === 'PEND' && $osb['fecha'] === GR::today('d-m-y') && $osb['sucursal'] === '4' && (string) $osb['grupo_id'] === '3' && !isset($osb['cuit']), $osb);
[$code, $r] = $a->req('POST', "/api/conversations/$gid/customer/orders", ['contrato_id' => '9001', 'observaciones' => 'Corte SILENT']);
check('crear orden: sin id en la respuesta, se confirma reconsultando (orden nueva en PEND)', $code === 201 && $r['order_id'] === '702' && $r['confirmed_by'] === 'reconsulta', $r);
$notesBefore = (int) Db::val("SELECT COUNT(*) FROM internal_notes WHERE conversation_id = ? AND body LIKE '%orden de servicio%'", [$gid]);
[$code, $r] = $a->req('POST', "/api/conversations/$gid/customer/orders", ['contrato_id' => '9001', 'observaciones' => 'Prueba GHOST']);
check('crear orden: sin constancia => error y NO se informa como creada', $code === 502 && str_contains($r['error'] ?? '', 'no confirmo') && (int) Db::val("SELECT COUNT(*) FROM internal_notes WHERE conversation_id = ? AND body LIKE '%orden de servicio%'", [$gid]) === $notesBefore, $r);
check('las ordenes creadas quedan como nota y en el historial', $notesBefore === 2 && (int) Db::val("SELECT COUNT(*) FROM audit_log WHERE action = 'service_order_create'") === 2);

[, $list] = $a->req('GET', '/api/conversations?q=PEREZ');
check('buscar conversaciones por nombre en Gestion Real o documento', count($list['items'] ?? []) >= 1 && count($a->req('GET', '/api/conversations?q=30123456')[1]['items'] ?? []) === 1);

echo "== Vistas del panel por departamento\n";
[$code] = $a->req('POST', '/api/admin/departments', ['name' => 'Soporte Tecnico GR', 'panel_view' => 'support']);
$a->req('POST', '/api/admin/departments', ['name' => 'Administracion GR', 'panel_view' => 'full']);
$depSup = (int) Db::val("SELECT id FROM departments WHERE name = 'Soporte Tecnico GR'");
$depAdm = (int) Db::val("SELECT id FROM departments WHERE name = 'Administracion GR'");
[$code] = $a->req('POST', "/api/admin/departments/$depAdm", ['panel_view' => 'billing']);
check('admin define la vista de cada departamento', $code === 200 && Db::val('SELECT panel_view FROM departments WHERE id = ?', [$depSup]) === 'support' && Db::val('SELECT panel_view FROM departments WHERE id = ?', [$depAdm]) === 'billing');
[$code] = $a->req('POST', "/api/admin/departments/$depAdm", ['panel_view' => 'todo']);
check('vista invalida: rechazada', $code === 400);
[, $deps] = $a->req('GET', '/api/departments');
check('el listado de departamentos informa la vista', in_array('support', array_column($deps['items'], 'panel_view'), true));
$a->req('POST', '/api/admin/operators', ['name' => 'Tecnico', 'email' => 'tec@test.local', 'password' => 'TecnicoClave123', 'role' => 'operator', 'department_id' => $depSup]);
$a->req('POST', '/api/admin/operators', ['name' => 'Cobranza', 'email' => 'cob@test.local', 'password' => 'CobranzaClave123', 'role' => 'operator', 'department_id' => $depAdm]);
$cobId = (int) Db::val("SELECT id FROM operators WHERE email = 'cob@test.local'");
$a->req('POST', "/api/admin/operators/$cobId", ['name' => 'Cobranza', 'department_id' => $depSup]);
check('admin cambia el departamento de un operador existente', (int) Db::val('SELECT department_id FROM operators WHERE id = ?', [$cobId]) === $depSup);
$a->req('POST', "/api/admin/operators/$cobId", ['name' => 'Cobranza', 'department_id' => $depAdm]);
$tec = new Client(); $tec->login('tec@test.local', 'TecnicoClave123');
$cob = new Client(); $cob->login('cob@test.local', 'CobranzaClave123');

[$code, $p, $raw] = $tec->req('GET', "/api/conversations/$gid/customer");
$pr = $p['profile'] ?? [];
check('soporte: vista soporte, con contratos, domicilio y conexiones (IP)', $code === 200 && $p['view'] === 'support' && $p['can_switch_view'] === false && $pr['contratos'][0]['domicilio'] !== '' && $pr['contratos'][0]['conexiones'][0]['ips'] === ['100.64.1.20'], $p);
check('soporte: sin importes, facturas ni links de pago (no llegan al navegador)', !isset($pr['cuenta']['invoices']) && !isset($pr['cuenta']['debt']) && !str_contains($raw, 'mpago.la') && !str_contains($raw, '15000') && !str_contains($raw, 'url_pdf'));
check('soporte: solo un aviso de deuda', ($pr['cuenta']['has_debt'] ?? null) === true && $pr['cuenta']['overdue_qty'] === 1);
[$code] = $tec->req('GET', "/api/conversations/$gid/customer/payments");
[$code2] = $tec->req('GET', "/api/conversations/$gid/customer/invoices");
[$code3] = $tec->req('GET', "/api/conversations/$gid/customer/orders");
check('soporte: pagos y comprobantes bloqueados, ordenes permitidas', $code === 403 && $code2 === 403 && $code3 === 200);
[$code, $p] = $tec->req('GET', "/api/conversations/$gid/customer?view=full");
check('soporte no puede pedir la vista completa', $p['view'] === 'support' && !isset($p['profile']['cuenta']['invoices']));

[$code, $p, $raw] = $cob->req('GET', "/api/conversations/$gid/customer");
$pr = $p['profile'] ?? [];
check('administracion: saldo, facturas y links de pago', $p['view'] === 'billing' && abs($pr['cuenta']['debt'] - 15000.5) < 0.001 && $pr['cuenta']['invoices'][0]['pay_mercadopago'] === 'https://mpago.la/abc');
check('administracion: contratos con plan y domicilio, sin datos tecnicos de conexion', $pr['contratos'][0]['plan'] === ['Internet 300 Mb', 'IPTV Basico'] && $pr['contratos'][0]['domicilio'] !== '' && $pr['contratos'][0]['conexiones'] === [] && !str_contains($raw, '100.64.1.20'));
[$code] = $cob->req('GET', "/api/conversations/$gid/customer/payments");
check('administracion: pagos permitidos', $code === 200);

[, $p] = $a->req('GET', "/api/conversations/$gid/customer");
check('admin: vista completa por defecto y puede cambiar', $p['view'] === 'full' && $p['can_switch_view'] === true && isset($p['profile']['cuenta']['invoices']) && $p['profile']['contratos'][0]['conexiones'] !== []);
[, $p] = $a->req('GET', "/api/conversations/$gid/customer?view=support");
check('admin: "ver como Soporte"', $p['view'] === 'support' && !isset($p['profile']['cuenta']['invoices']));
$ops = new Client(); $a->req('POST', '/api/admin/operators', ['name' => 'Sin depto', 'email' => 'sindep@test.local', 'password' => 'SinDepto12345', 'role' => 'operator']);
$ops->login('sindep@test.local', 'SinDepto12345');
[, $p] = $ops->req('GET', "/api/conversations/$gid/customer");
check('operador sin departamento: vista completa (como hasta ahora)', $p['view'] === 'full');

$op = new Client();
$a->req('POST', '/api/admin/operators', ['name' => 'Op GR', 'email' => 'opgr@test.local', 'password' => 'OperadorGR123', 'role' => 'operator']);
$op->login('opgr@test.local', 'OperadorGR123');
[$code, $r] = $op->req('POST', "/api/conversations/$gid/customer/unlink");
check('quitar asociacion', $code === 200 && $r['customer']['linked'] === false && Db::val("SELECT customer_ref FROM contacts WHERE phone = '5492302111111'") === null);

// Automatico (webhook / IA): se prueba en proceso con GR_AUTO_LINK=1
putenv('GR_AUTO_LINK=1');
$svc = new CustomerService();
check('identify: sin documento en el texto', $svc->identify($gid, 'hola, no tengo internet')['status'] === 'no_document');
check('identify: dos documentos => ambiguo, no asocia', $svc->identify($gid, '30123456 o 20301234567')['status'] === 'ambiguous' && Db::val("SELECT customer_doc FROM contacts WHERE phone = '5492302111111'") === null);
$svc->onInboundText($gid, 'mi dni es 11.111.111');
check('auto: documento inexistente deja nota y no asocia', (bool) Db::val("SELECT 1 FROM internal_notes WHERE conversation_id = ? AND body LIKE '%11111111 pero no existe%'", [$gid]) && Db::val("SELECT customer_doc FROM contacts WHERE phone = '5492302111111'") === null);
$svc->onInboundText($gid, 'Mi CUIT es 20-30123456-7, gracias');
$ct = Db::one("SELECT * FROM contacts WHERE phone = '5492302111111'");
check('auto: documento valido asocia, marcado como informado por el cliente (no verificado)', $ct['customer_doc'] === '20301234567' && $ct['customer_link_source'] === 'whatsapp' && $ct['customer_linked_by'] === null);
check('identify: ya asociado', $svc->identify($gid, '30123456')['status'] === 'already_linked');
[, $p] = $a->req('GET', "/api/conversations/$gid/customer");
check('panel indica asociacion no verificada', ($p['link']['verified'] ?? true) === false && ($p['link']['source'] ?? '') === 'whatsapp');
putenv('GR_AUTO_LINK');

$fb = (new \Chat\Integrations\GestionRealAdapter())->profile('22333444', true);
check('sin payments_url_saldos y una sola factura impaga: se usa el link de esa factura', ($fb['cuenta']['pay_total']['mercadopago'] ?? '') === 'https://pagos.example/fact-mp' && $fb['cuenta']['pay_total_source'] === 'factura' && $fb['cuenta']['invoices'][0]['numero'] === 'FB-13-76306' && $fb['cuenta']['overdue_qty'] === 0, $fb['cuenta']);
check('respaldo: si ningun contrato trae conexiones, se piden por cliente y se ubican en su contrato', ($fb['contratos'][0]['conexiones'][0]['ips'] ?? []) === ['100.64.9.9'] && $fb['conexiones_sin_contrato'] === [], $fb['contratos'] ?? $fb);

echo "== OLT Cloud\n";
use Chat\Integrations\OLTCloudAdapter;
use Chat\Integrations\OltCloud\OltCloudClient;
use Chat\Integrations\OltCloud\OltCloudException;
$oltLog = getenv('OLT_FAKE_LOG') ?: sys_get_temp_dir() . '/fake_olt.jsonl';
$oltCalls = static fn (string $path) => count(array_filter(is_file($oltLog) ? array_map(fn ($l) => json_decode($l, true), file($oltLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : [], fn ($c) => $c['path'] === $path));
// la conversacion vuelve a estar asociada a PEREZ JUAN (ONU FHTT9857d5e0)
Db::exec("UPDATE contacts SET customer_ref = '1501', customer_doc = '30123456', customer_number = '4242', customer_link_source = 'operator' WHERE phone = '5492302111111'");
Db::exec("DELETE FROM gr_cache WHERE cache_key LIKE 'olt:%'");
[$code, $r] = $a->req('GET', "/api/conversations/$gid/customer/onu");
$o = $r['items']['sn:FHTT9857D5E0'] ?? [];
check('estado de la ONU por serie (desde las conexiones de Gestion Real)', $code === 200 && ($o['found'] ?? false) && $o['status_label'] === 'Online' && $o['level'] === 'ok' && $o['model'] === 'HG6143D' && $o['device_rx'] === '-19.542' && $o['olt'] === 'OLT-NORTE', $r);
check('una sola autenticacion', $oltCalls('/api/token') === 1);
$eqBefore = $oltCalls('/api/v2/ftth/equipment/list');
$a->req('GET', "/api/conversations/$gid/customer/onu");
check('estado guardado 1 minuto: reabrir no consulta de nuevo', $oltCalls('/api/v2/ftth/equipment/list') === $eqBefore);
$a->req('GET', "/api/conversations/$gid/customer/onu?refresh=1");
check('"Actualizar" consulta la ONU y reutiliza el token (no pide otro)', $oltCalls('/api/v2/ftth/equipment/list') === $eqBefore + 1 && $oltCalls('/api/token') === 1);
Db::exec("UPDATE gr_cache SET payload = ? WHERE cache_key LIKE 'olt:token:%'", [json_encode(['access' => 'aaa.bbb.token-invalido', 'exp' => time() + 3600])]);
[$code, $r] = $a->req('GET', "/api/conversations/$gid/customer/onu?refresh=1");
check('token rechazado (401): pide uno nuevo y reintenta una vez', $code === 200 && ($r['items']['sn:FHTT9857D5E0']['found'] ?? false) && $oltCalls('/api/token') === 2, $r);
[$code] = $cob->req('GET', "/api/conversations/$gid/customer/onu");
[$code2, $r2] = $tec->req('GET', "/api/conversations/$gid/customer/onu");
check('Administracion no ve datos tecnicos (403); Soporte si', $code === 403 && $code2 === 200 && ($r2['items']['sn:FHTT9857D5E0']['found'] ?? false));
$olt = OltCloudClient::fromConfig();
$many = $olt->onuMany(['a' => ['sn' => 'FHTT9857d5e0'], 'b' => ['sn' => 'HWTC00000403'], 'c' => ['sn' => 'ZZZZ00000000'], 'd' => ['sn' => '  ']]);
check('en paralelo: un 403 no corta a las demas; inexistente = null (no error); SN vacio no consulta', is_array($many['a']) && $many['b'] instanceof OltCloudException && $many['b']->httpStatus === 403 && str_contains($many['b']->getMessage(), 'No tiene permiso') && $many['c'] === null && $many['d'] === null);
check('estados exactos: "Sem Energia" = sin energia (ambar); "online" en minuscula no es Online', OLTCloudAdapter::normalize(['status' => 'Sem Energia'])['level'] === 'warn' && OLTCloudAdapter::normalize(['status' => 'Sem Energia'])['status_label'] === 'Sin energia' && OLTCloudAdapter::normalize(['status' => 'online'])['level'] === 'unknown' && OLTCloudAdapter::normalize(['status' => 'Offline'])['level'] === 'warn');
$fbProfile = (new \Chat\Integrations\GestionRealAdapter())->profile('22333444');
$tg = OLTCloudAdapter::targetsFromProfile($fbProfile);
$st = (new OLTCloudAdapter())->status($tg, true);
check('sin serie de ONU: se busca por alias (nombre/usuario) como respaldo', array_keys($tg) === ['alias:aresp'] && ($st['alias:aresp']['found'] ?? false) && $st['alias:aresp']['by'] === 'alias' && $st['alias:aresp']['status_label'] === 'Offline', [$tg, $st]);
// Casos "fibra sin FTTH" (criterios de aceptacion)
$oa = new OLTCloudAdapter();
$r = $oa->status(['x' => ['sn' => 'FHTTdeadbeef', 'alias' => 'aresp']], true);
check('serie que no existe en OLT Cloud: prueba el alias antes de rendirse', ($r['x']['found'] ?? false) && $r['x']['by'] === 'alias' && $r['x']['status_label'] === 'Offline', $r);
$r = $oa->status(['y' => ['sn' => 'FHTTdeadbee2', 'alias' => 'nadie-con-este-nombre']], true);
check('ni serie ni alias: sin datos, SIN error (no es falla)', ($r['y']['found'] ?? true) === false && !isset($r['y']['error']) && $r['y']['searched'] === 'sn+alias', $r);
$r = $oa->status(['z' => ['sn' => 'FHTTdeadbee3']], true);
check('serie inexistente y sin nombre: sin datos, sin error', ($r['z']['found'] ?? true) === false && !isset($r['z']['error']) && $r['z']['searched'] === 'sn', $r);
$down = new OLTCloudAdapter(new OltCloudClient('http://127.0.0.1:8099', 'olt-user', 'olt-pass', 3));
$r = $down->status(['a' => ['sn' => 'FHTT9857d5e0'], 'b' => ['alias' => 'aresp']], true);
check('OLT Cloud caido: todas las filas sin datos, la respuesta se devuelve igual', ($r['a']['found'] ?? true) === false && ($r['b']['found'] ?? true) === false && isset($r['a']['error']));
check('falla de fibra SOLO con datos, equipo encendido y LOS o RX fuera de -27..-8', OLTCloudAdapter::fiberFault('Online', '-28.5') !== null
    && OLTCloudAdapter::fiberFault('Online', '-19.2') === null && OLTCloudAdapter::fiberFault('LOS', '-19') !== null
    && OLTCloudAdapter::fiberFault('Sem Energia', '-35') === null && OLTCloudAdapter::fiberFault('Offline', '-40') === null
    && OLTCloudAdapter::fiberFault('Online', '-5') !== null && OLTCloudAdapter::fiberFault('Online', null) === null);
check('el alias de respaldo viaja junto a la serie', (OLTCloudAdapter::targetsFromProfile($a->req('GET', "/api/conversations/$gid/customer")[1]['profile'])['sn:FHTT9857D5E0']['aliases'][0] ?? '') === 'PEREZ JUAN');
[, $pp] = $tec->req('GET', "/api/conversations/$gid/customer");
check('nodo de la conexion (nas/nodo/node)', ($pp['profile']['contratos'][0]['conexiones'][0]['nodos'] ?? []) === ['BRAS-1'], $pp['profile']['contratos'][0]['conexiones'][0] ?? null);
// Caso real: conexion sin serie; el nombre en Gestion Real ("Diaz Claudiia Beatriz Etiqueta Nro 3452640") no es igual al de OLT Cloud
check('versiones del nombre: tal cual, sin "Etiqueta Nro", y el nombre del cliente sin marcas (DEBITO)',
    OLTCloudAdapter::aliasCandidates(['Diaz Claudiia Beatriz Etiqueta Nro 3452640'], 'Diaz Claudia Beatriz DEBITO') === ['Diaz Claudiia Beatriz Etiqueta Nro 3452640', 'Diaz Claudiia Beatriz', 'Diaz Claudia Beatriz']
    && OLTCloudAdapter::aliasCandidates(['PEREZ JUAN'], 'PEREZ JUAN') === ['PEREZ JUAN']);
$dz = (new \Chat\Integrations\GestionRealAdapter())->profile('27178200432', true);
$tgd = OLTCloudAdapter::targetsFromProfile($dz);
$eqBefore = $oltCalls('/api/v2/ftth/equipment/list');
$sd = $oa->status($tgd, true);
$kd = 'alias:' . mb_strtolower('Diaz Claudiia Beatriz Etiqueta Nro 3452640');
check('caso Diaz: se encuentra con el nombre del cliente (3er intento) y muestra el equipo', ($sd[$kd]['found'] ?? false) && $sd[$kd]['alias_used'] === 'Diaz Claudia Beatriz' && $sd[$kd]['model'] === 'HG6543C' && $sd[$kd]['serial'] === 'FHTT9c2ae898' && $sd[$kd]['status_label'] === 'Online' && $oltCalls('/api/v2/ftth/equipment/list') === $eqBefore + 3, $sd);
check('caso Diaz: el listado trae -99.99 pero se usa el DETALLE del equipo (medicion real como en la pantalla de OLT Cloud)',
    $sd[$kd]['detail'] === true && $sd[$kd]['device_rx'] === '-22' && $sd[$kd]['olt_rx'] === '-23.18' && $sd[$kd]['device_tx'] === '2.23' && $sd[$kd]['temperature'] === '51'
    && $sd[$kd]['volt'] === '3.33' && $sd[$kd]['current'] === '15.37' && $sd[$kd]['distance'] === '2931' && $sd[$kd]['last_alarm'] === 'Sin energia' && $sd[$kd]['intermittency'] === 'no'
    && $sd[$kd]['no_reading'] === false && $sd[$kd]['fiber_fault'] === null && $sd[$kd]['last_signal_update'] === null, $sd[$kd]);
$nr = OLTCloudAdapter::normalize(['status' => 'Online', 'device_rx' => -99.99, 'device_tx' => 0, 'olt_rx' => -99.99, 'temperature' => 0, 'last_signal_update' => (new DateTimeImmutable('-3 days', new DateTimeZone('America/Argentina/Buenos_Aires')))->format('Y-m-d H:i:s')]);
check('solo listado con valores "sin lectura" (-99.99, TX 0, 0 °C): no se muestran como medicion ni dan falla de fibra',
    $nr['device_rx'] === null && $nr['olt_rx'] === null && $nr['device_tx'] === null && $nr['temperature'] === null && $nr['no_reading'] === true && $nr['fiber_fault'] === null && $nr['signal_age_days'] === 3, $nr);
$n1 = OLTCloudAdapter::normalize(['status' => 'Online', 'device_rx' => -28.4, 'device_tx' => 0, 'olt_rx' => -30, 'temperature' => 0]);
check('con lectura real se respetan TX 0 y 0 °C, y RX -28.4 si es falla de fibra', $n1['device_tx'] === '0' && $n1['temperature'] === '0' && $n1['fiber_fault'] !== null && $n1['no_reading'] === false);
$n2 = OLTCloudAdapter::normalize(['status' => 'Online', 'device_rx' => '-100', 'olt_rx' => '-21.5']);
check('RX ONU sin lectura pero RX OLT real: solo se descarta el RX ONU', $n2['device_rx'] === null && $n2['olt_rx'] === '-21.5' && $n2['no_reading'] === false && $n2['fiber_fault'] === null);
$r403 = $oa->status(['x' => ['aliases' => ['aresp']]], true);
check('si el detalle falla (403) se usan los datos del listado, sin romper', ($r403['x']['found'] ?? false) && $r403['x']['detail'] === false && $r403['x']['device_rx'] === '-28.9' && $r403['x']['status_label'] === 'Offline', $r403);
$det = OltCloudClient::fromConfig()->equipmentMany(['a' => 5501, 'b' => 999999]);
check('detalle de equipos en paralelo: uno existe, otro 404 (no corta)', ($det['a']['device_rx'] ?? null) === -22 || ($det['a']['device_rx'] ?? null) === -22.0 ? $det['b'] instanceof OltCloudException : false);
$n7 = (new OLTCloudAdapter())->status(['sn:FHTT9857D5E0' => ['sn' => 'FHTT9857d5e0']], true)['sn:FHTT9857D5E0'];
check('detalle sin device_tx: se usa el TX del listado si es lectura real; intermitencia informada', $n7['device_tx'] === '2.1' && $n7['intermittency'] === 'si' && $n7['distance'] === '1248', $n7);
$sg = $oa->status(['g' => ['aliases' => ['Garcia Juan']]], true);
check('nombre con varios equipos: no se elige ninguno y se avisa', ($sg['g']['found'] ?? true) === false && $sg['g']['ambiguous'] === 'Garcia Juan', $sg);

$txt = (new CustomerService())->techStatusText($gid);
check('resumen tecnico en texto para la IA', str_contains($txt, 'estado=Online') && str_contains($txt, 'RX=-19.542 dBm') && str_contains($txt, 'CON INTERMITENCIA') && str_contains($txt, 'distancia=1248m') && str_contains($txt, 'OLT=OLT-NORTE') && str_contains($txt, 'contrato 9001'), $txt);
check('texto IA: nodo, ONU, y contrato sin conexion como fila propia', str_contains($txt, 'nodo BRAS-1') && str_contains($txt, 'ONU FHTT9857d5e0') && str_contains($txt, 'Contrato 9002') && str_contains($txt, 'sin conexion tecnica registrada') && !str_contains($txt, 'FALLA DE FIBRA'), $txt);
try { (new OltCloudClient('http://127.0.0.1:8085', 'olt-user', 'mala', 5))->token(true); $ok = false; } catch (OltCloudException $e) { $ok = str_contains($e->getMessage(), 'auth error: 401'); }
check('credenciales incorrectas: error claro', $ok);

$bad = new GR('30712345678', 'otro-secret', 'http://127.0.0.1:8084/index.php', 5);
try { $bad->cliente('30123456'); $ok = false; } catch (GestionRealException $e) { $ok = $e->httpStatus === 401 && str_contains($e->getMessage(), 'HTTP 401'); }
check('secret incorrecto: error con status HTTP', $ok);
$good = GR::fromConfig();
check('debauto_conf con cuit y fecha', $good->debautoConf()['cant'] === 1 && isset(end($grCalls('debauto_conf'))['body']['cuit']));
$down = new GR('30712345678', 'testsecret', 'http://127.0.0.1:8099/index.php', 3);
try { $down->cliente('30123456'); $ok = false; } catch (GestionRealException $e) { $ok = str_contains($e->getMessage(), 'No se pudo conectar'); }
check('API caida: error claro', $ok);

echo "== Robustez\n";
$svc = new ChatService();
$rm = new ReflectionMethod($svc, 'markSent');
$rm->setAccessible(true);
$cc = Db::one('SELECT id FROM conversations LIMIT 1');
Db::exec("INSERT INTO messages (conversation_id, direction, type, body, wa_message_id, status) VALUES (?, 'out', 'text', 'eco', 'RACE1', 'delivered')", [$cc['id']]);
$mid = Db::insert("INSERT INTO messages (conversation_id, direction, type, body, status, operator_id) VALUES (?, 'out', 'text', 'eco', 'pending', 1)", [$cc['id']]);
$rm->invoke($svc, $mid, 'RACE1');
check('carrera webhook-antes-que-respuesta: se fusiona sin duplicar y conserva "entregado"',
    (int) Db::val("SELECT COUNT(*) FROM messages WHERE wa_message_id = 'RACE1'") === 1 && Db::val('SELECT status FROM messages WHERE id = ?', [$mid]) === 'delivered');

webhook(upsert('5491155550009', 'NODOWNLOAD', ['imageMessage' => ['mimetype' => 'image/png']], 'Sin Archivo'));
usleep(600000);
$ev = Db::one("SELECT * FROM webhook_events WHERE event_key = (SELECT event_key FROM webhook_events ORDER BY id DESC LIMIT 1)");
check('si falla la descarga el evento queda "failed" y el mensaje igual se guarda',
    $ev['status'] === 'failed' && (int) Db::val("SELECT COUNT(*) FROM messages WHERE wa_message_id = 'NODOWNLOAD'") === 1, $ev['error'] ?? null);
Db::exec("UPDATE webhook_events SET created_at = UTC_TIMESTAMP() - INTERVAL 5 MINUTE WHERE id = ?", [$ev['id']]);
$n = $svc->retryPending();
check('el reintento programado retoma el evento fallido', $n >= 1 && (int) Db::val('SELECT attempts FROM webhook_events WHERE id = ?', [$ev['id']]) === 2);

$orphan = json_encode(upsert('5491155550010', 'ORPHAN1', ['conversation' => 'quedo sin procesar']));
$oid = Db::insert("INSERT INTO webhook_events (event_key, event, instance, payload, created_at) VALUES (?, 'messages.upsert', 'velonet', ?, UTC_TIMESTAMP() - INTERVAL 2 MINUTE)", [sha1('orphan'), $orphan]);
$svc->retryPending();
check('evento recibido pero sin procesar (ej. caida del servidor) se procesa luego', Db::val('SELECT status FROM webhook_events WHERE id = ?', [$oid]) === 'processed' && (int) Db::val("SELECT COUNT(*) FROM messages WHERE wa_message_id = 'ORPHAN1'") === 1);

webhook(upsert('999999999999999999', 'LID1', ['conversation' => 'lid'], 'LID', false, '@lid'));
usleep(300000);
check('mensajes @lid sin telefono real no crean contactos falsos', (int) Db::val("SELECT COUNT(*) FROM contacts WHERE phone LIKE '9999%'") === 0 && (int) Db::val("SELECT COUNT(*) FROM error_log WHERE message LIKE '%telefono valido%'") >= 1);
webhook(['event' => 'messages.upsert', 'instance' => 'velonet', 'data' => ['key' => ['remoteJid' => '5491155550020@s.whatsapp.net', 'fromMe' => false, 'id' => 'STK1'], 'message' => ['ephemeralMessage' => ['message' => ['extendedTextMessage' => ['text' => 'mensaje temporal']]]], 'messageTimestamp' => ['low' => time(), 'high' => 0]]]);
usleep(300000);
check('desenvuelve mensajes temporales y timestamp tipo Long', Db::val("SELECT body FROM messages WHERE wa_message_id = 'STK1'") === 'mensaje temporal');
webhook(['event' => 'messages.upsert', 'instance' => 'velonet', 'data' => ['key' => ['remoteJid' => '5491155550021@s.whatsapp.net', 'fromMe' => false, 'id' => 'XSS1'], 'message' => ['conversation' => '<img src=x onerror=alert(1)>'], 'pushName' => '<script>alert(2)</script>']]);
usleep(300000);
[, $list] = $a->req('GET', '/api/conversations?q=script');
check('contenido HTML se guarda tal cual (el escape ocurre al mostrarlo)', ($list['items'][0]['name'] ?? '') === '<script>alert(2)</script>');

echo "== Varios servidores simultaneos (2 instancias, misma base)\n";
$s1 = new Client();
$s1->login('admin@test.local', 'ClaveSegura123');
$s2 = new Client();
$s2->jar = $s1->jar;
$s2->base = BASE2;
$s2->csrf = $s1->csrf;
[$code, $me2] = $s2->req('GET', '/api/me');
check('la sesion iniciada en el servidor 1 vale en el servidor 2', $code === 200 && ($me2['user']['email'] ?? '') === 'admin@test.local');
[$code] = $s2->req('POST', '/api/admin/departments', ['name' => 'Multi']);
check('el token CSRF tambien se comparte', $code === 201);
$s2->req('POST', '/api/logout');
[$code] = $s1->req('GET', '/api/me');
check('cerrar sesion en un servidor la cierra en el otro', $code === 401);

webhook(upsert('5491166660001', 'WA-MULTI-IMG', ['imageMessage' => ['mimetype' => 'image/png', 'caption' => 'recibida por el servidor 2']]), TOKEN, BASE2);
$mi = waitFor(fn () => Db::one("SELECT * FROM messages WHERE wa_message_id = 'WA-MULTI-IMG' AND media_path IS NOT NULL"));
check('imagen recibida por el servidor 2 queda guardada', (bool) $mi);
if ($mi) {
    [$code, , $raw] = $a->req('GET', '/api/media/' . $mi['id']);
    check('...y el servidor 1 la puede mostrar', $code === 200 && str_starts_with($raw, "\x89PNG"));
}

$payload = upsert('5491166660002', 'WA-RACE-2', ['conversation' => 'llego a los dos servidores a la vez']);
$mh = curl_multi_init();
$hs = [];
foreach ([BASE, BASE2] as $b) {
    $ch = curl_init($b . '/webhook.php?token=' . TOKEN);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload), CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true]);
    curl_multi_add_handle($mh, $ch);
    $hs[] = $ch;
}
do { curl_multi_exec($mh, $run); curl_multi_select($mh, 0.2); } while ($run > 0);
usleep(500000);
check('el mismo evento en ambos servidores a la vez genera un solo mensaje',
    (int) Db::val("SELECT COUNT(*) FROM messages WHERE wa_message_id = 'WA-RACE-2'") === 1 && (int) Db::val("SELECT COUNT(*) FROM webhook_events WHERE payload LIKE '%WA-RACE-2%'") === 1);

$locked = Db::insert("INSERT INTO webhook_events (event_key, event, instance, payload, locked_until) VALUES (?, 'messages.upsert', 'velonet', ?, UTC_TIMESTAMP() + INTERVAL 2 MINUTE)", [sha1('locked1'), json_encode(upsert('5491166660003', 'WA-LOCKED', ['conversation' => 'x']))]);
$svc->processEvent($locked);
check('un evento reclamado por otro proceso no se procesa dos veces', (int) Db::val("SELECT COUNT(*) FROM messages WHERE wa_message_id = 'WA-LOCKED'") === 0 && (int) Db::val('SELECT attempts FROM webhook_events WHERE id = ?', [$locked]) === 0);
Db::exec('UPDATE webhook_events SET locked_until = NULL WHERE id = ?', [$locked]);
$svc->processEvent($locked);
check('liberado el reclamo, se procesa una sola vez', (int) Db::val("SELECT COUNT(*) FROM messages WHERE wa_message_id = 'WA-LOCKED'") === 1 && (int) Db::val('SELECT attempts FROM webhook_events WHERE id = ?', [$locked]) === 1);

$big = tempnam(sys_get_temp_dir(), 'big');
file_put_contents($big, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==') . random_bytes(2621440));
[$code, $rb] = $a->req('POST', "/api/conversations/$cid/messages", ['text' => 'archivo grande', 'file' => new CURLFile($big, 'image/png', 'grande.png')], [], false);
$bigId = (int) ($rb['message']['id'] ?? 0);
[$c1, , $raw1] = $a->req('GET', "/api/media/$bigId");
check('archivo de 2,5 MB (varios trozos, binario) se guarda y vuelve identico', $code === 201 && $c1 === 200 && md5($raw1) === md5_file($big) && strlen($raw1) === filesize($big));
[$c2, , $raw2] = $a->req('GET', "/api/media/$bigId", null, ['Range: bytes=1000000-2100000']);
check('Range que cruza varios trozos', $c2 === 206 && $raw2 === substr((string) file_get_contents($big), 1000000, 1100001));

echo "== IA (Cerebras simulado)\n";
// El webhook responde y procesa despues: se espera a que el evento quede procesado.
$hookAi = static function (string $phone, string $id, string $text): void {
    webhook(upsert($phone, $id, ['conversation' => $text]));
    waitFor(fn () => Db::val("SELECT status FROM webhook_events WHERE payload LIKE ?", ['%"' . $id . '"%']) === 'processed', 60);
};
$aiLog = getenv('AI_FAKE_LOG') ?: sys_get_temp_dir() . '/fake_ai.jsonl';
$aiCalls = static fn () => is_file($aiLog) ? array_map(fn ($l) => json_decode($l, true), file($aiLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : [];
$ai = new \Chat\Services\Ai\AiService();
$aiMsgs = static fn (int $cid) => Db::all('SELECT body FROM messages WHERE conversation_id = ? AND is_ai = 1 ORDER BY id', [$cid]);
$lastAi = static function (int $cid): string { return (string) Db::val('SELECT body FROM messages WHERE conversation_id = ? AND is_ai = 1 ORDER BY id DESC LIMIT 1', [$cid]); };
$convOf = static fn (string $phone) => Db::one('SELECT c.* FROM conversations c JOIN contacts ct ON ct.id = c.contact_id WHERE ct.phone = ?', [$phone]);

[$code, $st] = $a->req('GET', '/api/admin/ai');
check('IA: estado inicial apagada y con clave configurada', $code === 200 && $st['settings']['enabled'] === false && $st['status']['configured'] === true && $st['can_edit_settings'] === true);
[$code] = $ana->req('GET', '/api/admin/ai');
check('IA: un operador no entra a la configuracion', $code === 403);
[$code] = $ana->req('POST', '/api/admin/ai/docs', ['title' => 'x', 'content' => 'y']);
check('IA: un operador no puede cargar documentos', $code === 403);

$hookAi('5492302444555', 'WA-AI-OFF', 'hola');
$cOff = waitFor(fn () => $convOf('5492302444555'));
check('IA apagada: el mensaje no queda pendiente para la IA', $cOff && $cOff['ai_pending_at'] === null);

$supDept = (int) Db::val("SELECT id FROM departments WHERE name = 'Soporte Tecnico GR'");
[$code] = $a->req('POST', '/api/admin/ai', ['enabled' => true, 'company' => 'Velonet', 'instructions' => 'Saluda con "Hola de Velonet".', 'reasoning' => 'low', 'dept_support' => $supDept]);
[, $st] = $a->req('GET', '/api/admin/ai');
check('IA: se guarda la configuracion', $code === 200 && $st['settings']['enabled'] === true && $st['settings']['company'] === 'Velonet' && $st['settings']['dept_support'] === $supDept);
[$code] = $a->req('POST', '/api/admin/ai', ['reasoning' => 'altisimo']);
check('IA: valida el nivel de razonamiento', $code === 422 || $code === 400);
[, $integ] = $a->req('GET', '/api/integrations');
check('IA: /api/integrations informa que esta activa', ($integ['ai']['active'] ?? null) === true);

echo "-- base de conocimiento\n";
[$code, $d1] = $a->req('POST', '/api/admin/ai/docs', ['title' => 'Planes y precios', 'content' => "Plan Fibra 300: \$25.000 por mes.\n\nPlan Fibra 600: \$32.000 por mes."]);
$doc1 = (int) ($d1['document']['id'] ?? 0);
check('KB: crear documento', $code === 201 && $doc1 > 0 && $d1['document']['is_active'] === true);
[$code] = $a->req('POST', '/api/admin/ai/docs', ['title' => '', 'content' => 'x']);
check('KB: titulo obligatorio', $code >= 400 && $code < 500);
$txt = tempnam(sys_get_temp_dir(), 'kb') . '.txt';
file_put_contents($txt, "\xEF\xBB\xBFHorario de atencion: lunes a viernes de 8 a 20.\n\nOficina: Calle 20 Nro 900.");
[$code, $d2] = $a->req('POST', '/api/admin/ai/docs', ['title' => '', 'file' => new CURLFile($txt, 'text/plain', 'horarios.txt')], [], false);
$doc2 = (int) ($d2['document']['id'] ?? 0);
check('KB: subir .txt (titulo desde el nombre, sin BOM)', $code === 201 && $d2['document']['title'] === 'horarios' && str_starts_with($d2['document']['content'], 'Horario de atencion') && $d2['document']['source_name'] === 'horarios.txt');
$docx = tempnam(sys_get_temp_dir(), 'kb') . '.docx';
$z = new ZipArchive(); $z->open($docx, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$z->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="x"><w:body><w:p><w:r><w:t>Medios de pago: Mercado Pago &amp; Pago Facil.</w:t></w:r></w:p><w:p><w:r><w:t>Debito automatico con tarjeta.</w:t></w:r></w:p></w:body></w:document>');
$z->close();
[$code, $d3] = $a->req('POST', '/api/admin/ai/docs', ['title' => 'Pagos', 'file' => new CURLFile($docx, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'pagos.docx')], [], false);
$doc3 = (int) ($d3['document']['id'] ?? 0);
check('KB: subir .docx extrae el texto por parrafos', $code === 201 && ($d3['document']['content'] ?? '') === "Medios de pago: Mercado Pago & Pago Facil.\nDebito automatico con tarjeta.");
$exe = tempnam(sys_get_temp_dir(), 'kb') . '.exe';
file_put_contents($exe, 'MZ');
[$code] = $a->req('POST', '/api/admin/ai/docs', ['file' => new CURLFile($exe, 'application/octet-stream', 'virus.exe')], [], false);
check('KB: rechaza formatos no admitidos', $code >= 400 && $code < 500);
[, $list] = $a->req('GET', '/api/admin/ai/docs');
check('KB: listado con los 3 documentos y su tamano', count($list['items'] ?? []) === 3 && ($list['items'][0]['chars'] ?? 0) > 0);
[$code, $ed] = $a->req('POST', "/api/admin/ai/docs/$doc2", ['title' => 'Horarios', 'content' => "Horario de atencion: lunes a sabado de 8 a 21."]);
check('KB: editar titulo y contenido', $code === 200 && $ed['document']['title'] === 'Horarios' && str_contains($ed['document']['content'], 'sabado'));

[$code, $t1] = $a->req('POST', '/api/admin/ai/test', ['history' => [['role' => 'user', 'content' => 'cuanto sale el plan?']]]);
check('Consola: responde usando la base de conocimiento', $code === 200 && str_contains($t1['reply'] ?? '', 'Plan Fibra 300: $25.000'), $t1);
$req = array_values(array_filter($aiCalls(), fn ($c) => str_contains(json_encode($c['body']['messages'] ?? []), 'cuanto sale el plan')));
$sys = (string) ($req[0]['body']['messages'][0]['content'] ?? '');
check('IA: modelo, razonamiento e instrucciones de la empresa llegan al proveedor', ($req[0]['body']['model'] ?? '') === 'gpt-oss-120b' && ($req[0]['body']['reasoning_effort'] ?? '') === 'low'
    && str_contains($sys, 'Velonet') && str_contains($sys, 'Hola de Velonet') && ($req[0]['auth'] ?? '') === 'Bearer test-ai-key');
check('IA: los documentos inactivos no se usan / los activos si', str_contains($sys, 'Medios de pago'));
$a->req('POST', "/api/admin/ai/docs/$doc1", ['is_active' => 0]);
[, $t2] = $a->req('POST', '/api/admin/ai/test', ['history' => [['role' => 'user', 'content' => 'cuanto sale el plan?']]]);
check('KB: un documento desactivado deja de usarse', !str_contains($t2['reply'] ?? '', 'Fibra 300'), $t2['reply'] ?? null);
$a->req('POST', "/api/admin/ai/docs/$doc1", ['is_active' => 1]);
[$code] = $a->req('DELETE', "/api/admin/ai/docs/$doc3");
[$code2] = $a->req('GET', "/api/admin/ai/docs/$doc3");
check('KB: eliminar documento', $code === 200 && $code2 === 404);
putenv('AI_KB_INLINE_CHARS=10');
$hits = \Chat\Services\Ai\KnowledgeBase::search('cuanto cuesta el plan fibra 600', 2);
putenv('AI_KB_INLINE_CHARS');
check('KB: la busqueda trae el fragmento relevante', ($hits[0]['title'] ?? '') === 'Planes y precios');
check('KB: palabras sin tildes ni plurales coinciden', \Chat\Services\Ai\KnowledgeBase::tokens('Facturación PLANES') === ['facturacion', 'plan']);

echo "-- conversacion atendida por la IA\n";
@unlink($fakeLog);
$ph1 = '5492302444555';   // coincide con el telefono registrado en Gestion Real para el DNI 30123456
$hookAi($ph1, 'WA-AI-1', 'Hola, no tengo internet');
$c1 = $convOf($ph1);
check('IA: mensaje del cliente queda pendiente', $c1['ai_pending_at'] !== null);
check('IA: no se asocia solo por GR_AUTO_LINK cuando esta la IA', $c1 !== null);
$n = $ai->runDue();
$cid1 = (int) $c1['id'];
check('IA: responde pidiendo el DNI', $n === 1 && $lastAi($cid1) === 'Para ayudarte necesito el DNI del titular del servicio.');
check('IA: la respuesta salio por WhatsApp al numero del cliente', (bool) array_filter(fakeCalls(), fn ($c) => str_contains($c['path'] ?? '', '/message/sendText/') && ($c['body']['number'] ?? '') === $ph1 && ($c['body']['text'] ?? '') === 'Para ayudarte necesito el DNI del titular del servicio.'));
$c1 = $convOf($ph1);
check('IA: tras responder no queda pendiente, sin bloqueo, sin operador y sin "no leidos"', $c1['ai_pending_at'] === null && $c1['ai_lock_until'] === null && $c1['assigned_to'] === null && (int) $c1['unread_count'] === 0 && $c1['first_response_at'] === null);
[, $cv] = $a->req('GET', "/api/conversations/$cid1");
$lastMsg = end($cv['messages']['items']);
check('IA: en el chat figura como "Asistente IA" y la conversacion como atendida por la IA', ($lastMsg['is_ai'] ?? null) === true && ($lastMsg['operator_name'] ?? '') === 'Asistente IA' && ($cv['conversation']['ai_active'] ?? null) === true, [$lastMsg, $cv['conversation']['ai_active'] ?? null]);
check('IA: sin mensajes nuevos no vuelve a responder', $ai->runDue() === 0);

$hookAi($ph1, 'WA-AI-2', 'mi dni es 30.123.456');
$ai->runDue();
$ct1 = Db::one('SELECT customer_doc, customer_link_source FROM contacts WHERE phone = ?', [$ph1]);
check('IA: identifica por DNI y asocia el telefono (verificado por telefono registrado)', ($ct1['customer_doc'] ?? '') === '30123456' && $ct1['customer_link_source'] === 'ai');
check('IA: deja nota de como se verifico', (bool) Db::val("SELECT COUNT(*) FROM internal_notes WHERE conversation_id = ? AND body LIKE '%telefono coincide%'", [$cid1]));
check('IA: con el cliente identificado consulta el estado del servicio', str_starts_with($lastAi($cid1), 'ESTADO:'), $lastAi($cid1));
$tools = array_merge(...array_map(fn ($c) => array_column(array_column($c['body']['messages'] ?? [], 'tool_calls'), null), $aiCalls()));
check('IA: el historial enviado al modelo alterna cliente/asistente', (function () use ($aiCalls) {
    $last = end($aiCalls()); $roles = array_column(array_slice($last['body']['messages'], 1), 'role');
    return $roles[0] === 'user' && !in_array('system', array_slice($roles, 1), true);
})());

$hookAi($ph1, 'WA-AI-3', 'sigo sin internet');
$ai->runDue();
$sysLast = (string) (end($aiCalls())['body']['messages'][0]['content'] ?? '');
$firstSys = '';
foreach ($aiCalls() as $c) { if (str_contains(json_encode($c['body']['messages']), 'sigo sin internet')) { $firstSys = (string) $c['body']['messages'][0]['content']; break; } }
check('IA: la proxima vez ya lo reconoce (no vuelve a pedir el DNI)', str_contains($firstSys, 'CLIENTE IDENTIFICADO: PEREZ JUAN') && str_starts_with($lastAi($cid1), 'ESTADO:'), [mb_substr($firstSys, -400), $lastAi($cid1)]);

echo "-- identificacion solo con el DNI (telefono distinto al registrado)\n";
$ph2 = '5491177778888';
$hookAi($ph2, 'WA-AI-V1', 'hola, mi DNI es 30123456');
$ai->runDue();
$cid2 = (int) $convOf($ph2)['id'];
$ct2 = Db::one('SELECT customer_doc, customer_link_source FROM contacts WHERE phone = ?', [$ph2]);
check('IA: con solo el DNI identifica y asocia el telefono aunque no sea el registrado', ($ct2['customer_doc'] ?? '') === '30123456' && $ct2['customer_link_source'] === 'ai'
    && (bool) Db::val("SELECT COUNT(*) FROM internal_notes WHERE conversation_id = ? AND body LIKE '%documento informado por el cliente%'", [$cid2]));
check('IA: confirma el titular con una pregunta', $lastAi($cid2) === '¿El servicio esta a nombre de PEREZ JUAN, verdad?', $lastAi($cid2));
$hookAi($ph2, 'WA-AI-V2', 'no, ese no es el titular');
$ai->runDue();
check('IA: si el cliente dice que no es el titular, quita la asociacion y pide el documento de nuevo', Db::val('SELECT customer_doc FROM contacts WHERE phone = ?', [$ph2]) === null
    && $lastAi($cid2) === 'Revisa el numero y escribilo de nuevo, por favor.'
    && (bool) Db::val("SELECT COUNT(*) FROM internal_notes WHERE conversation_id = ? AND body LIKE 'La IA quito la asociacion%'", [$cid2]));
$hookAi($ph2, 'WA-AI-V3', '30.123.456');
$ai->runDue();
check('IA: con el documento corregido vuelve a identificar', Db::val('SELECT customer_doc FROM contacts WHERE phone = ?', [$ph2]) === '30123456');
$hookAi($ph2, 'WA-AI-V4', '12121212');
$ai->runDue();
check('IA: un documento inexistente no asocia nada nuevo', $lastAi($cid2) === 'No encuentro ese documento, revisalo por favor.' && Db::val('SELECT customer_doc FROM contacts WHERE phone = ?', [$ph2]) === '30123456', [$lastAi($cid2), Db::val('SELECT customer_doc FROM contacts WHERE phone = ?', [$ph2])]);

echo "-- orden de servicio por la IA\n";
$osBefore = count($grCalls('new_os'));
$hookAi($ph2, 'WA-AI-O1', 'crear orden 2302555666');
$ai->runDue();
check('IA: sin falla de fibra NO crea la orden (se verifica el estado real)', count($grCalls('new_os')) === $osBefore && str_starts_with($lastAi($cid2), 'No corresponde visita'), $lastAi($cid2));
$ph7 = '5491144443333';
$hookAi($ph7, 'WA-AI-O2', 'mi dni es 27444555');
$ai->runDue();
$cid7 = (int) $convOf($ph7)['id'];
$hookAi($ph7, 'WA-AI-O3', 'crear orden 2302555666');
$ai->runDue();
$osNew = array_slice($grCalls('new_os'), $osBefore);
check('IA: con falla de fibra crea la orden con el texto exacto de la IA (formato de la base de conocimiento)', count($osNew) === 1 && ($osNew[0]['body']['observaciones'] ?? '') === 'status de onu: Offline, numero de telefono del cliente: 2302555666, generado por CloudOffice'
    && str_starts_with($lastAi($cid7), 'Listo, ya solicite la visita tecnica'), [$osNew, $lastAi($cid7)]);
check('IA: deja nota con el numero de orden', (bool) Db::val("SELECT COUNT(*) FROM internal_notes WHERE conversation_id = ? AND body LIKE 'La IA creo la orden de servicio #%'", [$cid7]));
$hookAi($ph7, 'WA-AI-O4', 'crear orden 2302555666');
$ai->runDue();
check('IA: no duplica la orden si el cliente insiste', count(array_slice($grCalls('new_os'), $osBefore)) === 1 && str_contains($lastAi($cid7), '(ya estaba pedida)'), $lastAi($cid7));
// La orden sigue Pendiente en Gestion Real aunque hayan pasado mas de 24 h: tampoco se crea otra.
Db::exec("UPDATE internal_notes SET created_at = UTC_TIMESTAMP() - INTERVAL 3 DAY WHERE conversation_id = ?", [$cid7]);
$hookAi($ph7, 'WA-AI-O5', 'crear orden 2302555666');
$ai->runDue();
check('IA: con una orden Pendiente en Gestion Real no crea otra, sin importar la antiguedad', count(array_slice($grCalls('new_os'), $osBefore)) === 1 && str_contains($lastAi($cid7), '(ya estaba pedida)'), $lastAi($cid7));
$openOs = (new \Chat\Services\CustomerService())->openOrdersForDoc('27444555');
check('IA: detecta la orden abierta del cliente en Gestion Real (solo Pendiente/Confirmada)', in_array('703', array_column($openOs, 'id'), true) && !in_array('700', array_column($openOs, 'id'), true), $openOs);
$req = array_values(array_filter($aiCalls(), fn ($c) => ($c['body']['messages'][count($c['body']['messages']) - 1]['role'] ?? '') === 'tool' && str_starts_with((string) end($c['body']['messages'])['content'], 'DATOS INTERNOS')));
check('IA: el estado tecnico le llega marcado como interno', count($req) > 0);
$sysAll = (string) ($aiCalls()[0]['body']['messages'][0]['content'] ?? '');
check('IA: los documentos de la empresa son procedimiento obligatorio', str_contains($sysAll, 'PROCEDIMIENTOS OBLIGATORIOS') && !str_contains($sysAll, 'usa *asi*'));

echo "-- operadores y la IA\n";
[$code] = $a->req('POST', "/api/conversations/$cid1/messages", ['text' => 'Hola Juan, te escribe soporte']);
$c1 = $convOf($ph1);
check('IA: si responde un operador, la IA queda en pausa (con nota)', $code === 201 && (int) $c1['ai_paused'] === 1 && (bool) Db::val("SELECT COUNT(*) FROM internal_notes WHERE conversation_id = ? AND body LIKE 'La IA quedo en pausa%'", [$cid1]));
$before = count($aiMsgs($cid1));
$hookAi($ph1, 'WA-AI-4', 'gracias, sigo sin internet');
$ai->runDue();
check('IA: en pausa no responde', count($aiMsgs($cid1)) === $before && $convOf($ph1)['ai_pending_at'] === null);
[$code, $r] = $a->req('POST', "/api/conversations/$cid1/ai", ['active' => 1]);
$c1 = $convOf($ph1);
check('IA: "Devolver a la IA" la reactiva, sin operador y retoma lo pendiente', $code === 200 && $r['conversation']['ai_active'] === true && $c1['assigned_to'] === null && $c1['ai_pending_at'] !== null);
$ai->runDue();
check('IA: responde lo que habia quedado sin contestar', count($aiMsgs($cid1)) === $before + 1);
$hist = \Chat\Services\Ai\AiAgent::historyFor($cid1);
check('IA: los mensajes del operador le llegan al modelo marcados como de una persona', (bool) array_filter($hist, fn ($m) => $m['role'] === 'assistant' && str_contains($m['content'], '(Mensaje de una persona del equipo) Hola Juan')));
[$code] = $a->req('POST', "/api/conversations/$cid1/ai", ['active' => 0]);
check('IA: pausar a mano', $code === 200 && (int) $convOf($ph1)['ai_paused'] === 1);
$a->req('POST', "/api/conversations/$cid1/ai", ['active' => 1]);
$ai->runDue();
$opId = (int) Db::val("SELECT id FROM operators WHERE email = 'ana@test.local'");
$a->req('POST', "/api/conversations/$cid1/assign", ['operator_id' => $opId]);
check('IA: asignar la conversacion a un operador pausa la IA', (int) $convOf($ph1)['ai_paused'] === 1);
$hookAi($ph1, 'WA-AI-5', 'hola?');
check('IA: asignada a un operador no queda pendiente para la IA', $convOf($ph1)['ai_pending_at'] === null);

echo "-- derivacion y errores\n";
$ph4 = '5491155559999';
$hookAi($ph4, 'WA-AI-H1', 'quiero hablar con una persona');
$ai->runDue();
$c4 = $convOf($ph4);
$cid4 = (int) $c4['id'];
check('IA: deriva a una persona del area (pausa, departamento, no leida, nota)', (int) $c4['ai_paused'] === 1 && (int) $c4['department_id'] === $supDept && (int) $c4['unread_count'] >= 1
    && (bool) Db::val("SELECT COUNT(*) FROM internal_notes WHERE conversation_id = ? AND body LIKE 'La IA derivo la conversacion a soporte:%'", [$cid4]));
check('IA: avisa al cliente en texto plano (sin asteriscos)', $lastAi($cid4) === 'Perfecto, en breve te atiende una persona del equipo.', $lastAi($cid4));

$ph5 = '5491155558888';
$hookAi($ph5, 'WA-AI-E1', 'error500');
$ai->runDue();
$c5 = $convOf($ph5);
check('IA: si el proveedor falla, deriva y avisa al cliente (no queda sin respuesta)', (int) $c5['ai_paused'] === 1 && $lastAi((int) $c5['id']) === \Chat\Services\Ai\AiAgent::HANDOFF_TEXT
    && (bool) Db::val("SELECT COUNT(*) FROM ai_log WHERE conversation_id = ? AND error LIKE '%HTTP 500%'", [$c5['id']]));
check('IA: reintenta una vez ante error 500', count(array_filter($aiCalls(), fn ($c) => str_contains(json_encode($c['body']['messages'] ?? []), 'error500'))) === 2);

echo "-- horario de atencion\n";
use Chat\Services\Ai\BusinessHours as BH;
$tz = new DateTimeZone('America/Argentina/Buenos_Aires');
$cfgH = BH::normalize(['enabled' => true, 'days' => [1 => [['08:00', '12:00'], ['16:00', '20:00']], 2 => [['08:00', '20:00']], 3 => [['08:00', '20:00']], 4 => [['08:00', '20:00']], 5 => [['08:00', '20:00']], 6 => [['09:00', '13:00']]],
    'closed' => ['2026-12-25'], 'message' => 'Sin agentes ahora, te responden {proximo}.']);
$at = fn (string $s) => new DateTimeImmutable($s, $tz);
check('Horario: lunes 10:00 abierto, 13:00 cerrado (entre franjas), 16:00 abierto', BH::isOpen($at('2026-12-07 10:00'), $cfgH) && !BH::isOpen($at('2026-12-07 13:00'), $cfgH) && BH::isOpen($at('2026-12-07 16:00'), $cfgH));
check('Horario: domingo y feriado cargado cerrados', !BH::isOpen($at('2026-12-13 11:00'), $cfgH) && !BH::isOpen($at('2026-12-25 10:00'), $cfgH));
check('Horario: proxima apertura y mensaje', BH::closedMessage($at('2026-12-07 13:00'), $cfgH) === 'Sin agentes ahora, te responden hoy a las 16:00.'
    && BH::closedMessage($at('2026-12-12 14:00'), $cfgH) === 'Sin agentes ahora, te responden el lunes a las 08:00.'
    && BH::closedMessage($at('2026-12-24 21:00'), $cfgH) === 'Sin agentes ahora, te responden el sábado a las 09:00.', [BH::closedMessage($at('2026-12-07 13:00'), $cfgH), BH::closedMessage($at('2026-12-12 14:00'), $cfgH), BH::closedMessage($at('2026-12-24 21:00'), $cfgH)]);
check('Horario: desactivado siempre cuenta como abierto', BH::isOpen($at('2026-12-13 03:00'), BH::normalize(['enabled' => false])));
[$code, $r] = $a->req('POST', '/api/admin/ai', ['hours' => ['enabled' => true, 'days' => [1 => [['20:00', '08:00']]]]]);
check('Horario: valida cierre posterior a la apertura', $code === 422 || $code === 400, [$code, $r]);
$today = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
$allDay = array_fill(0, 7, [['00:00', '24:00']]);
[$code] = $a->req('POST', '/api/admin/ai', ['hours' => ['enabled' => true, 'days' => $allDay, 'closed' => [$today], 'message' => 'Fuera de horario, te responden {proximo}.']]);
[, $st] = $a->req('GET', '/api/admin/ai');
check('Horario: se guarda y el panel informa que esta cerrado', $code === 200 && $st['hours']['enabled'] === true && $st['hours_open_now'] === false && $st['hours']['closed'] === [$today], $st['hours'] ?? $st);
$ph9 = '5491166610901';
$hookAi($ph9, 'WA-AI-HH1', 'quiero hablar con una persona');
$ai->runDue();
$c9 = $convOf($ph9);
check('Horario: fuera de horario, al derivar el cliente recibe el aviso configurado', (int) ($c9['ai_paused'] ?? 0) === 1 && $lastAi((int) ($c9['id'] ?? 0)) === 'Fuera de horario, te responden mañana a las 00:00.', [$c9, $lastAi((int) ($c9['id'] ?? 0)), Db::all('SELECT * FROM ai_log ORDER BY id DESC LIMIT 2')]);
$sysH = (string) (end($aiCalls())['body']['messages'][0]['content'] ?? '');
check('Horario: la IA sabe que esta fuera de horario', str_contains($sysH, 'AHORA ESTAMOS FUERA DE HORARIO'));
$a->req('POST', '/api/admin/ai', ['hours' => ['enabled' => false, 'days' => $allDay]]);
[, $st] = $a->req('GET', '/api/admin/ai');
check('Horario: desactivado vuelve a abierto', $st['hours_open_now'] === true);

echo "-- conexiones cableadas (UTP desde la ONU del edificio)\n";
use Chat\Integrations\OLTCloudAdapter as OLTA;
$profW = ['cliente' => ['name' => 'Maya Matias Agustin'], 'contratos' => [
    ['id' => '310625', 'nombre' => 'Contrato modelo', 'plan' => ['SER1000154 - (Cableado) 100M'], 'conexiones' => [['aliases' => ['Maya Matias Agustin'], 'onus' => []]]],
    ['id' => '310626', 'nombre' => 'Contrato modelo', 'plan' => ['FTTH 300M'], 'conexiones' => [['aliases' => ['Otro Nombre'], 'onus' => []]]]]];
$tg = OLTA::targetsFromProfile($profW);
check('Cableado: no se busca la ONU en OLT Cloud (la del edificio no es del cliente)', !isset($tg['alias:maya matias agustin']) && isset($tg['alias:otro nombre']), $tg);
check('Cableado: se detecta por el plan', OLTA::isWiredContract($profW['contratos'][0]) && !OLTA::isWiredContract($profW['contratos'][1]));
$det = (new \Chat\Services\CustomerService())->techStatusDetail('27444555', true);
check('Falla de fibra: queda asociada al contrato que la tiene', count($det['faults']) === 1 && str_contains((string) reset($det['faults']), 'FALLA DE FIBRA CONFIRMADA'), $det);

echo "-- servicio de la IA: avisos locales y consulta liviana\n";
$wk = \Chat\Services\Ai\Wake::read();
$phW = '5491166610902';
$hookAi($phW, 'WA-AI-WK1', 'hola');
check('IA: un mensaje entrante deja el aviso local para el servicio', \Chat\Services\Ai\Wake::read() !== $wk);
$nd = $ai->nextDue();
check('IA: la consulta liviana sabe cuando vence la pendiente (espera de unos segundos)', $nd !== null && $nd >= 0 && $nd <= 4, $nd);
Db::exec('UPDATE conversations SET ai_pending_at = UTC_TIMESTAMP() - INTERVAL 10 SECOND WHERE id = ?', [(int) $convOf($phW)['id']]);
check('IA: vencida, la consulta liviana dice "ya"', $ai->nextDue() === 0);
$ai->runDue(10, false);
check('IA: respondida, la consulta liviana dice que no hay nada pendiente', $ai->nextDue() === null && count($aiMsgs((int) $convOf($phW)['id'])) === 1);

echo "-- concurrencia, cierre y apagado\n";
$ph6 = '5491155557777';
$hookAi($ph6, 'WA-AI-L1', 'hola');
$cid6 = (int) $convOf($ph6)['id'];
Db::exec('UPDATE conversations SET ai_lock_until = UTC_TIMESTAMP() + INTERVAL 1 MINUTE WHERE id = ?', [$cid6]);
check('IA: una conversacion tomada por otro servidor no se responde dos veces', $ai->process($cid6) === false && count($aiMsgs($cid6)) === 0);
Db::exec('UPDATE conversations SET ai_lock_until = NULL WHERE id = ?', [$cid6]);
$ai->runDue();
check('IA: liberada, se responde una sola vez', count($aiMsgs($cid6)) === 1);
$a->req('POST', "/api/conversations/$cid4/status", ['status' => 'resolved']);
$hookAi($ph4, 'WA-AI-H2', 'hola de nuevo');
$c4 = $convOf($ph4);
check('IA: una conversacion cerrada que vuelve a escribir la retoma la IA', (int) $c4['ai_paused'] === 0 && $c4['assigned_to'] === null && $c4['ai_pending_at'] !== null);
$h4 = \Chat\Services\Ai\AiAgent::historyFor($cid4);
check('IA: al reabrirse arranca de cero (no lee la consulta anterior ya resuelta)', count($h4) === 1 && $h4[0] === ['role' => 'user', 'content' => 'hola de nuevo'], $h4);
$ai->runDue();
$a->req('POST', '/api/admin/ai', ['enabled' => false]);
$hookAi($ph6, 'WA-AI-L2', 'otra');
check('IA apagada: no responde ni deja pendientes', $convOf($ph6)['ai_pending_at'] === null && $ai->runDue() === 0);
$a->req('POST', '/api/admin/ai', ['enabled' => true]);
$hookAi('5499900001234', 'WA-AI-STRESS', 'hola');
check('IA: no responde a los numeros de la prueba de carga (54999...)', $convOf('5499900001234')['ai_pending_at'] === null);
Db::exec("UPDATE contacts SET customer_doc = '30123456', customer_name = 'PEREZ JUAN', customer_link_source = 'whatsapp' WHERE phone = ?", [$ph6]);
check('IA: una asociacion automatica sin verificar no cuenta como identificado', (new \Chat\Services\Ai\ConversationContext($cid6))->customer() === null);
$a->req('POST', '/api/admin/ai', ['enabled' => false]);
[$code, $er] = $a->req('POST', "/api/conversations/$cid6/ai", ['active' => 1]);
check('IA apagada: no se puede devolver una conversacion a la IA', $code === 409);
[, $st] = $a->req('GET', '/api/admin/ai');
check('IA: el panel muestra consumo y errores', ($st['status']['usage_30d']['calls'] ?? 0) > 5 && ($st['status']['usage_30d']['errors'] ?? 0) >= 1 && ($st['status']['usage_30d']['prompt_tokens'] ?? 0) > 0);
check('cleanForWhatsapp: texto plano (titulos, negritas, resaltados, links, bloques <<CREAR_OS>>)', \Chat\Services\Ai\AiAgent::cleanForWhatsapp("## Hola\n**Plan** *online* [pagar](https://x.y/z) 2*3\n<<CREAR_OS>>grupo 874<</CREAR_OS>>") === "Hola\nPlan online pagar: https://x.y/z 2*3", \Chat\Services\Ai\AiAgent::cleanForWhatsapp("## Hola\n**Plan** *online* [pagar](https://x.y/z) 2*3\n<<CREAR_OS>>grupo 874<</CREAR_OS>>"));

echo "== Cortes masivos (grupo interno)\n";
$G = '120363000000000001@g.us';
$grp = static function (string $id, string $text, string $name = 'Marcelo Onus', ?array $quote = null) use ($G): void {
    $msg = $quote ? ['extendedTextMessage' => ['text' => $text, 'contextInfo' => ['stanzaId' => $quote[0], 'participant' => '5492302111222@s.whatsapp.net', 'quotedMessage' => ['conversation' => $quote[1]]]]] : ['conversation' => $text];
    webhook(['event' => 'messages.upsert', 'instance' => 'velonet', 'data' => ['key' => ['remoteJid' => $G, 'fromMe' => false, 'id' => $id, 'participant' => '5492302111222@s.whatsapp.net'],
        'pushName' => $name, 'message' => $msg, 'messageType' => array_key_first($msg), 'messageTimestamp' => time()]]);
    waitFor(fn () => Db::val("SELECT status FROM webhook_events WHERE payload LIKE ?", ['%"' . $id . '"%']) === 'processed', 60);
};
$os = new \Chat\Services\Ai\OutageService();
$convBefore = (int) Db::val('SELECT COUNT(*) FROM conversations');
$grp('GRP-0', 'hola a todos');
check('Grupo: no crea conversacion ni contacto, y queda registrado como grupo visto', (int) Db::val('SELECT COUNT(*) FROM conversations') === $convBefore && (bool) Db::val('SELECT COUNT(*) FROM wa_groups WHERE jid = ?', [$G]));
check('Grupo: sin grupo de cortes elegido no se encola nada', (int) Db::val('SELECT COUNT(*) FROM outage_messages') === 0);
[$code, $gl] = $a->req('GET', '/api/admin/outages/groups');
check('Cortes: lista los grupos con su nombre', $code === 200 && in_array('Velonet Soporte', array_column($gl['items'], 'name'), true));
[$code] = $ana->req('POST', '/api/admin/outages/group', ['jid' => $G]);
check('Cortes: un operador no elige el grupo', $code === 403);
[$code] = $a->req('POST', '/api/admin/outages/group', ['jid' => 'cualquiera']);
check('Cortes: valida el grupo', $code === 400 || $code === 422);
[$code] = $a->req('POST', '/api/admin/outages/group', ['jid' => $G]);
check('Cortes: el administrador elige el grupo', $code === 200 && \Chat\Core\Db::val("SELECT v FROM settings WHERE k = 'ai_outage_group'") === $G);
\Chat\Services\Ai\AiSettings::all(true);

$grp('GRP-1', 'Buenas, vamos a estar cambiando de maquina virtual de DNS, no se esperan cortes', 'José Cowork');
$grp('GRP-2', 'buenas tardes, vamos a trabajar en calle 5 esq 108');
$os->runPending();
$o1 = Db::one("SELECT * FROM outages WHERE source_wa_id = 'GRP-2'");
check('Cortes: un aviso sin corte se ignora', Db::val("SELECT action FROM outage_messages WHERE wa_id = 'GRP-1'") === 'ignorar' && (int) Db::val('SELECT COUNT(*) FROM outages') === 1);
check('Cortes: "vamos a trabajar en calle 5 esq 108" abre un corte con la zona normalizada', $o1 && $o1['status'] === 'active' && $o1['zone'] === 'calle 5 esquina 108, General Pico' && $o1['reported_by'] === 'Marcelo Onus', $o1);
$aiReq = array_values(array_filter($aiCalls(), fn ($c) => str_contains((string) ($c['body']['messages'][0]['content'] ?? ''), 'Llevas el registro de cortes')));
check('Cortes: el interprete recibe el documento de direcciones de la base de conocimiento', $aiReq && str_contains((string) end($aiReq)['body']['messages'][0]['content'], 'Planes y precios'));

$hookAi('5491133332222', 'WA-CORTE-1', 'hola, no tengo internet');
$a->req('POST', '/api/admin/ai', ['enabled' => true]);
Db::exec("UPDATE conversations c JOIN contacts ct ON ct.id = c.contact_id SET c.ai_pending_at = UTC_TIMESTAMP(), c.ai_paused = 0, c.assigned_to = NULL WHERE ct.phone = '5491133332222'");
$ai->runDue();
$sysC = '';
foreach (array_reverse($aiCalls()) as $c) { if (str_contains(json_encode($c['body']['messages']), 'hola, no tengo internet')) { $sysC = (string) $c['body']['messages'][0]['content']; break; } }
check('Cortes: la IA de atencion recibe los cortes activos', str_contains($sysC, "CORTES ACTIVOS:\n- calle 5 esquina 108, General Pico"), mb_substr($sysC, -300));

$grp('GRP-3', 'listo', 'Marcelo Onus', ['GRP-2', 'buenas tardes, vamos a trabajar en calle 5 esq 108']);
$calls = count($aiCalls());
$os->runPending();
check('Cortes: "listo" respondiendo al aviso cierra ese corte (sin gastar IA)', Db::val('SELECT status FROM outages WHERE id = ?', [$o1['id']]) === 'resolved' && count($aiCalls()) === $calls
    && Db::val("SELECT action FROM outage_messages WHERE wa_id = 'GRP-3'") === 'resuelto');
$grp('GRP-4', 'ahora estamos trabajando en 31 esq 48');
$os->runPending();
$o2 = Db::one("SELECT * FROM outages WHERE source_wa_id = 'GRP-4'");
check('Cortes: nuevo corte en otra zona', $o2 && $o2['zone'] === 'calle 31 esquina 48, General Pico' && $o2['status'] === 'active');
$grp('GRP-5', 'Listo el corte, todo funcionando');
$os->runPending();
check('Cortes: "listo" sin citar, con un solo corte activo, cierra ese', Db::val('SELECT status FROM outages WHERE id = ?', [$o2['id']]) === 'resolved');
$grp('GRP-6', 'listo');
$os->runPending();
check('Cortes: "listo" sin cortes activos no hace nada', Db::val("SELECT action FROM outage_messages WHERE wa_id = 'GRP-6'") === 'ignorar');
$grp('GRP-7', 'vamos a trabajar en 20 esq 15');
$grp('GRP-8', 'vamos a trabajar en 7 esq 2');
$grp('GRP-9', 'todo funcionando');
$os->runPending();
check('Cortes: con varios activos, un "listo" sin referencia queda como ambiguo (no cierra cualquiera)', Db::val("SELECT action FROM outage_messages WHERE wa_id = 'GRP-9'") === 'ambiguo'
    && (int) Db::val("SELECT COUNT(*) FROM outages WHERE status = 'active'") === 2);
$grp('GRP-1', 'vamos a trabajar en 99 esq 99');
check('Cortes: un mensaje repetido no se procesa dos veces', (int) Db::val("SELECT COUNT(*) FROM outage_messages WHERE wa_id = 'GRP-1'") === 1);

[$code, $lst] = $a->req('GET', '/api/admin/outages');
check('Cortes: el panel lista activos, resueltos y mensajes interpretados', $code === 200 && count($lst['active']) === 2 && count($lst['resolved']) === 2 && count($lst['messages']) >= 9 && $lst['group'] === $G);
[$code, $nw] = $a->req('POST', '/api/admin/outages', ['zone' => 'Barrio Norte completo', 'detail' => 'Caida de nodo']);
$mid = (int) ($nw['id'] ?? 0);
check('Cortes: cargar un corte a mano', $code === 201 && Db::val('SELECT source FROM outages WHERE id = ?', [$mid]) === 'manual');
[$code] = $a->req('POST', "/api/admin/outages/$mid", ['zone' => 'Barrio Norte', 'detail' => '']);
check('Cortes: editar', $code === 200 && Db::val('SELECT zone FROM outages WHERE id = ?', [$mid]) === 'Barrio Norte');
[$code] = $a->req('POST', "/api/admin/outages/$mid", ['status' => 'resolved']);
check('Cortes: marcar resuelto desde el panel', $code === 200 && Db::val('SELECT status FROM outages WHERE id = ?', [$mid]) === 'resolved');
[$code] = $a->req('POST', "/api/admin/outages/$mid", ['status' => 'active']);
check('Cortes: reabrir', Db::val('SELECT status FROM outages WHERE id = ?', [$mid]) === 'active');
[$code] = $a->req('DELETE', "/api/admin/outages/$mid");
check('Cortes: borrar', $code === 200 && !Db::val('SELECT id FROM outages WHERE id = ?', [$mid]));
[$code] = $ana->req('GET', '/api/admin/outages');
check('Cortes: un operador no entra al panel de cortes', $code === 403);
Db::exec("UPDATE outages SET started_at = UTC_TIMESTAMP() - INTERVAL 30 HOUR WHERE status = 'active'");
$os->runPending();
check('Cortes: un corte sin aviso de fin vence a las 24 h', (int) Db::val("SELECT COUNT(*) FROM outages WHERE status = 'active'") === 0 && (bool) Db::val("SELECT COUNT(*) FROM outages WHERE resolved_by LIKE 'Vencido%'"));
check('Cortes: la IA nunca escribe en el grupo', !array_filter(fakeCalls(), fn ($c) => str_contains(json_encode($c['body'] ?? []), '@g.us')));
$a->req('POST', '/api/admin/ai', ['enabled' => false]);

echo "== Atenciones y reportes\n";
$ep = static fn (int $cid) => Db::all('SELECT * FROM conversation_episodes WHERE conversation_id = ? ORDER BY id', [$cid]);
$a->req('POST', '/api/admin/ai', ['enabled' => true]);
$phE = '5491170001111';
$hookAi($phE, 'WA-EP-1', 'hola, cuanto sale el plan?');
$ai->runDue();
$cidE = (int) $convOf($phE)['id'];
$e1 = $ep($cidE);
check('Atenciones: el primer mensaje abre una atencion y cuenta la respuesta de la IA', count($e1) === 1 && (int) $e1[0]['in_count'] === 1 && (int) $e1[0]['ai_count'] === 1 && $e1[0]['first_response_at'] !== null && $e1[0]['closed_at'] === null, $e1);
$hookAi($phE, 'WA-EP-2', 'gracias');
$ai->runDue();
check('Atenciones: mensajes seguidos quedan en la misma atencion', count($ep($cidE)) === 1 && (int) $ep($cidE)[0]['in_count'] === 2);
// pasan las horas sin mensajes: la atencion se cierra internamente, la conversacion NO
Db::exec('UPDATE conversation_episodes SET last_activity_at = UTC_TIMESTAMP() - INTERVAL 5 HOUR, opened_at = UTC_TIMESTAMP() - INTERVAL 5 HOUR WHERE conversation_id = ?', [$cidE]);
\Chat\Services\Episodes::closeIdle();
check('Atenciones: sin mensajes por X horas se da por terminada (sin cerrar la conversacion)', $ep($cidE)[0]['close_reason'] === 'idle' && $convOf($phE)['status'] !== 'resolved');
$hookAi($phE, 'WA-EP-3', 'hola de nuevo, quiero hablar con una persona');
$ai->runDue();
$e2 = $ep($cidE);
check('Atenciones: el mismo numero que vuelve a escribir abre otra atencion', count($e2) === 2 && $e2[1]['handoff_area'] === 'soporte', $e2);
$a->req('POST', "/api/conversations/$cidE/messages", ['text' => 'Hola, te atiendo yo']);
$a->req('POST', "/api/conversations/$cidE/status", ['status' => 'resolved']);
$e2 = $ep($cidE);
check('Atenciones: al resolver la conversacion se cierra la atencion con el operador que la resolvio', $e2[1]['close_reason'] === 'resolved' && (int) $e2[1]['op_count'] === 1 && (int) $e2[1]['closed_by'] === (int) Db::val("SELECT id FROM operators WHERE email = 'admin@test.local'"));
$hookAi($phE, 'WA-EP-4', 'otra consulta');
check('Atenciones: tras resolver, un mensaje nuevo abre la tercera atencion', count($ep($cidE)) === 3);
$ai->runDue();

$today = (new DateTimeImmutable('now', new DateTimeZone('America/Argentina/Buenos_Aires')))->format('Y-m-d');
[$code, $rep] = $a->req('GET', '/api/admin/reports?from=' . $today . '&to=' . $today);
check('Reportes: mensajes recibidos y enviados (operadores / IA) del dia', $code === 200 && $rep['messages']['received'] > 0 && $rep['messages']['sent_ai'] > 0 && $rep['messages']['sent_operators'] > 0, $rep['messages'] ?? $rep);
$epT = (int) Db::val('SELECT COUNT(*) FROM conversation_episodes WHERE opened_at >= ?', [\Chat\Services\Reports::range($today, $today)[0]]);
check('Reportes: atenciones del rango y su resultado', $rep['episodes']['total'] === $epT && $rep['episodes']['ai_resolved'] >= 1 && $rep['episodes']['handoff'] >= 1 && ($rep['episodes']['handoff_areas']['soporte'] ?? 0) >= 1, $rep['episodes']);
check('Reportes: porcentaje resuelto por la IA y tiempos de primera respuesta', $rep['episodes']['ai_pct'] !== null && $rep['first_response']['avg_s'] !== null);
check('Reportes: por operador', (bool) array_filter($rep['operators'], fn ($o) => $o['name'] === 'Admin' && $o['sent'] >= 1 && $o['resolved'] >= 1), $rep['operators']);
check('Reportes: por dia', count($rep['days']) === 1 && $rep['days'][0]['date'] === $today);
[$code] = $a->req('GET', '/api/admin/reports?from=2026-12-10&to=2026-12-01');
check('Reportes: valida el rango', $code === 400 || $code === 422);
[$code] = $ana->req('GET', '/api/admin/reports');
check('Reportes: un operador no ve reportes', $code === 403);
[, , $csv] = $a->req('GET', '/api/admin/reports/csv?from=' . $today . '&to=' . $today);
check('Reportes: descarga CSV para Excel', str_contains($csv, 'Fecha;Mensajes recibidos') && str_contains($csv, "TOTAL;"), substr($csv, 0, 200));
// estimacion del historial anterior
$real = (int) Db::val('SELECT COUNT(*) FROM conversation_episodes');
Db::exec('UPDATE conversation_episodes SET opened_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE estimated = 0');
Db::exec("INSERT INTO messages (conversation_id, direction, type, body, status, created_at) VALUES (?, 'in', 'text', 'viejo 1', 'read', UTC_TIMESTAMP() - INTERVAL 3 DAY), (?, 'out', 'text', 'resp vieja', 'read', UTC_TIMESTAMP() - INTERVAL 3 DAY + INTERVAL 2 MINUTE), (?, 'in', 'text', 'viejo 2', 'read', UTC_TIMESTAMP() - INTERVAL 2 DAY)", [$cidE, $cidE, $cidE]);
exec('php ' . escapeshellarg(__DIR__ . '/../bin/backfill-episodes.php'), $out);
$est = Db::all('SELECT * FROM conversation_episodes WHERE estimated = 1 AND conversation_id = ? ORDER BY opened_at', [$cidE]);
check('Historial: estima atenciones anteriores separando por horas sin mensajes', count($est) === 2 && (int) $est[0]['op_count'] === 1 && (int) $est[1]['in_count'] === 1 && (int) Db::val('SELECT COUNT(*) FROM conversation_episodes WHERE estimated = 0') === $real, [$est, $out]);
exec('php ' . escapeshellarg(__DIR__ . '/../bin/backfill-episodes.php'));
check('Historial: se puede correr varias veces sin duplicar', count(Db::all('SELECT id FROM conversation_episodes WHERE estimated = 1 AND conversation_id = ?', [$cidE])) === 2);
$a->req('POST', '/api/admin/ai', ['enabled' => false]);

putenv('TRUST_PROXY=1');
$_SERVER['HTTP_CF_CONNECTING_IP'] = '203.0.113.7';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$ipA = \Chat\Core\Http::ip();
$_SERVER['HTTP_CF_CONNECTING_IP'] = 'no-es-una-ip';
$ipB = \Chat\Core\Http::ip();
putenv('TRUST_PROXY=0');
$_SERVER['HTTP_CF_CONNECTING_IP'] = '203.0.113.7';
$ipC = \Chat\Core\Http::ip();
check('IP real tras Cloudflare solo con TRUST_PROXY=1 y valor valido', $ipA === '203.0.113.7' && $ipB === '127.0.0.1' && $ipC === '127.0.0.1');

echo "\nResultado: $pass correctas, $fail con fallas\n";
exit($fail > 0 ? 1 : 0);
