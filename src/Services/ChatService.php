<?php
declare(strict_types=1);

namespace Chat\Services;

use Chat\Core\ApiException;
use Chat\Core\Config;
use Chat\Core\Db;
use Chat\Core\Http;
use Chat\Core\Log;
use Chat\Core\Phone;
use Chat\Integrations\EvolutionAdapter;
use Chat\Integrations\EvolutionParser;
use Chat\Services\Ai\AiService;
use Chat\Services\Ai\AiSettings;

/**
 * Logica del chat: ingesta idempotente de webhooks, envio, y acciones sobre conversaciones.
 * No conoce el formato de Evolution (eso es EvolutionParser/EvolutionAdapter) ni datos de abonados.
 */
final class ChatService
{
    private const STATUS_RANK = ['failed' => -1, 'pending' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];
    private const MEDIA_LABEL = ['image' => 'Imagen', 'video' => 'Video', 'audio' => 'Audio', 'document' => 'Documento', 'sticker' => 'Sticker'];
    private const MEDIA_ICON = ['image' => "\u{1F4F7} ", 'video' => "\u{1F3A5} ", 'audio' => "\u{1F3A4} ", 'document' => "\u{1F4C4} ", 'sticker' => ''];

    public function __construct(private ?EvolutionAdapter $wa = null)
    {
    }

    private function wa(): EvolutionAdapter
    {
        return $this->wa ??= EvolutionAdapter::fromConfig();
    }

    // ------------------------------------------------------------------ webhooks

    /** Guarda el evento crudo. Devuelve null si ya fue recibido (duplicado). */
    public function storeWebhook(array $payload, string $raw): ?int
    {
        try {
            return Db::insert(
                'INSERT INTO webhook_events (event_key, event, instance, payload) VALUES (?,?,?,?)',
                [EvolutionParser::eventKey($payload, $raw), substr(EvolutionParser::eventName($payload), 0, 60), substr((string) ($payload['instance'] ?? ''), 0, 100), $raw]
            );
        } catch (\PDOException $e) {
            if (Db::isDuplicate($e)) {
                return null;
            }
            throw $e;
        }
    }

    public function processEvent(int $id): void
    {
        $row = Db::one('SELECT * FROM webhook_events WHERE id = ?', [$id]);
        if (!$row || in_array($row['status'], ['processed', 'ignored'], true)) {
            return;
        }
        // Reclamo atomico: con varios servidores (o cron + webhook) un solo proceso toma el evento.
        $claimed = Db::exec(
            "UPDATE webhook_events SET attempts = attempts + 1, locked_until = UTC_TIMESTAMP() + INTERVAL 2 MINUTE
             WHERE id = ? AND status IN ('received','failed') AND (locked_until IS NULL OR locked_until < UTC_TIMESTAMP())",
            [$id]
        );
        if ($claimed !== 1) {
            return;
        }
        try {
            $result = $this->dispatch(json_decode($row['payload'], true) ?: []);
            Db::exec('UPDATE webhook_events SET status = ?, error = NULL, locked_until = NULL, processed_at = UTC_TIMESTAMP() WHERE id = ?', [$result, $id]);
        } catch (\Throwable $e) {
            Db::exec("UPDATE webhook_events SET status = 'failed', locked_until = NULL, error = ? WHERE id = ?", [substr($e->getMessage(), 0, 500), $id]);
            Log::error('webhook', $e->getMessage(), ['event_id' => $id]);
        }
    }

    /** Reintenta eventos fallidos o que quedaron sin procesar (cron). */
    public function retryPending(int $maxAttempts = 5, int $limit = 50): int
    {
        $ids = Db::all(
            "SELECT id FROM webhook_events
             WHERE status IN ('received','failed') AND attempts < ? AND created_at < UTC_TIMESTAMP() - INTERVAL 20 SECOND
               AND (locked_until IS NULL OR locked_until < UTC_TIMESTAMP())
             ORDER BY id LIMIT " . max(1, $limit),
            [$maxAttempts]
        );
        foreach ($ids as $r) {
            $this->processEvent((int) $r['id']);
        }
        return count($ids);
    }

    private function dispatch(array $payload): string
    {
        $configured = Config::get('EVOLUTION_INSTANCE');
        if ($configured && (string) ($payload['instance'] ?? '') !== $configured) {
            return 'ignored';
        }
        switch (EvolutionParser::eventName($payload)) {
            case 'messages.upsert':
            case 'send.message':
                foreach (EvolutionParser::messages($payload) as $m) {
                    $this->handleMessage($m);
                }
                foreach (EvolutionParser::groupMessages($payload) as $g) {
                    \Chat\Services\Ai\OutageService::onGroupMessage($g);
                }
                return 'processed';
            case 'messages.update':
                foreach (EvolutionParser::statusUpdates($payload) as $u) {
                    $this->applyStatus($u['wa_id'], $u['status']);
                }
                return 'processed';
            case 'connection.update':
                if ($state = EvolutionParser::connectionState($payload)) {
                    $this->setState('wa_connection', $state);
                }
                return 'processed';
            default:
                return 'ignored';
        }
    }

