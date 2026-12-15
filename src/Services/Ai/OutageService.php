<?php
declare(strict_types=1);

namespace Chat\Services\Ai;

use Chat\Core\ApiException;
use Chat\Core\Config;
use Chat\Core\Db;
use Chat\Core\Log;
use Chat\Integrations\Ai\LlmClient;

/**
 * Cortes masivos.
 *  - El numero de la IA esta en el grupo interno de soporte. Los mensajes de ESE grupo (Administracion > Cortes)
 *    entran a una cola; nunca se muestran como chats ni se responden.
 *  - El servicio de IA los interpreta: corte nuevo, corte resuelto, actualizacion o nada.
 *  - La IA de atencion recibe los cortes activos y los compara con el domicilio del cliente.
 */
final class OutageService
{
    private const RESOLVE_WORDS = '/^\s*(listo|ya\s+(esta|está|quedo|quedó|anda|funciona)|solucionado|resuelto|arreglado|terminado|todo\s+(ok|bien|funcionando)|funcionando)\b/iu';

    public function __construct(private ?LlmClient $llm = null)
    {
    }

    // ------------------------------------------------------------------ webhook

    public static function onGroupMessage(array $g): void
    {
        try {
            Db::exec('INSERT INTO wa_groups (jid, last_message_at) VALUES (?, ?) ON DUPLICATE KEY UPDATE last_message_at = VALUES(last_message_at)',
                [$g['group_jid'], gmdate('Y-m-d H:i:s', $g['ts'])]);
            if ($g['group_jid'] !== AiSettings::get('ai_outage_group') || $g['type'] !== 'text' || trim((string) $g['body']) === '') {
                return;
            }
            Db::exec(
                'INSERT IGNORE INTO outage_messages (wa_id, group_jid, sender_name, body, quoted_wa_id, quoted_body, sent_at) VALUES (?,?,?,?,?,?,?)',
                [$g['wa_id'], $g['group_jid'], $g['from_me'] ? 'Empresa' : ($g['push_name'] ? mb_substr($g['push_name'], 0, 120) : null),
                 mb_substr(trim((string) $g['body']), 0, 4000), $g['quoted_wa_id'], $g['quoted_preview'] !== null ? mb_substr($g['quoted_preview'], 0, 1000) : null,
                 gmdate('Y-m-d H:i:s', $g['ts'])]
            );
            Wake::ping();
        } catch (\PDOException $e) {
            if (($e->errorInfo[0] ?? '') !== '42S02') {   // sin migracion 007: se ignora
                throw $e;
            }
        }
    }

    // ------------------------------------------------------------------ worker

    /** Interpreta los mensajes pendientes del grupo (en orden). Devuelve cuantos proceso. */
    public function runPending(int $max = 20, bool $maintenance = true): int
    {
        if (!LlmClient::isConfigured() || AiSettings::get('ai_outage_group') === '') {
            return 0;
        }
        if ($maintenance) {
            $this->maintenance();
        }
        $n = 0;
        foreach (Db::all("SELECT id FROM outage_messages WHERE status = 'pending' ORDER BY sent_at, id LIMIT " . max(1, $max)) as $r) {
            if (Db::exec("UPDATE outage_messages SET status = 'processing' WHERE id = ? AND status = 'pending'", [$r['id']]) !== 1) {
                continue;
            }
            $msg = Db::one('SELECT * FROM outage_messages WHERE id = ?', [$r['id']]);
            try {
                [$action, $outageId] = $this->interpret($msg);
                Db::exec("UPDATE outage_messages SET status = 'done', action = ?, outage_id = ?, error = NULL WHERE id = ?", [$action, $outageId, $r['id']]);
            } catch (\Throwable $e) {
                Log::error('cortes', $e->getMessage(), ['message' => $r['id']]);
                Db::exec("UPDATE outage_messages SET status = 'error', error = ? WHERE id = ?", [mb_substr($e->getMessage(), 0, 500), $r['id']]);
            }
            $n++;
        }
        return $n;
    }

    /**
     * Cortes vencidos y mensajes que quedaron "procesando" por un corte del servicio (vuelven a la cola).
     * El servicio la llama una vez por minuto; el cron, en cada pasada.
     */
    public function maintenance(): void
    {
        if (AiSettings::get('ai_outage_group') === '') {
            return;
        }
        try {
            $this->expireOld();
            Db::exec("UPDATE outage_messages SET status = 'pending' WHERE status = 'processing' AND created_at < UTC_TIMESTAMP() - INTERVAL 10 MINUTE");
        } catch (\PDOException $e) {
            if (($e->errorInfo[0] ?? '') !== '42S02') {
                throw $e;
            }
        }
    }

