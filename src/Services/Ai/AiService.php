<?php
declare(strict_types=1);

namespace Chat\Services\Ai;

use Chat\Core\ApiException;
use Chat\Core\Config;
use Chat\Core\Db;
use Chat\Core\Log;
use Chat\Integrations\Ai\LlmClient;
use Chat\Services\ChatService;

/**
 * Orquesta la IA en las conversaciones:
 *  - el webhook marca la conversacion como pendiente (markPending) cuando escribe el cliente;
 *  - bin/ai-worker.php (servicio) toma las pendientes, espera unos segundos por si el cliente manda varios
 *    mensajes seguidos, llama al agente y envia la respuesta por WhatsApp.
 * Con varios servidores, cada conversacion se reclama de forma atomica: la responde uno solo.
 *
 * La IA responde solo si: esta encendida (Administracion > IA) + hay clave, la conversacion no esta pausada
 * y no esta asignada a un operador. Si responde un operador o la toma, la IA se pausa en esa conversacion.
 */
final class AiService
{
    public function __construct(private ?ChatService $chat = null, private ?AiAgent $agent = null)
    {
    }

    // ------------------------------------------------------------------ desde el webhook

    /** Llamado por cada mensaje entrante. $wasResolved: la conversacion estaba cerrada (nueva consulta). */
    public static function onInbound(int $convId, bool $wasResolved, string $phone = ''): void
    {
        // Los numeros 54999... son de la prueba de carga (bin/stress-test.php): nunca se responden.
        if (!AiSettings::active() || str_starts_with($phone, '54999')) {
            return;
        }
        if ($wasResolved) {
            // Consulta nueva sobre una conversacion cerrada: vuelve a atenderla la IA desde cero.
            // La IA no arrastra la consulta anterior (ya resuelta): lee desde el mensaje nuevo. El cliente sigue identificado.
            Db::exec(
                'UPDATE conversations SET ai_paused = 0, assigned_to = NULL,
                        ai_history_from = (SELECT MAX(m.id) FROM messages m WHERE m.conversation_id = ? AND m.direction = \'in\') WHERE id = ?',
                [$convId, $convId]
            );
        }
        if (Db::exec('UPDATE conversations SET ai_pending_at = UTC_TIMESTAMP() WHERE id = ? AND ai_paused = 0 AND assigned_to IS NULL', [$convId]) > 0) {
            Wake::ping();
        }
    }

    // ------------------------------------------------------------------ worker

    /**
     * Procesa las conversaciones pendientes. Devuelve cuantas respondio.
     * $housekeeping: relee la configuracion y hace el mantenimiento de cortes (lo usa el cron). El servicio
     * (bin/ai-worker.php) lo hace por su cuenta una vez por minuto, para no consultar la base en cada vuelta.
     */
    public function runDue(int $max = 10, bool $housekeeping = true): int
    {
        // Mensajes del grupo de cortes (funciona aunque la IA no este respondiendo a clientes).
        try {
            if ($housekeeping) {
                AiSettings::all(true);
            }
            (new OutageService())->runPending(20, $housekeeping);
        } catch (\Throwable $e) {
            Log::error('cortes', $e->getMessage());
        }
        if (!AiSettings::active()) {
            return 0;
        }
        $debounce = max(0, (int) Config::get('AI_DEBOUNCE_SECONDS', '3'));
        $ids = Db::all(
            'SELECT id FROM conversations WHERE ai_pending_at IS NOT NULL AND ai_pending_at <= UTC_TIMESTAMP() - INTERVAL ' . $debounce . ' SECOND
               AND (ai_lock_until IS NULL OR ai_lock_until < UTC_TIMESTAMP()) ORDER BY ai_pending_at LIMIT ' . max(1, $max)
        );
        $n = 0;
        $this->busy = count($ids) > 2;   // varias conversaciones esperando: el modo humano se apura
        foreach ($ids as $r) {
            if ($this->process((int) $r['id'], $debounce)) {
                $n++;
            }
        }
        return $n;
    }

    public function process(int $convId, int $debounce = 0): bool
    {
        $claimed = Db::exec(
            'UPDATE conversations SET ai_lock_until = UTC_TIMESTAMP() + INTERVAL 150 SECOND, ai_pending_at = NULL
             WHERE id = ? AND ai_pending_at IS NOT NULL AND ai_pending_at <= UTC_TIMESTAMP() - INTERVAL ' . $debounce . ' SECOND
               AND (ai_lock_until IS NULL OR ai_lock_until < UTC_TIMESTAMP())',
            [$convId]
        );
        if ($claimed !== 1) {
            return false;
        }
        $t0 = microtime(true);
        $ctx = new ConversationContext($convId);
        try {
            if (!$this->eligible($convId)) {
                return false;
            }
            $history = AiAgent::historyFor($convId);
            if (!$history || end($history)['role'] !== 'user') {
                return false; // ya se respondio todo
            }
            // El cliente solo agradece o se despide ("gracias", "👍", "no, nada mas"): no se responde.
            // Un mensaje que nadie contesta es una senal de bot para WhatsApp, y una persona tampoco responderia.
            if (self::isClosingOnly($history)) {
                $this->log($convId, 'closing', null, ['prompt_tokens' => 0, 'completion_tokens' => 0], [], $t0, null);
                return true;
            }
            $perHour = max(1, (int) Config::get('AI_MAX_REPLIES_PER_HOUR', '20'));
            $recent = (int) Db::val('SELECT COUNT(*) FROM messages WHERE conversation_id = ? AND is_ai = 1 AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR', [$convId]);
            if ($recent >= $perHour) {
                $ctx->handoff('otro', 'La IA llego al limite de ' . $perHour . ' respuestas por hora en esta conversacion.');
                $this->reply($convId, AiAgent::handoffText());
                return true;
            }

            $res = ($this->agent ?? new AiAgent())->run($ctx, $history);
            $this->log($convId, 'reply', $res['model'], $res['usage'], $res['tools'], $t0, null);

            // Si mientras pensaba un operador tomo la conversacion, no se envia nada.
            if ($ctx->handoffArea === null && !$this->eligible($convId)) {
                return false;
            }
            $reply = $res['reply'];
            $emptyKey = 'ai_empty:' . $convId;
            // La IA eligio no contestar a un cierre que el filtro no reconocio ("genial, ya anda todo"): no se envia nada.
            if ($reply === null && $ctx->handoffArea === null && (!empty($res['silent']) || self::silentOk($history))) {
                return true;
            }
            if ($reply === null) {
                // Vacia aun despues de pedirsela de nuevo (2 veces): se reintenta solo en 45 segundos, sin avisar nada.
                // Solo si vuelve a fallar se pasa a una persona: no se puede dejar al cliente sin respuesta.
                if ((string) Db::val('SELECT v FROM app_state WHERE k = ?', [$emptyKey]) === '') {
                    Db::exec("INSERT INTO app_state (k, v) VALUES (?, '1') ON DUPLICATE KEY UPDATE v = '1'", [$emptyKey]);
                    Db::exec('UPDATE conversations SET ai_pending_at = UTC_TIMESTAMP() + INTERVAL 45 SECOND WHERE id = ? AND ai_pending_at IS NULL', [$convId]);
                    Log::error('ai', 'La IA devolvio una respuesta vacia 3 veces seguidas: se reintenta en 45 segundos.', ['conversation' => $convId]);
                    return false;
                }
                Db::exec('DELETE FROM app_state WHERE k = ?', [$emptyKey]);
                $ctx->handoff('otro', 'La IA no pudo generar una respuesta (fallo tambien al reintentar). Revisar la conversacion.');
                $reply = AiAgent::handoffMessage();
            } else {
                Db::exec('DELETE FROM app_state WHERE k = ?', [$emptyKey]);
            }
            // Derivo fuera del horario de atencion: el cliente recibe el aviso configurado (lo decide el sistema, no la IA).
            if ($ctx->handoffArea !== null && !BusinessHours::isOpen()) {
                $reply = BusinessHours::closedMessage();
            }
            $this->reply($convId, $reply);
            return true;
        } catch (\Throwable $e) {
            Log::error('ai', $e->getMessage(), ['conversation' => $convId]);
            $this->log($convId, 'reply', null, ['prompt_tokens' => 0, 'completion_tokens' => 0], [], $t0, $e->getMessage());
            try {
                if ($this->eligible($convId)) {
                    $ctx->handoff('otro', 'La IA no pudo responder por un error: ' . mb_substr($e->getMessage(), 0, 200));
                    $this->reply($convId, AiAgent::handoffText());
                }
            } catch (\Throwable $e2) {
                Log::error('ai', 'Derivacion tras error: ' . $e2->getMessage(), ['conversation' => $convId]);
            }
            return false;
        } finally {
            Db::exec('UPDATE conversations SET ai_lock_until = NULL WHERE id = ?', [$convId]);
        }
    }

    private function eligible(int $convId): bool
    {
        $r = Db::one('SELECT ai_paused, assigned_to FROM conversations WHERE id = ?', [$convId]);
        return $r && !(int) $r['ai_paused'] && $r['assigned_to'] === null && AiSettings::active();
    }

    /**
     * El ultimo mensaje del cliente es solo un cierre (agradece, se despide o dice que no necesita nada mas)
     * y antes ya le habia respondido la IA o el equipo.
     */
    /**
     * Si la IA devuelve una respuesta vacia, es silencio a proposito (no derivar) cuando el cliente solo dijo algo
     * corto, sin preguntar nada, despues de una respuesta: tipicamente un cierre que el filtro no reconocio.
     */
    public static function silentOk(array $history): bool
    {
        $n = count($history);
        if ($n < 2 || $history[$n - 1]['role'] !== 'user' || $history[$n - 2]['role'] !== 'assistant') {
            return false;
        }
        $t = trim((string) $history[$n - 1]['content']);
        return $t !== '' && mb_strlen($t) <= 80 && !str_contains($t, '?');
    }

    public static function isClosingOnly(array $history): bool
    {
        $n = count($history);
        if ($n < 2 || $history[$n - 1]['role'] !== 'user' || $history[$n - 2]['role'] !== 'assistant') {
            return false;
        }
        $prev = (string) $history[$n - 2]['content'];
        $t = mb_strtolower(trim((string) $history[$n - 1]['content']));
        if ($t === '' || mb_strlen($t) > 60 || str_contains($t, '?')) {
            return false;
        }
        $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
        // Emojis de cierre: cuentan como "gracias"
        $strongEmoji = (bool) preg_match('/[\x{1F44D}\x{1F64F}\x{1F64C}\x{2764}\x{1F60A}\x{1F642}\x{1F44C}\x{1F917}\x{1F618}\x{1F970}]/u', $t);
        $words = preg_split('/[^\p{L}]+/u', $t, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $allowed = ['gracias', 'gracia', 'gcias', 'grs', 'grax', 'graciass', 'muchas', 'mil', 'ok', 'oki', 'okey', 'okay', 'dale', 'listo', 'perfecto',
            'genial', 'buenisimo', 'buenisima', 'joya', 'barbaro', 'excelente', 'bueno', 'buena', 'chau', 'chao', 'saludos', 'slds', 'nos', 'vemos',
            'igualmente', 'igual', 'vos', 'a', 'por', 'todo', 'nada', 'mas', 'no', 'si', 'de', 'bien', 're', 'que', 'tengas', 'buen', 'dia', 'dias',
            'buenas', 'noches', 'tardes', 'abrazo', 'jaja', 'jajaja', 'entendido', 'entiendo', 'super', 'amable', 'muy', 'sos', 'un', 'una', 'crack',
            'ahi', 'esta', 'ya', 'esto', 'era', 'eso', 'seria', 'sería', 'necesito', 'gracias!'];
        foreach ($words as $w) {
            if (!in_array($w, $allowed, true) && !preg_match('/^(gra+cias+|ja+|graci+as)$/u', $w)) {
                return false;   // dice algo mas que un cierre
            }
        }
        $strong = $strongEmoji || (bool) array_intersect($words, ['gracias', 'gracia', 'gcias', 'grs', 'grax', 'graciass', 'chau', 'chao', 'saludos', 'slds', 'igualmente', 'abrazo'])
            || (bool) preg_grep('/^gra+cias+$/u', $words) || str_contains($t, 'nada mas') || str_contains($t, 'eso era') || str_contains($t, 'eso seria');
        if ($strong) {
            return true;
        }
        $asked = str_contains($prev, '?');
        // "no" a "¿algo mas?" / "¿otra consulta?"
        if ($words === ['no'] || $words === ['no', 'no']) {
            return (bool) preg_match('/algo m[aá]s|otra consulta|en algo m[aá]s|alguna otra/iu', $prev);
        }
        // "perfecto", "genial", "listo", "ok", "dale": cierre solo si no le habiamos hecho una pregunta
        return !$asked && $words !== [] && !array_diff($words, ['ok', 'oki', 'okey', 'okay', 'dale', 'listo', 'perfecto', 'genial', 'buenisimo', 'buenisima', 'joya', 'barbaro', 'excelente', 'bueno', 'buena', 'super', 'entendido', 'entiendo', 're', 'muy', 'bien']);
    }

    /** Hay varias conversaciones esperando respuesta en esta pasada. */
    private bool $busy = false;

    /**
     * Envia la respuesta de la IA. Con el modo humano: marca como leido un momento despues, muestra "escribiendo..."
     * segun el largo, parte las respuestas largas y (si esta activado) agrega pequenas imperfecciones.
     */
    private function reply(int $convId, string $text): void
    {
        if (!HumanMode::enabled()) {
            self::throttle();
            $this->chat()->sendAiText($convId, $text);
            return;
        }
        // Como una persona que abre la app: "en linea" para que WhatsApp muestre el "escribiendo..." (con la cuenta
        // desconectada no se ve). El vigilante la vuelve a poner desconectada un rato despues, salvo en horario.
        \Chat\Services\WhatsAppGuard::goOnline();
        usleep(HumanMode::readDelayMs($this->busy) * 1000);
        $this->chat()->markWhatsAppRead($convId);
        foreach (HumanMode::split($text) as $i => $part) {
            if (HumanMode::typosEnabled()) {
                $part = HumanMode::imperfect($part);
            }
            if ($i > 0) {
                usleep(random_int(400, 1200) * 1000);   // pausa entre un mensaje y el siguiente
            }
            self::throttle();
            $this->chat()->sendAiText($convId, $part, HumanMode::typingMs($part, $this->busy));
        }
    }

    /**
     * Tope de mensajes por minuto de la IA para todo el numero (AI_MAX_SENDS_PER_MINUTE, por defecto 12):
     * si se juntan muchas conversaciones, los envios se espacian en lugar de salir todos de golpe.
     */
    private static function throttle(): void
    {
        static $sent = [];
        $limit = max(1, (int) Config::get('AI_MAX_SENDS_PER_MINUTE', '12'));
        for ($i = 0; $i < 120; $i++) {
            $now = microtime(true);
            $sent = array_values(array_filter($sent, static fn ($t) => $now - $t < 60));
            if (count($sent) < $limit) {
                break;
            }
            usleep(500000);
        }
        $sent[] = microtime(true);
    }

    private function chat(): ChatService
    {
        return $this->chat ??= new ChatService();
    }

    private function log(?int $convId, string $kind, ?string $model, array $usage, array $tools, float $t0, ?string $error): void
    {
        try {
            Db::exec(
                'INSERT INTO ai_log (conversation_id, kind, model, prompt_tokens, completion_tokens, tools, duration_ms, error) VALUES (?,?,?,?,?,?,?,?)',
                [$convId, $kind, $model, $usage['prompt_tokens'] ?? 0, $usage['completion_tokens'] ?? 0, $tools ? mb_substr(implode(',', $tools), 0, 500) : null,
                 (int) round((microtime(true) - $t0) * 1000), $error !== null ? mb_substr($error, 0, 500) : null]
            );
        } catch (\Throwable $e) {
            Log::error('ai', 'ai_log: ' . $e->getMessage());
        }
    }

    // ------------------------------------------------------------------ operadores

    /** Pausar la IA o devolverle la conversacion. Al devolverla queda sin asignar y, si el cliente espera respuesta, contesta. */
    public static function setActive(array $op, int $convId, bool $active): void
    {
        if (!Db::val('SELECT id FROM conversations WHERE id = ?', [$convId])) {
            throw new ApiException('Conversacion no encontrada', 404);
        }
        if ($active) {
            if (!AiSettings::active(true)) {
                throw new ApiException('La IA esta apagada o sin configurar (Administracion > IA).', 409);
            }
            Db::exec(
                "UPDATE conversations SET ai_paused = 0, assigned_to = NULL,
                        ai_pending_at = IF(last_direction = 'in', UTC_TIMESTAMP(), NULL) WHERE id = ?",
                [$convId]
            );
            Wake::ping();
            $txt = $op['name'] . ' devolvio la conversacion a la IA';
        } else {
            Db::exec('UPDATE conversations SET ai_paused = 1, ai_pending_at = NULL WHERE id = ?', [$convId]);
            $txt = $op['name'] . ' pauso la IA en esta conversacion';
        }
        Db::exec("INSERT INTO internal_notes (conversation_id, operator_id, kind, body) VALUES (?, ?, 'system', ?)", [$convId, $op['id'], $txt]);
    }

    // ------------------------------------------------------------------ consola de prueba y estado

    /**
     * Prueba desde Administracion > IA. Usa Gestion Real/OLT reales pero no escribe en ninguna conversacion.
     * @param list<array{role:string, content:string}> $history
     */
    public function test(array $history, array $state, string $phone): array
    {
        if (!LlmClient::isConfigured()) {
            throw new ApiException('Falta la clave de la IA (AI_API_KEY en .env).', 409);
        }
        $clean = [];
        foreach (array_slice($history, -30) as $m) {
            $role = ($m['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
            $content = trim(mb_substr((string) ($m['content'] ?? ''), 0, 4000));
            if ($content !== '') {
                $clean[] = ['role' => $role, 'content' => $content];
            }
        }
        if (!$clean || end($clean)['role'] !== 'user') {
            throw new ApiException('Escribi un mensaje para probar.');
        }
        $cust = is_array($state['customer'] ?? null) && !empty($state['customer']['doc'])
            ? ['doc' => preg_replace('/\D+/', '', (string) $state['customer']['doc']), 'name' => mb_substr((string) ($state['customer']['name'] ?? ''), 0, 150)] : null;
        $ctx = new TestContext(preg_replace('/\D+/', '', $phone) ?: '5490000000000', $cust);
        $t0 = microtime(true);
        $silent = static fn (array $tools, array $usage) => ['reply' => '', 'silent' => true, 'tools' => $tools, 'handoff' => null, 'order' => null,
            'state' => $ctx->state(), 'usage' => $usage, 'ms' => (int) round((microtime(true) - $t0) * 1000)];
        // Igual que en el chat real: si el cliente solo agradece o se despide, no se responde (ni se consulta a la IA).
        if (self::isClosingOnly($clean)) {
            return $silent([], ['prompt_tokens' => 0, 'completion_tokens' => 0]);
        }
        try {
            $res = ($this->agent ?? new AiAgent())->run($ctx, $clean);
        } catch (\Throwable $e) {
            $this->log(null, 'test', null, [], [], $t0, $e->getMessage());
            throw new ApiException($e->getMessage(), 502);
        }
        $this->log(null, 'test', $res['model'], $res['usage'], $res['tools'], $t0, null);
        if ($res['reply'] === null && $ctx->handoffArea === null && (!empty($res['silent']) || self::silentOk($clean))) {
            return $silent($res['tools'], $res['usage']);
        }
        $reply = $res['reply'] ?? '(sin respuesta)';
        if ($ctx->handoffArea && !BusinessHours::isOpen()) {
            $reply = BusinessHours::closedMessage();
        }
        return [
            'reply' => $reply,
            'tools' => $res['tools'],
            'handoff' => $ctx->handoffArea ? ['area' => $ctx->handoffArea, 'summary' => $ctx->handoffSummary] : null,
            'order' => $ctx->order,
            'state' => $ctx->state(),
            'ms' => (int) round((microtime(true) - $t0) * 1000),
            'usage' => $res['usage'],
        ];
    }

    public static function status(): array
    {
        $seen = Db::val("SELECT v FROM app_state WHERE k = 'ai_worker_seen'");
        $agg = static fn (string $since) => Db::one(
            "SELECT COUNT(*) AS calls, COALESCE(SUM(prompt_tokens), 0) AS pin, COALESCE(SUM(completion_tokens), 0) AS pout, COALESCE(SUM(error IS NOT NULL), 0) AS errors
             FROM ai_log WHERE created_at >= $since"
        );
        $today = $agg("UTC_TIMESTAMP() - INTERVAL 1 DAY");
        $month = $agg("UTC_TIMESTAMP() - INTERVAL 30 DAY");
        $fmt = static fn (array $r) => ['calls' => (int) $r['calls'], 'prompt_tokens' => (int) $r['pin'], 'completion_tokens' => (int) $r['pout'], 'errors' => (int) $r['errors']];
        return [
            'configured' => LlmClient::isConfigured(),
            'model' => Config::get('AI_MODEL', 'gpt-oss-120b'),
            'base_url' => Config::get('AI_BASE_URL', 'https://api.cerebras.ai/v1'),
            'worker_seen' => $seen ? str_replace(' ', 'T', (string) $seen) . 'Z' : null,
            'worker_age' => $seen ? max(0, time() - (int) strtotime($seen . ' UTC')) : null,
            'last_error' => Db::val('SELECT error FROM ai_log WHERE error IS NOT NULL AND created_at > UTC_TIMESTAMP() - INTERVAL 1 DAY ORDER BY id DESC LIMIT 1'),
            'pending' => (int) Db::val('SELECT COUNT(*) FROM conversations WHERE ai_pending_at IS NOT NULL'),
            'handling' => (int) Db::val("SELECT COUNT(*) FROM conversations WHERE ai_paused = 0 AND assigned_to IS NULL AND status <> 'resolved'"),
            'usage_24h' => $fmt($today),
            'usage_30d' => $fmt($month),
        ];
    }

    /**
     * Una sola consulta liviana: cuantos segundos faltan para la proxima conversacion pendiente (0 = ya),
     * y si hay mensajes del grupo de cortes sin procesar. null = no hay nada pendiente.
     */
    public function nextDue(): ?int
    {
        $debounce = max(0, (int) Config::get('AI_DEBOUNCE_SECONDS', '3'));
        $conv = AiSettings::active() && LlmClient::isConfigured()
            ? '(SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), MIN(ai_pending_at)) FROM conversations WHERE ai_pending_at IS NOT NULL)'
            : 'NULL';
        $out = AiSettings::get('ai_outage_group') !== '' && LlmClient::isConfigured()
            ? "(SELECT COUNT(*) FROM outage_messages WHERE status = 'pending')"
            : '0';
        try {
            $r = Db::one("SELECT $conv AS c, $out AS o");
        } catch (\PDOException $e) {
            if (($e->errorInfo[0] ?? '') !== '42S02') {   // sin migracion de cortes
                throw $e;
            }
            $r = Db::one("SELECT $conv AS c, 0 AS o");
        }
        $next = null;
        if ($r['c'] !== null) {
            $next = max(0, (int) $r['c'] + $debounce);
        }
        if ((int) $r['o'] > 0) {
            $next = 0;
        }
        return $next;
    }

    public static function heartbeat(): void
    {
        Db::exec("INSERT INTO app_state (k, v) VALUES ('ai_worker_seen', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)", [gmdate('Y-m-d H:i:s')]);
    }
}