    private function handleMessage(array $m): void
    {
        if ($m['skip'] !== null || $m['phone'] === null) {
            Log::error('webhook', 'Mensaje omitido: no se pudo obtener un telefono valido (' . ($m['skip'] ?? 'sin telefono') . ')', ['jid' => $m['jid']]);
            return;
        }

        $existing = Db::one('SELECT id, direction, type, media_path FROM messages WHERE wa_message_id = ?', [$m['wa_id']]);
        if ($existing) {
            // Ya estaba: solo reintentar la descarga si falto el archivo.
            if ($existing['direction'] === 'in' && $m['has_media'] && !$existing['media_path']) {
                $this->downloadMedia((int) $existing['id'], $m['wa_id'], $m['type'], $m['mimetype'], $m['file_name'], $m['raw'] ?? null);
            }
            return;
        }

        $contact = $this->upsertContact($m['phone'], $m['jid'], $m['from_me'] ? null : $m['push_name']);
        $conv = $this->ensureConversation((int) $contact['id']);
        $inbound = !$m['from_me'];
        $sentAt = gmdate('Y-m-d H:i:s', $m['ts']);

        $quotedLocal = null;
        if ($m['quoted_wa_id']) {
            $quotedLocal = Db::val('SELECT id FROM messages WHERE wa_message_id = ?', [$m['quoted_wa_id']]);
        }

        try {
            $msgId = Db::insert(
                'INSERT INTO messages (conversation_id, direction, type, body, wa_message_id, quoted_message_id, quoted_wa_id, quoted_preview, media_mime, media_name, status, sent_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
                [
                    $conv['id'], $inbound ? 'in' : 'out', $m['type'], $m['body'], $m['wa_id'],
                    $quotedLocal ?: null, $m['quoted_wa_id'], $m['quoted_preview'],
                    $m['mimetype'], $m['file_name'] ? mb_substr($m['file_name'], 0, 255) : null,
                    $inbound ? 'delivered' : 'sent', $sentAt,
                ]
            );
        } catch (\PDOException $e) {
            if (Db::isDuplicate($e)) {
                return; // otro proceso ya lo inserto
            }
            throw $e;
        }

        $this->touchConversation($conv, $m['type'], $m['body'], $inbound ? 'in' : 'out', $sentAt, $inbound);
        Episodes::track((int) $conv['id'], $inbound ? 'in' : 'op', $sentAt);

        if ($inbound && $m['type'] === 'text' && !AiSettings::active()) {
            // Con GR_AUTO_LINK=1: si el cliente escribe su DNI/CUIT y la conversacion no tiene cliente, se asocia sola.
            // (Con la IA encendida la asociacion la hace la IA, verificando que sea el titular.)
            (new CustomerService())->onInboundText((int) $conv['id'], $m['body']);
        }
        if ($inbound) {
            AiService::onInbound((int) $conv['id'], $conv['status'] === 'resolved', (string) $contact['phone']);
        }

        if ($m['has_media']) {
            $this->downloadMedia($msgId, $m['wa_id'], $m['type'], $m['mimetype'], $m['file_name'], $m['raw'] ?? null);
        }
    }

    private function downloadMedia(int $msgId, string $waId, string $type, ?string $mime, ?string $name, ?array $raw = null): void
    {
        $f = $this->wa()->getMediaBase64($waId, $raw);
        $bin = base64_decode($f['base64'], true);
        if ($bin === false || $bin === '') {
            throw new \RuntimeException('Archivo recibido invalido (base64).');
        }
        $mime = $f['mimetype'] ?? $mime;
        $ext = MediaStore::extensionForMime($mime, $f['fileName'] ?? $name);
        $path = MediaStore::saveBinary($bin, $ext);
        Db::exec(
            'UPDATE messages SET media_path = ?, media_mime = ?, media_size = ?, media_name = COALESCE(media_name, ?) WHERE id = ?',
            [$path, $mime ? substr($mime, 0, 120) : null, strlen($bin), $f['fileName'] ?? $name, $msgId]
        );
    }

    private function applyStatus(string $waId, string $status): void
    {
        $rank = self::STATUS_RANK[$status] ?? null;
        if ($rank === null) {
            return;
        }
        if ($status === 'failed') {
            Db::exec("UPDATE messages SET status = 'failed', error = 'WhatsApp informo un error de entrega' WHERE wa_message_id = ? AND direction = 'out' AND status <> 'read'", [$waId]);
            return;
        }
        $lower = array_keys(array_filter(self::STATUS_RANK, static fn ($r) => $r < $rank));
        $in = implode(',', array_fill(0, count($lower), '?'));
        Db::exec("UPDATE messages SET status = ? WHERE wa_message_id = ? AND direction = 'out' AND status IN ($in)", array_merge([$status, $waId], $lower));
    }

    private function upsertContact(string $phone, string $jid, ?string $pushName): array
    {
        $c = Db::one('SELECT * FROM contacts WHERE phone = ?', [$phone]);
        if (!$c) {
            // Mismo abonado con otro formato (549... vs 54...): se une solo si hay UNA coincidencia exacta de los ultimos 10 digitos.
            $cands = Db::all('SELECT * FROM contacts WHERE phone_key = ?', [Phone::key($phone)]);
            if (count($cands) === 1) {
                $c = $cands[0];
            }
        }
        if (!$c) {
            try {
                $id = Db::insert(
                    'INSERT INTO contacts (phone, phone_key, wa_jid, push_name) VALUES (?,?,?,?)',
                    [$phone, Phone::key($phone), $jid, $pushName ?: null]
                );
                return Db::one('SELECT * FROM contacts WHERE id = ?', [$id]);
            } catch (\PDOException $e) {
                if (!Db::isDuplicate($e)) {
                    throw $e;
                }
                return Db::one('SELECT * FROM contacts WHERE phone = ?', [$phone]);
            }
        }
        if ($pushName && $pushName !== $c['push_name']) {
            Db::exec('UPDATE contacts SET push_name = ? WHERE id = ?', [mb_substr($pushName, 0, 150), $c['id']]);
        }
        if ($c['wa_jid'] !== $jid) {
            Db::exec('UPDATE contacts SET wa_jid = ? WHERE id = ?', [$jid, $c['id']]);
        }
        return $c;
    }

