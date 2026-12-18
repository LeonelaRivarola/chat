<?php
declare(strict_types=1);

namespace Chat\Integrations;

use Chat\Core\Phone;

/**
 * Interpreta los webhooks de Evolution API v2 y los convierte a un formato propio y estable.
 * Es defensivo a proposito: el payload crudo siempre queda guardado en webhook_events para auditar.
 *
 * Estructura esperada (Baileys): {event, instance, data:{key:{remoteJid,fromMe,id}, pushName, message:{...}, messageTimestamp}}
 * Esto DEBE validarse contra trafico real (ver docs/PRUEBAS.md).
 */
final class EvolutionParser
{
    public static function eventName(array $p): string
    {
        return strtolower(str_replace('_', '.', (string) ($p['event'] ?? '')));
    }

    /** Clave de idempotencia: el mismo mensaje/estado produce siempre la misma clave. */
    public static function eventKey(array $p, string $raw): string
    {
        $event = self::eventName($p);
        $inst = (string) ($p['instance'] ?? '');
        $data = $p['data'] ?? [];

        if ($event === 'messages.upsert' || $event === 'send.message') {
            $ids = [];
            foreach (self::items($data) as $it) {
                $ids[] = (string) ($it['key']['id'] ?? '');
            }
            if ($ids && !in_array('', $ids, true)) {
                // Mismo prefijo para upsert y send.message: Evolution puede emitir ambos para un mismo mensaje.
                return sha1('msg|' . $inst . '|' . implode(',', $ids));
            }
        }
        if ($event === 'messages.update') {
            $parts = [];
            foreach (self::items($data) as $it) {
                $parts[] = self::updateId($it) . ':' . strtoupper((string) ($it['status'] ?? ''));
            }
            if ($parts) {
                return sha1('upd|' . $inst . '|' . implode(',', $parts));
            }
        }
        return sha1($raw);
    }

    /** @return list<array<string,mixed>> */
    public static function items(mixed $data): array
    {
        if (!is_array($data) || $data === []) {
            return [];
        }
        return array_is_list($data) ? array_values(array_filter($data, 'is_array')) : [$data];
    }

    /** @return list<array<string,mixed>> mensajes normalizados (ya sin grupos, estados ni broadcasts) */
    public static function messages(array $p): array
    {
        $out = [];
        foreach (self::items($p['data'] ?? []) as $it) {
            $key = is_array($it['key'] ?? null) ? $it['key'] : [];
            $jid = (string) ($key['remoteJid'] ?? '');
            $waId = (string) ($key['id'] ?? '');
            if ($jid === '' || $waId === '' || str_ends_with($jid, '@g.us') || str_ends_with($jid, '@broadcast') || str_ends_with($jid, '@newsletter')) {
                continue;
            }

            $phone = null;
            $skip = null;
            if (str_ends_with($jid, '@s.whatsapp.net')) {
                $phone = self::phoneFromJid($jid);
            } elseif (str_ends_with($jid, '@lid')) {
                // Identificador oculto: solo se puede usar si Evolution informa el numero real.
                $alt = (string) ($key['remoteJidAlt'] ?? $key['senderPn'] ?? $it['senderPn'] ?? '');
                $phone = str_contains($alt, '@s.whatsapp.net') ? self::phoneFromJid($alt) : null;
                if ($phone === null) {
                    $skip = 'lid';
                }
            } else {
                continue;
            }
            if ($phone !== null && (strlen($phone) < 8 || strlen($phone) > 15)) {
                $phone = null;
                $skip = $skip ?? 'phone';
            }

            $content = self::content(is_array($it['message'] ?? null) ? $it['message'] : []);
            if (!empty($content['ignore'])) {
                continue;   // reacciones, borrados, votos de encuestas, datos internos de WhatsApp: no son mensajes para mostrar
            }
            unset($content['ignore']);
            $ts = $it['messageTimestamp'] ?? 0;
            if (is_array($ts)) { // Long serializado {low, high}
                $ts = $ts['low'] ?? 0;
            }
            $ts = (int) $ts;
            if ($ts <= 0 || $ts > time() + 300) {
                $ts = time();
            }

            $out[] = [
                'wa_id' => $waId,
                'jid' => $jid,
                'phone' => $phone,
                'skip' => $skip,
                'from_me' => (bool) ($key['fromMe'] ?? false),
                'push_name' => isset($it['pushName']) && is_string($it['pushName']) ? trim($it['pushName']) : null,
                'ts' => $ts,
                // Mensaje completo de WhatsApp (solo con archivo): Evolution descarga el archivo con esto, sin buscarlo en su base.
                'raw' => !empty($content['has_media']) ? ['key' => $key, 'message' => $it['message']] : null,
            ] + $content;
        }
        return $out;
    }