    /** @return array{0:string, 1:?int} accion y corte afectado */
    private function interpret(array $m): array
    {
        $active = self::active();
        $quotedOutage = null;
        if ($m['quoted_wa_id']) {
            $quotedOutage = Db::one("SELECT * FROM outages WHERE source_wa_id = ? AND status = 'active'", [$m['quoted_wa_id']]);
        }
        // Atajo sin IA: "listo" respondiendo al mensaje que abrio el corte.
        if ($quotedOutage && preg_match(self::RESOLVE_WORDS, (string) $m['body'])) {
            $this->resolve((int) $quotedOutage['id'], $m['sender_name'], (string) $m['body'], $m['sent_at']);
            return ['resuelto', (int) $quotedOutage['id']];
        }

        $res = ($this->llm ??= LlmClient::fromConfig())->chat([
            ['role' => 'system', 'content' => $this->prompt($active)],
            ['role' => 'user', 'content' => $this->describe($m, $quotedOutage)],
        ], [], ['temperature' => 0, 'max_tokens' => 800, 'reasoning_effort' => 'low']);
        $j = self::parseJson((string) ($res['message']['content'] ?? ''));
        if (!$j) {
            throw new \RuntimeException('La IA no devolvio una interpretacion valida.');
        }
        $action = strtolower((string) ($j['accion'] ?? 'ignorar'));
        $id = isset($j['corte_id']) && is_numeric($j['corte_id']) ? (int) $j['corte_id'] : null;
        $zone = mb_substr(trim((string) ($j['zona'] ?? '')), 0, 255);
        $detail = mb_substr(trim((string) ($j['detalle'] ?? '')), 0, 500);
        $activeIds = array_map(static fn ($o) => (int) $o['id'], $active);

        switch ($action) {
            case 'nuevo':
                if ($zone === '') {
                    return ['ambiguo', null];
                }
                $also = isset($j['resuelve_id']) && is_numeric($j['resuelve_id']) ? (int) $j['resuelve_id'] : null;
                if ($also !== null && in_array($also, $activeIds, true)) {
                    $this->resolve($also, $m['sender_name'], (string) $m['body'], $m['sent_at']);
                }
                $oid = Db::insert(
                    "INSERT INTO outages (status, zone, detail, source, source_wa_id, source_text, reported_by, started_at) VALUES ('active', ?, ?, 'group', ?, ?, ?, ?)",
                    [$zone, $detail !== '' ? $detail : null, $m['wa_id'], mb_substr((string) $m['body'], 0, 1000), $m['sender_name'], $m['sent_at']]
                );
                return ['nuevo', $oid];
            case 'resuelto':
                $id ??= $quotedOutage ? (int) $quotedOutage['id'] : (count($activeIds) === 1 ? $activeIds[0] : null);
                if ($id === null || !in_array($id, $activeIds, true)) {
                    return [$activeIds ? 'ambiguo' : 'ignorar', null];
                }
                $this->resolve($id, $m['sender_name'], (string) $m['body'], $m['sent_at']);
                return ['resuelto', $id];
            case 'actualizar':
                if ($id === null || !in_array($id, $activeIds, true)) {
                    return ['ambiguo', null];
                }
                Db::exec('UPDATE outages SET zone = IF(? <> \'\', ?, zone), detail = IF(? <> \'\', ?, detail) WHERE id = ?', [$zone, $zone, $detail, $detail, $id]);
                return ['actualizar', $id];
            default:
                return ['ignorar', null];
        }
    }

    private function prompt(array $active): string
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('America/Argentina/Buenos_Aires'));
        $list = $active
            ? implode("\n", array_map(static fn ($o) => '#' . $o['id'] . ': ' . $o['zone'] . ' (desde ' . self::localTime($o['started_at']) . ($o['reported_by'] ? ', informado por ' . $o['reported_by'] : '') . ($o['source_text'] ? ', mensaje: "' . mb_substr($o['source_text'], 0, 200) . '"' : '') . ')', $active))
            : '(ninguno)';
        $kb = KnowledgeBase::inlineText() ?? self::formatHits(KnowledgeBase::search('calle esquina entre barrio direccion altura localidad ruta km', 6));
        return <<<TXT
