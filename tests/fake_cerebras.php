<?php
declare(strict_types=1);

/**
 * Cerebras simulado (API de chat completions compatible con OpenAI) para tests/e2e.php.
 * Decide de forma deterministica segun el ultimo mensaje: pide herramientas o responde texto.
 */
$log = getenv('AI_FAKE_LOG') ?: sys_get_temp_dir() . '/fake_ai.jsonl';
$raw = file_get_contents('php://input') ?: '';
$b = json_decode($raw, true) ?: [];
file_put_contents($log, json_encode(['path' => $_SERVER['REQUEST_URI'] ?? '', 'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? '', 'body' => $b], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
header('Content-Type: application/json');

if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer test-ai-key') {
    http_response_code(401);
    echo json_encode(['message' => 'Wrong API Key']);
    return;
}
$msgs = $b['messages'] ?? [];
$system = (string) ($msgs[0]['content'] ?? '');
$last = end($msgs) ?: [];
$users = array_values(array_filter($msgs, static fn ($m) => ($m['role'] ?? '') === 'user'));
$lastUser = (string) (end($users)['content'] ?? '');
$lastUserDigits = preg_replace('/(?<=\d)[.\-](?=\d)/', '', $lastUser);
$allText = implode("\n", array_map(static fn ($m) => is_string($m['content'] ?? null) ? $m['content'] : '', $msgs));
$assistantText = implode("\n", array_map(static fn ($m) => ($m['role'] ?? '') === 'assistant' && is_string($m['content'] ?? null) ? $m['content'] : '', $msgs));
$toolNames = array_map(static fn ($t) => $t['function']['name'], $b['tools'] ?? []);

$text = static function (string $t): void {
    echo json_encode(['id' => 'x', 'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $t]]],
        'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 30]], JSON_UNESCAPED_UNICODE);
};
$call = static function (string $name, array $args = []) use ($toolNames): void {
    if (!in_array($name, $toolNames, true)) {   // ultima vuelta sin herramientas
        echo json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Sin herramientas disponibles.']]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]]);
        return;
    }
    echo json_encode(['id' => 'x', 'choices' => [['index' => 0, 'finish_reason' => 'tool_calls', 'message' => ['role' => 'assistant', 'content' => null,
        'tool_calls' => [['id' => 'call_' . substr(md5($name . json_encode($args) . microtime()), 0, 8), 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode($args, JSON_UNESCAPED_UNICODE)]]]]]],
        'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 10]], JSON_UNESCAPED_UNICODE);
};

// ---- interprete del grupo de cortes
if (str_contains($system, 'Llevas el registro de cortes')) {
    $body = preg_replace('/^\[[^\]]*\] [^:]+: /', '', strtok($lastUser, "\n"));
    preg_match_all('/^#(\d+):/m', $system, $ids);
    $first = isset($ids[1][0]) ? (int) $ids[1][0] : null;
    $j = ['accion' => 'ignorar', 'corte_id' => null, 'resuelve_id' => null, 'zona' => '', 'detalle' => ''];
    if (preg_match('/no se esperan cortes/i', $body)) {
        // aviso sin corte
    } elseif (preg_match('/(?:trabajar|trabajando|corte)\s+en\s+(.+)$/i', $body, $m)) {
        $zona = preg_replace('/\bcalle\b\s*/i', '', $m[1]);
        $zona = 'calle ' . preg_replace('/\s+esq\s+/i', ' esquina ', trim($zona)) . ', General Pico';
        $j = ['accion' => 'nuevo', 'corte_id' => null, 'resuelve_id' => preg_match('/^listo/i', $body) ? $first : null, 'zona' => $zona, 'detalle' => ''];
    } elseif (preg_match('/^listo|todo funcionando/i', $body)) {
        $j['accion'] = 'resuelto';
    }
    $text('Interpretacion: ' . json_encode($j, JSON_UNESCAPED_UNICODE));
    return;
}
if (str_contains($lastUser, 'error500')) {
    http_response_code(500);
    echo json_encode(['message' => 'Internal error']);
    return;
}

// ---- respuesta a una herramienta
if (($last['role'] ?? '') === 'tool') {
    $r = (string) $last['content'];
    if (preg_match('/^Cliente encontrado: (.+?)\. Quedo identificado/', $r, $mm)) {
        if (stripos(implode(' ', array_column($users, 'content')), 'internet') !== false) {
            $call('estado_servicio');
            return;
        }
        $text('¿El servicio esta a nombre de ' . $mm[1] . ', verdad?');
        return;
    }
    if (str_starts_with($r, 'Orden de servicio creada')) { $text('Listo, ya solicite la visita tecnica. Te van a llamar a ese numero para coordinar.'); return; }
    if (str_starts_with($r, 'NO SE CREO OTRA ORDEN')) { $text('Tu reclamo ya esta registrado (ya estaba pedida).'); return; }
    if (str_starts_with($r, 'NO SE CREO LA ORDEN')) { $text('No corresponde visita: ' . mb_substr($r, 20, 60)); return; }
    if (str_starts_with($r, 'Listo, se quito')) { $text('Revisa el numero y escribilo de nuevo, por favor.'); return; }
    if (str_starts_with($r, 'No hay ningun cliente')) { $text('No encuentro ese documento, revisalo por favor.'); return; }
    if (str_starts_with($r, 'Listo: la conversacion quedo')) { $text('**Perfecto**, en breve te atiende una persona del equipo.'); return; }
    $text('ESTADO: ' . (str_contains($r, 'Bloqueada') ? 'bloqueada' : (str_contains($r, 'estado=') ? 'onu' : 'otro')) . ' | ' . mb_substr($r, 0, 80));
    return;
}

// ---- respuesta a un mensaje del cliente
if (preg_match('/crear orden (\d+)/', $lastUser, $m)) {
    $call('crear_orden_servicio', ['telefono_contacto' => $m[1], 'observaciones' => 'status de onu: Offline, numero de telefono del cliente: ' . $m[1] . ', generado por CloudOffice']);
    return;
}
if (preg_match('/humano|persona/i', $lastUser)) {
    $call('derivar_a_humano', ['area' => 'soporte', 'resumen' => 'El cliente pide hablar con una persona']);
    return;
}
if (preg_match('/precio|plan|cuanto/i', $lastUser)) {
    if (preg_match('/Plan Fibra 300[^\n]*/', $system, $m)) { $text('Segun nuestra info: ' . $m[0]); return; }
    if (in_array('buscar_informacion', $toolNames, true)) { $call('buscar_informacion', ['consulta' => $lastUser]); return; }
    $text('No tengo esa informacion.');
    return;
}
if (preg_match('/(?<!\d)(\d{7,8}|\d{11})(?!\d)/', $lastUserDigits, $m)) {
    $call('buscar_cliente', ['documento' => $m[1]]);
    return;
}
if (preg_match('/^no\b.*(no es|ese no)/i', trim($lastUser))) {
    $call('documento_incorrecto');
    return;
}
if (stripos($lastUser, 'internet') !== false) {
    if (str_contains($system, 'CLIENTE IDENTIFICADO')) { $call('estado_servicio'); return; }
    $text('Para ayudarte necesito el DNI del titular del servicio.');
    return;
}
$text('Hola, soy el asistente virtual. En que te puedo ayudar?');