    /**
     * Mensajes de GRUPOS (se usan solo para el registro de cortes; nunca se responden).
     * @return list<array<string,mixed>>
     */
    public static function groupMessages(array $p): array
    {
        $out = [];
        foreach (self::items($p['data'] ?? []) as $it) {
            $key = is_array($it['key'] ?? null) ? $it['key'] : [];
            $jid = (string) ($key['remoteJid'] ?? '');
            $waId = (string) ($key['id'] ?? '');
            if ($waId === '' || !str_ends_with($jid, '@g.us')) {
                continue;
            }
            $gc = self::content(is_array($it['message'] ?? null) ? $it['message'] : []);
            if (!empty($gc['ignore'])) {
                continue;
            }
            unset($gc['ignore']);
            $ts = $it['messageTimestamp'] ?? 0;
            if (is_array($ts)) {
                $ts = $ts['low'] ?? 0;
            }
            $ts = (int) $ts;
            if ($ts <= 0 || $ts > time() + 300) {
                $ts = time();
            }
            $out[] = [
                'wa_id' => $waId,
                'group_jid' => $jid,
                'from_me' => (bool) ($key['fromMe'] ?? false),
                'push_name' => isset($it['pushName']) && is_string($it['pushName']) ? trim($it['pushName']) : null,
                'ts' => $ts,
            ] + $gc;
        }
        return $out;
    }

    /** @return list<array{wa_id:string,status:string}> */
    public static function statusUpdates(array $p): array
    {
        $out = [];
        foreach (self::items($p['data'] ?? []) as $it) {
            $id = self::updateId($it);
            $st = self::mapStatus($it['status'] ?? ($it['update']['status'] ?? null));
            if ($id !== '' && $st !== null) {
                $out[] = ['wa_id' => $id, 'status' => $st];
            }
        }
        return $out;
    }

    public static function connectionState(array $p): ?string
    {
        $d = $p['data'] ?? [];
        $s = is_array($d) ? ($d['state'] ?? $d['connection'] ?? null) : null;
        return is_string($s) ? $s : null;
    }

    private static function updateId(array $it): string
    {
        return (string) ($it['keyId'] ?? $it['key']['id'] ?? $it['messageId'] ?? '');
    }

    private static function mapStatus(mixed $s): ?string
    {
        if (is_int($s) || (is_string($s) && ctype_digit($s))) {
            return [0 => 'failed', 1 => 'pending', 2 => 'sent', 3 => 'delivered', 4 => 'read', 5 => 'read'][(int) $s] ?? null;
        }
        return match (strtoupper((string) $s)) {
            'ERROR' => 'failed',
            'PENDING' => 'pending',
            'SERVER_ACK' => 'sent',
            'DELIVERY_ACK' => 'delivered',
            'READ', 'PLAYED' => 'read',
            default => null,
        };
    }

    private static function phoneFromJid(string $jid): ?string
    {
        $user = explode('@', $jid)[0];
        $user = explode(':', $user)[0]; // quita ":device"
        $d = Phone::digits($user);
        return $d !== '' ? $d : null;
    }