Llevas el registro de cortes de servicio de un proveedor de internet leyendo el grupo interno de WhatsApp de soporte tecnico.
Para el mensaje que te paso decidi UNA accion:
- "nuevo": se informa un corte o un trabajo que deja sin servicio una zona (ej: "vamos a trabajar en calle 5 esq 108", "se corto la fibra en barrio Norte", "cayo el nodo de calle 20"). Avisos de que NO habra cortes no son cortes.
- "resuelto": se informa que un corte termino ("listo", "ya quedo", "todo funcionando"). Indica corte_id del corte activo al que se refiere (por el mensaje citado, la zona o el contexto).
- "actualizar": agrega informacion a un corte activo (zona mas amplia, horario estimado). Indica corte_id.
- "ignorar": saludos, consultas, coordinacion interna, avisos sin corte.
Si un mensaje termina un corte y en el mismo texto informa uno nuevo (ej: "listo, ahora estamos en 31 esq 48"), responde "nuevo" con la zona nueva y en "resuelve_id" el corte que termino.

"zona": direccion normalizada para que la entienda un operador y se pueda comparar con domicilios de clientes, segun el documento de direcciones (ej: "calle 5 esquina 108, General Pico"). Si no dicen localidad, es General Pico.
"detalle": dato util extra (motivo, horario estimado) o vacio.

Responde SOLO un JSON, sin texto alrededor:
{"accion": "nuevo|resuelto|actualizar|ignorar", "corte_id": null, "resuelve_id": null, "zona": "", "detalle": ""}

AHORA: {$now->format('d/m/Y H:i')}
CORTES ACTIVOS:
{$list}