    private function ensureConversation(int $contactId): array
    {
        $conv = Db::one('SELECT * FROM conversations WHERE contact_id = ?', [$contactId]);
        if ($conv) {
            return $conv;
        }
        try {
            Db::exec('INSERT INTO conversations (contact_id) VALUES (?)', [$contactId]);
        } catch (\PDOException $e) {
            if (!Db::isDuplicate($e)) {
                throw $e;
            }
        }
        return Db::one('SELECT * FROM conversations WHERE contact_id = ?', [$contactId]);
    }

    private function preview(string $type, ?string $body): string
    {
        $text = trim((string) $body);
        if ($type === 'text' || $type === 'other') {
            return mb_substr($text, 0, 200);
        }
        $label = (self::MEDIA_ICON[$type] ?? '') . (self::MEDIA_LABEL[$type] ?? '');
        return mb_substr($text !== '' ? $label . ': ' . $text : $label, 0, 200);
    }

    private function touchConversation(array $conv, string $type, ?string $body, string $dir, string $sentAt, bool $unread): void
    {
        $newest = $sentAt >= $conv['last_message_at'];
        $sets = [];
        $p = [];
        if ($newest) {
            $sets[] = 'last_message_preview = ?, last_direction = ?, last_message_at = ?';
            array_push($p, $this->preview($type, $body), $dir, $sentAt);
        }
        if ($unread) {
            // resolved_at antes que status: MySQL evalua las asignaciones de izquierda a derecha.
            $sets[] = "unread_count = unread_count + 1, resolved_at = IF(status = 'resolved', NULL, resolved_at), status = IF(status = 'resolved', 'open', status)";
        } else {
            $sets[] = 'first_response_at = COALESCE(first_response_at, UTC_TIMESTAMP())';
        }
        $p[] = $conv['id'];
        Db::exec('UPDATE conversations SET ' . implode(', ', $sets) . ' WHERE id = ?', $p);
    }