    /** @return array{type:string, body:?string, has_media:bool, mimetype:?string, file_name:?string, quoted_wa_id:?string, quoted_preview:?string} */
    private static function content(array $msg): array
    {
        for ($i = 0; $i < 5; $i++) {
            $inner = null;
            foreach (['ephemeralMessage', 'viewOnceMessage', 'viewOnceMessageV2', 'viewOnceMessageV2Extension', 'documentWithCaptionMessage', 'editedMessage'] as $w) {
                if (isset($msg[$w]['message']) && is_array($msg[$w]['message'])) {
                    $inner = $msg[$w]['message'];
                    break;
                }
            }
            if ($inner === null) {
                break;
            }
            $msg = $inner;
        }

        $r = ['type' => 'other', 'body' => null, 'has_media' => false, 'mimetype' => null, 'file_name' => null, 'quoted_wa_id' => null, 'quoted_preview' => null];

        if (isset($msg['conversation']) && is_string($msg['conversation'])) {
            return ['type' => 'text', 'body' => $msg['conversation']] + $r;
        }
        if (isset($msg['extendedTextMessage']) && is_array($msg['extendedTextMessage'])) {
            $n = $msg['extendedTextMessage'];
            return ['type' => 'text', 'body' => (string) ($n['text'] ?? '')] + self::quote($n) + $r;
        }

        $media = ['imageMessage' => 'image', 'videoMessage' => 'video', 'audioMessage' => 'audio', 'documentMessage' => 'document', 'stickerMessage' => 'sticker'];
        foreach ($media as $k => $type) {
            if (isset($msg[$k]) && is_array($msg[$k])) {
                $n = $msg[$k];
                return [
                    'type' => $type,
                    'body' => isset($n['caption']) && is_string($n['caption']) && $n['caption'] !== '' ? $n['caption'] : null,
                    'has_media' => true,
                    'mimetype' => isset($n['mimetype']) && is_string($n['mimetype']) ? $n['mimetype'] : null,
                    'file_name' => isset($n['fileName']) && is_string($n['fileName']) ? $n['fileName'] : null,
                ] + self::quote($n) + $r;
            }
        }

        // Video circular (mensaje de video "redondo")
        if (isset($msg['ptvMessage']) && is_array($msg['ptvMessage'])) {
            $n = $msg['ptvMessage'];
            return ['type' => 'video', 'body' => null, 'has_media' => true, 'mimetype' => is_string($n['mimetype'] ?? null) ? $n['mimetype'] : 'video/mp4', 'file_name' => null] + $r;
        }
        // Ubicacion
        foreach (['locationMessage', 'liveLocationMessage'] as $k) {
            if (isset($msg[$k]) && is_array($msg[$k])) {
                $n = $msg[$k];
                $lat = $n['degreesLatitude'] ?? null;
                $lng = $n['degreesLongitude'] ?? null;
                $where = trim(implode(' - ', array_filter([(string) ($n['name'] ?? ''), (string) ($n['address'] ?? '')])));
                return ['type' => 'text', 'body' => '📍 ' . ($k === 'liveLocationMessage' ? 'Ubicacion en tiempo real' : 'Ubicacion') . ($where !== '' ? ': ' . $where : '')
                    . (is_numeric($lat) && is_numeric($lng) ? "\nhttps://maps.google.com/?q=" . round((float) $lat, 6) . ',' . round((float) $lng, 6) : '')] + self::quote($n) + $r;
            }
        }
        // Contacto(s) compartido(s)
        if (isset($msg['contactMessage']) || isset($msg['contactsArrayMessage'])) {
            $list = isset($msg['contactMessage']) ? [$msg['contactMessage']] : (array) ($msg['contactsArrayMessage']['contacts'] ?? []);
            $lines = [];
            foreach ($list as $c) {
                if (!is_array($c)) { continue; }
                preg_match_all('/^TEL[^:\r\n]*:([^\r\n]+)/mi', (string) ($c['vcard'] ?? ''), $tm);
                $lines[] = trim((string) ($c['displayName'] ?? 'Contacto')) . ($tm[1] ? ': ' . implode(', ', array_map('trim', $tm[1])) : '');
            }
            return ['type' => 'text', 'body' => '👤 Contacto' . (count($lines) > 1 ? 's' : '') . ' compartido' . (count($lines) > 1 ? 's' : '') . ":\n" . implode("\n", $lines)] + $r;
        }
        // Respuestas a botones, listas y plantillas
        foreach (['buttonsResponseMessage' => 'selectedDisplayText', 'templateButtonReplyMessage' => 'selectedDisplayText'] as $k => $f) {
            if (isset($msg[$k][$f]) && is_string($msg[$k][$f])) {
                return ['type' => 'text', 'body' => $msg[$k][$f]] + self::quote($msg[$k]) + $r;
            }
        }
        if (isset($msg['listResponseMessage']) && is_array($msg['listResponseMessage'])) {
            $n = $msg['listResponseMessage'];
            return ['type' => 'text', 'body' => (string) ($n['title'] ?? $n['singleSelectReply']['selectedRowId'] ?? '')] + self::quote($n) + $r;
        }
        if (isset($msg['interactiveResponseMessage']['body']['text'])) {
            return ['type' => 'text', 'body' => (string) $msg['interactiveResponseMessage']['body']['text']] + $r;
        }
        // Encuesta
        foreach (['pollCreationMessage', 'pollCreationMessageV2', 'pollCreationMessageV3'] as $k) {
            if (isset($msg[$k]) && is_array($msg[$k])) {
                $opts = array_filter(array_map(static fn ($o) => is_array($o) ? (string) ($o['optionName'] ?? '') : '', (array) ($msg[$k]['options'] ?? [])));
                return ['type' => 'text', 'body' => '📊 Encuesta: ' . (string) ($msg[$k]['name'] ?? '') . ($opts ? "\n- " . implode("\n- ", $opts) : '')] + $r;
            }
        }
        if (isset($msg['eventMessage']) && is_array($msg['eventMessage'])) {
            return ['type' => 'text', 'body' => '📅 Evento: ' . (string) ($msg['eventMessage']['name'] ?? '')] + $r;
        }
        // Mensaje editado (llega como protocolMessage con el texto nuevo)
        if (isset($msg['protocolMessage']['editedMessage']) && is_array($msg['protocolMessage']['editedMessage'])) {
            $e = self::content($msg['protocolMessage']['editedMessage']);
            if (empty($e['ignore']) && $e['type'] === 'text') {
                $e['body'] = '✏️ (mensaje editado) ' . $e['body'];
                return $e;
            }
        }
        // No son mensajes para mostrar: reacciones, borrados y otros avisos internos, votos de encuestas,
        // y los datos tecnicos que WhatsApp manda solos (messageContextInfo, senderKeyDistributionMessage).
        $ignore = ['reactionMessage', 'encReactionMessage', 'protocolMessage', 'pollUpdateMessage', 'pollUpdateMessageV2', 'keepInChatMessage',
            'pinInChatMessage', 'albumMessage', 'messageContextInfo', 'senderKeyDistributionMessage', 'deviceSentMessage', 'callLogMesssage', 'bcallMessage', 'secretEncryptedMessage'];
        $rest = array_diff(array_keys($msg), $ignore);
        if (!$rest) {
            return ['ignore' => true] + $r;
        }
        $first = (string) reset($rest);
        return ['type' => 'other', 'body' => '[Mensaje no soportado: ' . $first . ']'] + $r;
    }

    private static function quote(array $node): array
    {
        $ctx = is_array($node['contextInfo'] ?? null) ? $node['contextInfo'] : [];
        $id = isset($ctx['stanzaId']) && is_string($ctx['stanzaId']) ? $ctx['stanzaId'] : null;
        $prev = null;
        if (is_array($ctx['quotedMessage'] ?? null)) {
            $q = $ctx['quotedMessage'];
            $prev = $q['conversation'] ?? $q['extendedTextMessage']['text'] ?? $q['imageMessage']['caption'] ?? $q['videoMessage']['caption'] ?? $q['documentMessage']['fileName'] ?? null;
            if ($prev === null) {
                $prev = isset($q['imageMessage']) ? '[Imagen]' : (isset($q['audioMessage']) ? '[Audio]' : (isset($q['videoMessage']) ? '[Video]' : (isset($q['documentMessage']) ? '[Documento]' : null)));
            }
        }
        return ['quoted_wa_id' => $id, 'quoted_preview' => is_string($prev) ? mb_substr($prev, 0, 200) : null];
    }
}