DOCUMENTOS DE LA EMPRESA (direcciones y referencias):
{$kb}
TXT;
    }

    private function describe(array $m, ?array $quotedOutage): string
    {
        $t = '[' . self::localTime($m['sent_at']) . '] ' . ($m['sender_name'] ?: 'Alguien') . ': ' . $m['body'];
        if ($m['quoted_body'] !== null) {
            $t .= "\n(Responde al mensaje: \"" . $m['quoted_body'] . '"' . ($quotedOutage ? ', que es el que abrio el corte #' . $quotedOutage['id'] : '') . ')';
        }
        return $t;
    }

    public static function parseJson(string $s): ?array
    {
        $a = strpos($s, '{');
        $b = strrpos($s, '}');
        if ($a === false || $b === false || $b < $a) {
            return null;
        }
        $j = json_decode(substr($s, $a, $b - $a + 1), true);
        return is_array($j) ? $j : null;
    }

    private static function formatHits(array $hits): string
    {
        return $hits ? implode("\n---\n", array_map(static fn ($h) => '[' . $h['title'] . "]\n" . $h['text'], $hits)) : '(sin documentos)';
    }

    private static function localTime(?string $utc, string $fmt = 'd/m H:i'): string
    {
        if (!$utc) {
            return '-';
        }
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('America/Argentina/Buenos_Aires'))->format($fmt);
    }

    // ------------------------------------------------------------------ registro

    public static function active(): array
    {
        return Db::all("SELECT * FROM outages WHERE status = 'active' ORDER BY started_at");
    }

    public function resolve(int $id, ?string $by, string $text, ?string $at = null): void
    {
        Db::exec("UPDATE outages SET status = 'resolved', resolved_at = ?, resolved_by = ?, resolved_text = ? WHERE id = ? AND status = 'active'",
            [$at ?? gmdate('Y-m-d H:i:s'), $by, mb_substr($text, 0, 1000), $id]);
    }

    /** Un corte que nadie cerro no queda activo para siempre (AI_OUTAGE_MAX_HOURS, 24 por defecto). */
    private function expireOld(): void
    {
        $h = max(1, (int) Config::get('AI_OUTAGE_MAX_HOURS', '24'));
        Db::exec("UPDATE outages SET status = 'resolved', resolved_at = UTC_TIMESTAMP(), resolved_by = 'Vencido (sin aviso de fin)' WHERE status = 'active' AND started_at < UTC_TIMESTAMP() - INTERVAL $h HOUR");
    }

    /** Texto para la IA de atencion (interno). */
    public static function activeTextForAi(): string
    {
        try {
            $rows = self::active();
        } catch (\PDOException $e) {
            return '';
        }
        if (!$rows) {
            return 'No hay cortes masivos informados en este momento.';
        }
        return implode("\n", array_map(static fn ($o) => '- ' . $o['zone'] . ' (desde ' . self::localTime($o['started_at'], 'H:i') . ($o['detail'] ? '; ' . $o['detail'] : '') . ')', $rows));
    }

    // ------------------------------------------------------------------ panel

    public static function adminList(): array
    {
        $fmt = static fn (array $o) => [
            'id' => (int) $o['id'], 'status' => $o['status'], 'zone' => $o['zone'], 'detail' => $o['detail'], 'source' => $o['source'],
            'source_text' => $o['source_text'], 'reported_by' => $o['reported_by'] ?? $o['creator'] ?? null,
            'started_at' => self::iso($o['started_at']), 'resolved_at' => self::iso($o['resolved_at']), 'resolved_by' => $o['resolved_by'], 'resolved_text' => $o['resolved_text'],
        ];
        $sel = 'SELECT o.*, op.name AS creator FROM outages o LEFT JOIN operators op ON op.id = o.created_by';
        return [
            'active' => array_map($fmt, Db::all("$sel WHERE o.status = 'active' ORDER BY o.started_at DESC")),
            'resolved' => array_map($fmt, Db::all("$sel WHERE o.status = 'resolved' ORDER BY o.resolved_at DESC LIMIT 30")),
            'messages' => array_map(static fn ($m) => [
                'id' => (int) $m['id'], 'sender' => $m['sender_name'], 'body' => $m['body'], 'sent_at' => self::iso($m['sent_at']),
                'status' => $m['status'], 'action' => $m['action'], 'outage_id' => $m['outage_id'] !== null ? (int) $m['outage_id'] : null, 'error' => $m['error'],
            ], Db::all('SELECT * FROM outage_messages ORDER BY id DESC LIMIT 30')),
            'group' => AiSettings::get('ai_outage_group') ?: null,
        ];
    }

    public static function create(string $zone, string $detail, array $op): int
    {
        $zone = trim($zone);
        if ($zone === '' || mb_strlen($zone) > 255) {
            throw new ApiException('Indica la zona del corte (hasta 255 caracteres).');
        }
        return Db::insert("INSERT INTO outages (status, zone, detail, source, reported_by, created_by, started_at) VALUES ('active', ?, ?, 'manual', ?, ?, UTC_TIMESTAMP())",
            [$zone, trim($detail) !== '' ? mb_substr(trim($detail), 0, 500) : null, $op['name'], $op['id']]);
    }

    public function update(int $id, array $in, array $op): void
    {
        $o = Db::one('SELECT * FROM outages WHERE id = ?', [$id]);
        if (!$o) {
            throw new ApiException('Corte no encontrado', 404);
        }
        if (($in['status'] ?? null) === 'resolved') {
            $this->resolve($id, $op['name'], 'Cerrado desde el panel');
            return;
        }
        if (($in['status'] ?? null) === 'active') {
            Db::exec("UPDATE outages SET status = 'active', resolved_at = NULL, resolved_by = NULL, resolved_text = NULL, started_at = IF(started_at < UTC_TIMESTAMP() - INTERVAL 20 HOUR, UTC_TIMESTAMP(), started_at) WHERE id = ?", [$id]);
            return;
        }
        $zone = array_key_exists('zone', $in) ? trim((string) $in['zone']) : $o['zone'];
        if ($zone === '' || mb_strlen($zone) > 255) {
            throw new ApiException('Indica la zona del corte (hasta 255 caracteres).');
        }
        $detail = array_key_exists('detail', $in) ? mb_substr(trim((string) $in['detail']), 0, 500) : (string) $o['detail'];
        Db::exec('UPDATE outages SET zone = ?, detail = ? WHERE id = ?', [$zone, $detail !== '' ? $detail : null, $id]);
    }

    public static function delete(int $id): void
    {
        Db::exec('DELETE FROM outages WHERE id = ?', [$id]);
    }

    /** Grupos para elegir: los que informa Evolution + los vistos en el webhook. */
    public static function groups(): array
    {
        $seen = [];
        foreach (Db::all('SELECT jid, name, last_message_at FROM wa_groups ORDER BY last_message_at DESC LIMIT 100') as $g) {
            $seen[$g['jid']] = ['jid' => $g['jid'], 'name' => $g['name'], 'last_message_at' => self::iso($g['last_message_at'])];
        }
        $error = null;
        try {
            foreach (\Chat\Integrations\EvolutionAdapter::fromConfig()->groups() as $g) {
                $seen[$g['jid']] = ['jid' => $g['jid'], 'name' => $g['name'], 'last_message_at' => $seen[$g['jid']]['last_message_at'] ?? null];
                Db::exec('INSERT INTO wa_groups (jid, name) VALUES (?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name)', [$g['jid'], $g['name'] !== null ? mb_substr($g['name'], 0, 200) : null]);
            }
        } catch (\Throwable $e) {
            $error = 'No se pudo pedir la lista a WhatsApp: ' . $e->getMessage();
        }
        return ['items' => array_values($seen), 'error' => $error];
    }

    private static function iso(?string $utc): ?string
    {
        return $utc ? str_replace(' ', 'T', $utc) . 'Z' : null;
    }
}