    private function setState(string $k, string $v): void
    {
        Db::exec('INSERT INTO app_state (k, v) VALUES (?,?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, substr($v, 0, 500)]);
    }

    // ------------------------------------------------------------------ envio

    /**
     * Envia un mensaje (texto o archivo) a WhatsApp.
     * @param array{tmp_name:string,name:string,size:int,error:int}|null $file
     */
    public function sendMessage(array $op, int $convId, string $text, ?array $file, ?int $replyTo, bool $force = false): array
    {
        $conv = $this->conversationOrFail($convId);
        $this->guardAssignment($op, $conv, $force);

        $text = trim($text);
        if ($file === null && $text === '') {
            throw new ApiException('El mensaje esta vacio.');
        }
        if (mb_strlen($text) > 4000) {
            throw new ApiException('El mensaje supera los 4000 caracteres.');
        }

        $type = 'text';
        $media = ['path' => null, 'mime' => null, 'name' => null, 'size' => null];
        if ($file !== null) {
            $info = MediaStore::saveUpload($file);
            $type = $info['type'];
            $media = ['path' => $info['path'], 'mime' => $info['mime'], 'name' => $info['name'], 'size' => $info['size']];
            if ($type === 'audio') {
                $text = ''; // WhatsApp no admite texto junto a una nota de voz/audio
            }
        }

        $quoted = null;
        $quotedLocal = null;
        $quotedPreview = null;
        if ($replyTo) {
            $q = Db::one('SELECT id, wa_message_id, body, type FROM messages WHERE id = ? AND conversation_id = ?', [$replyTo, $convId]);
            if ($q) {
                $quotedLocal = (int) $q['id'];
                $quotedPreview = mb_substr($q['body'] !== null && $q['body'] !== '' ? $q['body'] : $this->preview($q['type'], null), 0, 200);
                if ($type === 'text' && $q['wa_message_id'] && $q['body'] !== null && $q['body'] !== '') {
                    $quoted = ['key' => ['id' => $q['wa_message_id']], 'message' => ['conversation' => $q['body']]];
                }
            }
        }

        $msgId = Db::insert(
            "INSERT INTO messages (conversation_id, direction, type, body, quoted_message_id, quoted_wa_id, quoted_preview, media_path, media_mime, media_name, media_size, status, operator_id)
             VALUES (?,?,?,?,?,?,?,?,?,?,?, 'pending', ?)",
            [$convId, 'out', $type, $text !== '' ? $text : null, $quotedLocal, $quoted['key']['id'] ?? null, $quotedPreview, $media['path'], $media['mime'], $media['name'], $media['size'], $op['id']]
        );

        $contact = Db::one('SELECT * FROM contacts WHERE id = ?', [$conv['contact_id']]);
        $this->deliver($msgId, $contact['phone'], $quoted);

        // La conversacion pasa a "abierta", se asigna a quien responde si estaba libre, y se limpia lo no leido.
        // Si la estaba atendiendo la IA, queda en pausa: ahora la atiende una persona.
        $now = gmdate('Y-m-d H:i:s');
        $aiWasOn = !(int) ($conv['ai_paused'] ?? 1) && $conv['assigned_to'] === null && AiSettings::active();
        Db::exec(
            "UPDATE conversations SET last_message_preview = ?, last_direction = 'out', last_message_at = ?, unread_count = 0,
                    first_response_at = COALESCE(first_response_at, UTC_TIMESTAMP()),
                    assigned_to = COALESCE(assigned_to, ?), resolved_at = NULL, status = 'open', ai_paused = 1, ai_pending_at = NULL
             WHERE id = ?",
            [$this->preview($type, $text), $now, $op['id'], $convId]
        );
        if ($aiWasOn) {
            $this->systemNote($convId, (int) $op['id'], 'La IA quedo en pausa: respondio ' . $op['name']);
        }
        Episodes::track($convId, 'op', $now);
        Log::audit((int) $op['id'], 'send_message', 'conversation', $convId, $type);
        return $this->messageDto($msgId);
    }

    /** Envia un texto de la IA (sin operador). Si la IA derivo, la conversacion queda como no leida para el equipo. */
    public function sendAiText(int $convId, string $text, int $typingMs = 0): array
    {
        $conv = $this->conversationOrFail($convId);
        $text = mb_substr(trim($text), 0, 4000);
        $msgId = Db::insert("INSERT INTO messages (conversation_id, direction, type, body, status, is_ai) VALUES (?, 'out', 'text', ?, 'pending', 1)", [$convId, $text]);
        $contact = Db::one('SELECT phone FROM contacts WHERE id = ?', [$conv['contact_id']]);
        $this->deliver($msgId, (string) $contact['phone'], null, $typingMs);
        Episodes::track($convId, 'ai');
        Db::exec(
            "UPDATE conversations SET last_message_preview = ?, last_direction = 'out', last_message_at = ?,
                    unread_count = IF(ai_paused = 1, GREATEST(unread_count, 1), 0) WHERE id = ?",
            [$this->preview('text', $text), gmdate('Y-m-d H:i:s'), $convId]
        );
        return $this->messageDto($msgId);
    }

    public function retryMessage(array $op, int $msgId): array
    {
        $m = Db::one("SELECT m.*, c.contact_id FROM messages m JOIN conversations c ON c.id = m.conversation_id WHERE m.id = ? AND m.direction = 'out'", [$msgId]);
        if (!$m || $m['status'] !== 'failed') {
            throw new ApiException('Solo se pueden reintentar mensajes fallidos.', 409);
        }
        $this->guardAssignment($op, $this->conversationOrFail((int) $m['conversation_id']), false);
        $contact = Db::one('SELECT phone FROM contacts WHERE id = ?', [$m['contact_id']]);
        Db::exec("UPDATE messages SET status = 'pending', error = NULL WHERE id = ?", [$msgId]);
        $this->deliver($msgId, $contact['phone'], null);
        Log::audit((int) $op['id'], 'retry_message', 'message', $msgId);
        return $this->messageDto($msgId);
    }

    /** Envia por Evolution y actualiza el estado. NO reintenta solo: un timeout podria duplicar el mensaje. */
    private function deliver(int $msgId, string $phone, ?array $quoted, int $typingMs = 0): void
    {
        $m = Db::one('SELECT * FROM messages WHERE id = ?', [$msgId]);
        try {
            if ($m['type'] === 'text') {
                $resp = $this->wa()->sendText($phone, (string) $m['body'], $quoted, $typingMs);
            } else {
                $b64 = base64_encode(MediaStore::read((string) $m['media_path']));
                $resp = $m['type'] === 'audio'
                    ? $this->wa()->sendAudio($phone, $b64)
                    : $this->wa()->sendMedia($phone, $m['type'], (string) $m['media_mime'], $b64, (string) ($m['media_name'] ?: 'archivo'), $m['body']);
            }
            $waId = $resp['key']['id'] ?? null;
            $this->markSent($msgId, is_string($waId) ? $waId : null);
        } catch (\Throwable $e) {
            Db::exec("UPDATE messages SET status = 'failed', error = ? WHERE id = ?", [mb_substr($e->getMessage(), 0, 490), $msgId]);
            Log::error('send', $e->getMessage(), ['message_id' => $msgId]);
            WhatsAppGuard::onSendError($e->getMessage());
        }
    }

    /**
     * Reenvio automatico de un mensaje que fallo por una caida de la conexion (lo usa WhatsAppGuard).
     * Sin operador: no cambia la asignacion ni pausa la IA. Devuelve true si salio.
     */
    public function resendFailed(int $msgId): bool
    {
        $m = Db::one("SELECT m.id, c.contact_id FROM messages m JOIN conversations c ON c.id = m.conversation_id WHERE m.id = ? AND m.direction = 'out' AND m.status = 'failed'", [$msgId]);
        if (!$m) {
            return false;
        }
        // Se toma el mensaje (si otro proceso o un operador ya lo reintento, no se duplica).
        if (Db::exec("UPDATE messages SET status = 'pending', error = NULL WHERE id = ? AND status = 'failed'", [$msgId]) === 0) {
            return false;
        }
        $phone = (string) Db::val('SELECT phone FROM contacts WHERE id = ?', [$m['contact_id']]);
        $this->deliver($msgId, $phone, null);
        return Db::val('SELECT status FROM messages WHERE id = ?', [$msgId]) !== 'failed';
    }

    private function markSent(int $msgId, ?string $waId): void
    {
        if ($waId === null) {
            Db::exec("UPDATE messages SET status = 'sent' WHERE id = ? AND status = 'pending'", [$msgId]);
            return;
        }
        try {
            Db::exec("UPDATE messages SET status = 'sent', wa_message_id = ? WHERE id = ?", [$waId, $msgId]);
        } catch (\PDOException $e) {
            if (!Db::isDuplicate($e)) {
                throw $e;
            }
            // El webhook llego ANTES que la respuesta HTTP y creo una fila duplicada: la absorbemos conservando el mejor estado.
            $dup = Db::one('SELECT id, status FROM messages WHERE wa_message_id = ?', [$waId]);
            if ($dup && (int) $dup['id'] !== $msgId) {
                Db::exec('DELETE FROM messages WHERE id = ?', [$dup['id']]);
                $best = (self::STATUS_RANK[$dup['status']] ?? 1) > 1 ? $dup['status'] : 'sent';
                Db::exec('UPDATE messages SET status = ?, wa_message_id = ? WHERE id = ?', [$best, $waId, $msgId]);
            }
        }
    }

    // ------------------------------------------------------------------ acciones sobre conversaciones

    public function conversationOrFail(int $id): array
    {
        $c = Db::one('SELECT * FROM conversations WHERE id = ?', [$id]);
        if (!$c) {
            throw new ApiException('Conversacion no encontrada', 404);
        }
        return $c;
    }

    /** Evita que dos operadores respondan a ciegas: si esta asignada a otro, hay que tomarla explicitamente. */
    private function guardAssignment(array $op, array $conv, bool $force): void
    {
        $owner = $conv['assigned_to'] !== null ? (int) $conv['assigned_to'] : null;
        if ($owner === null || $owner === (int) $op['id']) {
            return;
        }
        if (in_array($op['role'], ['admin', 'supervisor'], true) || $force) {
            if ($force && $op['role'] === 'operator') {
                $this->assign($op, (int) $conv['id'], (int) $op['id'], null, true);
            }
            return;
        }
        $name = Db::val('SELECT name FROM operators WHERE id = ?', [$owner]);
        throw new ApiException('Esta conversacion esta siendo atendida por ' . $name . '.', 409, ['code' => 'assigned_other', 'assignee' => $name]);
    }

    public function setStatus(array $op, int $convId, string $status): void
    {
        if (!in_array($status, ['open', 'pending', 'resolved'], true)) {
            throw new ApiException('Estado invalido');
        }
        $this->conversationOrFail($convId);
        Db::exec(
            "UPDATE conversations SET status = ?, resolved_at = IF(? = 'resolved', UTC_TIMESTAMP(), NULL) WHERE id = ?",
            [$status, $status, $convId]
        );
        if ($status === 'resolved') {
            Episodes::resolved($convId, (int) $op['id']);
        }
        $label = ['open' => 'reabrio', 'pending' => 'marco como pendiente', 'resolved' => 'marco como resuelta'][$status];
        $this->systemNote($convId, (int) $op['id'], $op['name'] . ' ' . $label . ' la conversacion');
        Log::audit((int) $op['id'], 'set_status', 'conversation', $convId, $status);
    }

    public function assign(array $op, int $convId, ?int $targetId, ?int $departmentId, bool $quiet = false): void
    {
        $conv = $this->conversationOrFail($convId);
        $owner = $conv['assigned_to'] !== null ? (int) $conv['assigned_to'] : null;
        if ($op['role'] === 'operator' && $owner !== null && $owner !== (int) $op['id'] && !$quiet) {
            throw new ApiException('Solo un supervisor puede reasignar una conversacion de otro operador.', 403);
        }
        $targetName = null;
        if ($targetId !== null) {
            $t = Db::one('SELECT id, name FROM operators WHERE id = ? AND is_active = 1', [$targetId]);
            if (!$t) {
                throw new ApiException('Operador no valido');
            }
            $targetName = $t['name'];
        }
        if ($departmentId !== null && !Db::val('SELECT id FROM departments WHERE id = ?', [$departmentId])) {
            throw new ApiException('Departamento no valido');
        }
        Db::exec(
            'UPDATE conversations SET assigned_to = ?, department_id = ?, ai_paused = IF(? IS NULL, ai_paused, 1), ai_pending_at = IF(? IS NULL, ai_pending_at, NULL) WHERE id = ?',
            [$targetId, $departmentId ?? $conv['department_id'], $targetId, $targetId, $convId]
        );

        if ($targetId === null) {
            $txt = $op['name'] . ' dejo la conversacion sin asignar';
        } elseif ($targetId === (int) $op['id']) {
            $txt = $op['name'] . ' tomo la conversacion';
        } else {
            $txt = $op['name'] . ' transfirio la conversacion a ' . $targetName;
        }
        if ($owner !== $targetId) {
            $this->systemNote($convId, (int) $op['id'], $txt);
        }
        Log::audit((int) $op['id'], 'assign', 'conversation', $convId, 'to=' . ($targetId ?? 'null'));
    }

    /** Marca en WhatsApp como leidos los mensajes del cliente que todavia no se respondieron (modo humano de la IA). */
    public function markWhatsAppRead(int $convId): void
    {
        try {
            $phone = (string) Db::val('SELECT ct.phone FROM conversations c JOIN contacts ct ON ct.id = c.contact_id WHERE c.id = ?', [$convId]);
            $lastOut = (int) Db::val("SELECT COALESCE(MAX(id), 0) FROM messages WHERE conversation_id = ? AND direction = 'out'", [$convId]);
            $ids = array_column(Db::all("SELECT wa_message_id FROM messages WHERE conversation_id = ? AND direction = 'in' AND id > ? AND wa_message_id IS NOT NULL ORDER BY id DESC LIMIT 10", [$convId, $lastOut]), 'wa_message_id');
            if ($phone !== '' && $ids) {
                $this->wa()->markRead($phone, $ids);
            }
        } catch (\Throwable $e) {
            // las tildes azules son cosmeticas: nunca frenan la respuesta
        }
    }

    public function markRead(int $convId): void
    {
        Db::exec('UPDATE conversations SET unread_count = 0 WHERE id = ?', [$convId]);
    }

    public function setViewing(array $op, int $convId, bool $on): void
    {
        if ($on) {
            // Renovar "lo estoy viendo" no cuenta como novedad (updated_at = updated_at): solo avisa a las demas pantallas
            // cuando cambia quien la esta viendo.
            Db::exec('UPDATE conversations SET viewing_at = UTC_TIMESTAMP(), updated_at = updated_at WHERE id = ? AND viewing_by = ?', [$convId, $op['id']])
                || Db::exec('UPDATE conversations SET viewing_by = ?, viewing_at = UTC_TIMESTAMP() WHERE id = ?', [$op['id'], $convId]);
        } else {
            Db::exec('UPDATE conversations SET viewing_by = NULL, viewing_at = NULL WHERE id = ? AND viewing_by = ?', [$convId, $op['id']]);
        }
    }

    /** Las notas internas viven en otra tabla: ningun flujo de envio las toca. */
    public function addNote(array $op, int $convId, string $body): array
    {
        $body = trim($body);
        if ($body === '') {
            throw new ApiException('La nota esta vacia.');
        }
        if (mb_strlen($body) > 5000) {
            throw new ApiException('La nota es demasiado larga.');
        }
        $this->conversationOrFail($convId);
        $id = Db::insert("INSERT INTO internal_notes (conversation_id, operator_id, kind, body) VALUES (?, ?, 'note', ?)", [$convId, $op['id'], $body]);
        Log::audit((int) $op['id'], 'add_note', 'conversation', $convId);
        return $this->noteDto($id);
    }

    private function systemNote(int $convId, ?int $opId, string $text): void
    {
        Db::exec("INSERT INTO internal_notes (conversation_id, operator_id, kind, body) VALUES (?, ?, 'system', ?)", [$convId, $opId, $text]);
    }

    public function updateContact(array $op, int $convId, array $in): void
    {
        $conv = $this->conversationOrFail($convId);
        $name = isset($in['name']) ? trim((string) $in['name']) : null;
        // Con Gestion Real configurado, el nro. de cliente solo se cambia asociando por documento (no a mano).
        $ref = isset($in['customer_ref']) && !(new CustomerService())->available() ? trim((string) $in['customer_ref']) : null;
        $notes = isset($in['notes']) ? trim((string) $in['notes']) : null;
        Db::exec(
            'UPDATE contacts SET name = COALESCE(?, name), customer_ref = COALESCE(?, customer_ref), notes = COALESCE(?, notes) WHERE id = ?',
            [$name === null ? null : mb_substr($name, 0, 150), $ref === null ? null : mb_substr($ref, 0, 64), $notes === null ? null : mb_substr($notes, 0, 5000), $conv['contact_id']]
        );
        Log::audit((int) $op['id'], 'update_contact', 'conversation', $convId);
    }

    /** @param int[] $tagIds */
    public function setTags(array $op, int $convId, array $tagIds): void
    {
        $this->conversationOrFail($convId);
        $tagIds = array_values(array_unique(array_map('intval', $tagIds)));
        Db::pdo()->beginTransaction();
        try {
            Db::exec('DELETE FROM conversation_tags WHERE conversation_id = ?', [$convId]);
            foreach ($tagIds as $t) {
                Db::exec('INSERT IGNORE INTO conversation_tags (conversation_id, tag_id) SELECT ?, id FROM tags WHERE id = ?', [$convId, $t]);
            }
            Db::exec('UPDATE conversations SET updated_at = UTC_TIMESTAMP() WHERE id = ?', [$convId]); // avisa a las demas pantallas
            Db::pdo()->commit();
        } catch (\Throwable $e) {
            Db::pdo()->rollBack();
            throw $e;
        }
        Log::audit((int) $op['id'], 'set_tags', 'conversation', $convId, implode(',', $tagIds));
    }

    // ------------------------------------------------------------------ lecturas

    /**
     * "Hay novedades?" para la pantalla de los operadores: UNA consulta liviana (usa indices, lee pocas filas).
     * La pantalla recarga la lista o la conversacion abierta solo si algo cambio desde $since (hora UTC del servidor
     * que devolvio la consulta anterior). Margen de 2 s por cambios en el mismo segundo.
     */
    public function sync(?string $since, int $convId = 0): array
    {
        $r = Db::one(
            'SELECT UTC_TIMESTAMP() AS now,
                    (SELECT MAX(updated_at) FROM conversations) AS l1,
                    (SELECT MAX(updated_at) FROM contacts) AS l2'
            . ($convId > 0 ? ',
                    (SELECT c.updated_at FROM conversations c WHERE c.id = ?) AS c1,
                    (SELECT ct.updated_at FROM conversations c JOIN contacts ct ON ct.id = c.contact_id WHERE c.id = ?) AS c2,
                    (SELECT MAX(updated_at) FROM messages WHERE conversation_id = ?) AS c3,
                    (SELECT MAX(created_at) FROM internal_notes WHERE conversation_id = ?) AS c4' : ''),
            $convId > 0 ? [$convId, $convId, $convId, $convId] : []
        );
        $cut = $since !== null ? gmdate('Y-m-d H:i:s', (int) strtotime($since . ' UTC') - 2) : null;
        $after = static fn (?string $v) => $cut === null || ($v !== null && $v >= $cut);
        return [
            'now' => $r['now'],
            'list' => $after($r['l1']) || $after($r['l2']),
            'conv' => $convId > 0 && ($after($r['c1']) || $after($r['c2']) || $after($r['c3']) || $after($r['c4'])),
        ];
    }

    private const CONV_SELECT = "SELECT c.*, ct.name AS contact_name, ct.push_name, ct.phone, ct.customer_ref, ct.notes AS contact_notes,
            ct.customer_doc, ct.customer_name, ct.customer_link_source,
            o.name AS assignee_name, d.name AS department_name, vo.name AS viewing_name,
            (c.viewing_by IS NOT NULL AND c.viewing_by <> ? AND c.viewing_at > UTC_TIMESTAMP() - INTERVAL 45 SECOND) AS viewing_other
        FROM conversations c
        JOIN contacts ct ON ct.id = c.contact_id
        LEFT JOIN operators o ON o.id = c.assigned_to
        LEFT JOIN departments d ON d.id = c.department_id
        LEFT JOIN operators vo ON vo.id = c.viewing_by";

    /** @return array{items:list<array>, next:?array, counts:array} */
    public function listConversations(array $op, array $q): array
    {
        $where = [];
        $p = [(int) $op['id']];
        $filter = (string) ($q['filter'] ?? 'all');
        switch ($filter) {
            case 'new': $where[] = "c.first_response_at IS NULL AND c.status <> 'resolved'"; break;
            case 'open': $where[] = "c.status = 'open'"; break;
            case 'pending': $where[] = "c.status = 'pending'"; break;
            case 'resolved': $where[] = "c.status = 'resolved'"; break;
            case 'mine': $where[] = "c.assigned_to = ? AND c.status <> 'resolved'"; $p[] = (int) $op['id']; break;
            case 'unassigned': $where[] = "c.assigned_to IS NULL AND c.status <> 'resolved'"; break;
        }
        if (!empty($q['operator'])) { $where[] = 'c.assigned_to = ?'; $p[] = (int) $q['operator']; }
        if (!empty($q['department'])) { $where[] = 'c.department_id = ?'; $p[] = (int) $q['department']; }
        if (!empty($q['tag'])) { $where[] = 'EXISTS (SELECT 1 FROM conversation_tags x WHERE x.conversation_id = c.id AND x.tag_id = ?)'; $p[] = (int) $q['tag']; }
        $term = trim((string) ($q['q'] ?? ''));
        if ($term !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
            $digits = Phone::digits($term);
            $or = 'ct.name LIKE ? OR ct.push_name LIKE ? OR ct.customer_ref LIKE ? OR ct.customer_name LIKE ? OR ct.customer_doc LIKE ?';
            array_push($p, $like, $like, $like, $like, $like);
            if (strlen($digits) >= 3) {
                $or .= ' OR ct.phone LIKE ?';
                $p[] = '%' . $digits . '%';
            }
            $where[] = "($or)";
        }
        if (!empty($q['before_at']) && !empty($q['before_id'])) {
            $where[] = '(c.last_message_at < ? OR (c.last_message_at = ? AND c.id < ?))';
            array_push($p, $q['before_at'], $q['before_at'], (int) $q['before_id']);
        }
        $limit = min(60, max(1, (int) ($q['limit'] ?? 30)));
        $sql = self::CONV_SELECT . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY c.last_message_at DESC, c.id DESC LIMIT ' . ($limit + 1);
        $rows = Db::all($sql, $p);

        $next = null;
        if (count($rows) > $limit) {
            array_pop($rows);
            $last = end($rows);
            $next = ['before_at' => $last['last_message_at'], 'before_id' => (int) $last['id']];
        }
        return ['items' => $this->conversationDtos($rows), 'next' => $next, 'counts' => $this->counts($op)];
    }

    public function getConversation(array $op, int $id): array
    {
        $row = Db::one(self::CONV_SELECT . ' WHERE c.id = ?', [(int) $op['id'], $id]);
        if (!$row) {
            throw new ApiException('Conversacion no encontrada', 404);
        }
        $dto = $this->conversationDtos([$row])[0];
        $dto['message_count'] = (int) Db::val('SELECT COUNT(*) FROM messages WHERE conversation_id = ?', [$id]);
        return $dto;
    }

    private function conversationDtos(array $rows): array
    {
        $tagsBy = [];
        if ($rows) {
            $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
            $in = implode(',', array_fill(0, count($ids), '?'));
            foreach (Db::all("SELECT ct.conversation_id, t.id, t.name, t.color FROM conversation_tags ct JOIN tags t ON t.id = ct.tag_id WHERE ct.conversation_id IN ($in) ORDER BY t.name", $ids) as $t) {
                $tagsBy[(int) $t['conversation_id']][] = ['id' => (int) $t['id'], 'name' => $t['name'], 'color' => $t['color']];
            }
        }
        $out = [];
        $aiOn = $rows && AiSettings::active();
        foreach ($rows as $r) {
            $name = $r['contact_name'] ?: ($r['push_name'] ?: Phone::pretty($r['phone']));
            $out[] = [
                'id' => (int) $r['id'],
                'contact_id' => (int) $r['contact_id'],
                'name' => $name,
                'contact_name' => $r['contact_name'],
                'push_name' => $r['push_name'],
                'phone' => $r['phone'],
                'customer_ref' => $r['customer_ref'],
                'customer_doc' => $r['customer_doc'],
                'customer_name' => $r['customer_name'],
                'customer_verified' => $r['customer_link_source'] === 'operator',
                'contact_notes' => $r['contact_notes'],
                'status' => $r['status'],
                'is_new' => $r['first_response_at'] === null && $r['status'] !== 'resolved',
                'assigned_to' => $r['assigned_to'] !== null ? (int) $r['assigned_to'] : null,
                'assignee_name' => $r['assignee_name'],
                'department_id' => $r['department_id'] !== null ? (int) $r['department_id'] : null,
                'department_name' => $r['department_name'],
                'unread' => (int) $r['unread_count'],
                'last_message_at' => Http::iso($r['last_message_at']),
                'last_message_at_raw' => $r['last_message_at'],
                'preview' => $r['last_message_preview'],
                'last_direction' => $r['last_direction'],
                'created_at' => Http::iso($r['created_at']),
                'viewing_other' => $r['viewing_other'] ? $r['viewing_name'] : null,
                'tags' => $tagsBy[(int) $r['id']] ?? [],
                'ai_paused' => (bool) (int) ($r['ai_paused'] ?? 0),
                // La esta atendiendo la IA ahora (encendida, sin pausa y sin operador asignado)
                'ai_active' => $aiOn && !(int) ($r['ai_paused'] ?? 0) && $r['assigned_to'] === null && $r['status'] !== 'resolved',
            ];
        }
        return $out;
    }

    private function counts(array $op): array
    {
        $r = Db::one(
            "SELECT COUNT(*) AS `all`,
                    COALESCE(SUM(first_response_at IS NULL AND status <> 'resolved'), 0) AS new_c,
                    COALESCE(SUM(status = 'open'), 0) AS open_c,
                    COALESCE(SUM(status = 'pending'), 0) AS pending_c,
                    COALESCE(SUM(status = 'resolved'), 0) AS resolved_c,
                    COALESCE(SUM(assigned_to = ? AND status <> 'resolved'), 0) AS mine_c,
                    COALESCE(SUM(assigned_to IS NULL AND status <> 'resolved'), 0) AS unassigned_c,
                    COALESCE(SUM(unread_count), 0) AS unread_total
             FROM conversations",
            [(int) $op['id']]
        );
        return [
            'all' => (int) $r['all'], 'new' => (int) $r['new_c'], 'open' => (int) $r['open_c'], 'pending' => (int) $r['pending_c'],
            'resolved' => (int) $r['resolved_c'], 'mine' => (int) $r['mine_c'], 'unassigned' => (int) $r['unassigned_c'], 'unread_total' => (int) $r['unread_total'],
        ];
    }

    /** Pagina de mensajes: los mas recientes primero en la consulta, devueltos en orden cronologico. */
    public function messages(int $convId, ?int $before, int $limit = 40): array
    {
        $limit = min(100, max(1, $limit));
        $rows = Db::all(
            'SELECT m.*, o.name AS operator_name FROM messages m LEFT JOIN operators o ON o.id = m.operator_id
             WHERE m.conversation_id = ?' . ($before ? ' AND m.id < ?' : '') . ' ORDER BY m.id DESC LIMIT ' . ($limit + 1),
            $before ? [$convId, $before] : [$convId]
        );
        $more = count($rows) > $limit;
        if ($more) {
            array_pop($rows);
        }
        return ['items' => array_map([$this, 'rowToMessage'], array_reverse($rows)), 'has_more' => $more];
    }

    public function notes(int $convId, int $afterId = 0): array
    {
        $rows = Db::all(
            'SELECT n.*, o.name AS operator_name FROM internal_notes n LEFT JOIN operators o ON o.id = n.operator_id WHERE n.conversation_id = ? AND n.id > ? ORDER BY n.id',
            [$convId, $afterId]
        );
        return array_map([$this, 'rowToNote'], $rows);
    }

    /** Novedades para el polling de una conversacion abierta. */
    public function poll(int $convId, int $afterMsgId, string $since, int $afterNoteId): array
    {
        $new = Db::all(
            'SELECT m.*, o.name AS operator_name FROM messages m LEFT JOIN operators o ON o.id = m.operator_id WHERE m.conversation_id = ? AND m.id > ? ORDER BY m.id',
            [$convId, $afterMsgId]
        );
        $updated = Db::all(
            'SELECT m.*, o.name AS operator_name FROM messages m LEFT JOIN operators o ON o.id = m.operator_id WHERE m.conversation_id = ? AND m.id <= ? AND m.updated_at >= ? ORDER BY m.id',
            [$convId, $afterMsgId, $since]
        );
        return [
            'new' => array_map([$this, 'rowToMessage'], $new),
            'updated' => array_map([$this, 'rowToMessage'], $updated),
            'notes' => $this->notes($convId, $afterNoteId),
            'now' => gmdate('Y-m-d H:i:s', time() - 2),
        ];
    }

    private function messageDto(int $id): array
    {
        return $this->rowToMessage(Db::one('SELECT m.*, o.name AS operator_name FROM messages m LEFT JOIN operators o ON o.id = m.operator_id WHERE m.id = ?', [$id]));
    }

    private function noteDto(int $id): array
    {
        return $this->rowToNote(Db::one('SELECT n.*, o.name AS operator_name FROM internal_notes n LEFT JOIN operators o ON o.id = n.operator_id WHERE n.id = ?', [$id]));
    }

    private function rowToMessage(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'direction' => $r['direction'],
            'type' => $r['type'],
            'body' => $r['body'],
            'status' => $r['status'],
            'error' => $r['error'],
            'operator_id' => $r['operator_id'] !== null ? (int) $r['operator_id'] : null,
            'operator_name' => !empty($r['is_ai']) ? 'Asistente IA' : ($r['operator_name'] ?? null),
            'is_ai' => !empty($r['is_ai']),
            'sent_at' => Http::iso($r['sent_at']),
            'quoted_id' => $r['quoted_message_id'] !== null ? (int) $r['quoted_message_id'] : null,
            'quoted_preview' => $r['quoted_preview'],
            'media_url' => $r['media_path'] ? 'api/media/' . (int) $r['id'] : null,
            'media_mime' => $r['media_mime'],
            'media_name' => $r['media_name'],
            'media_size' => $r['media_size'] !== null ? (int) $r['media_size'] : null,
            'media_pending' => in_array($r['type'], ['image', 'video', 'audio', 'document', 'sticker'], true) && !$r['media_path'] && $r['direction'] === 'in',
        ];
    }

    private function rowToNote(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'kind' => $r['kind'],
            'body' => $r['body'],
            'operator_name' => !empty($r['is_ai']) ? 'Asistente IA' : ($r['operator_name'] ?? null),
            'is_ai' => !empty($r['is_ai']),
            'created_at' => Http::iso($r['created_at']),
        ];
    }
}
