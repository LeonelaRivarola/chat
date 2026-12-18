<?php
declare(strict_types=1);

namespace Chat\Integrations;

use Chat\Core\Config;

final class EvolutionException extends \RuntimeException
{
    public function __construct(string $message, public int $httpStatus = 0)
    {
        parent::__construct($message);
    }
}

/**
 * Modulo de integracion con Evolution API v2. Es el UNICO lugar que conoce sus URLs y formatos:
 * si cambia la API, se toca solo este archivo (y EvolutionParser para los webhooks).
 *
 * Endpoints usados (verificados en la documentacion oficial v2 / OpenAPI):
 *   POST /message/sendText/{instance}
 *   POST /message/sendMedia/{instance}
 *   POST /message/sendWhatsAppAudio/{instance}      (ruta confirmada en guias de integracion; validar en tu version)
 *   POST /chat/getBase64FromMediaMessage/{instance}
 *   GET  /instance/connectionState/{instance}
 *   GET  /instance/connect/{instance}[?number=549...]   (QR en base64 y/o codigo de vinculacion)
 *   DELETE /instance/logout/{instance}                  (desvincula el telefono)
 *   POST /instance/restart/{instance}                   (algunas versiones usan PUT: se prueba ambos)
 *   GET  /instance/fetchInstances?instanceName=...      (numero y nombre del perfil conectado)
 * Autenticacion: cabecera "apikey".
 */
final class EvolutionAdapter
{
    public function __construct(
        private string $baseUrl,
        private string $apiKey,
        private string $instance,
        private int $timeout = 30
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public static function fromConfig(): self
    {
        $url = Config::get('EVOLUTION_URL');
        $key = Config::get('EVOLUTION_APIKEY');
        $inst = Config::get('EVOLUTION_INSTANCE');
        if (!$url || !$key || !$inst) {
            throw new EvolutionException('Evolution API no configurada (EVOLUTION_URL, EVOLUTION_APIKEY, EVOLUTION_INSTANCE en .env).');
        }
        return new self($url, $key, $inst, (int) Config::get('EVOLUTION_TIMEOUT', '30'));
    }

    public function instance(): string
    {
        return $this->instance;
    }

    /** @return array{state:string, raw:mixed} state: open|connecting|close|unknown */
    public function connectionState(): array
    {
        $r = $this->request('GET', '/instance/connectionState/' . rawurlencode($this->instance), null, 8);
        $j = $r['json'] ?? [];
        $state = $j['instance']['state'] ?? $j['state'] ?? 'unknown';
        return ['state' => is_string($state) ? $state : 'unknown', 'raw' => $j];
    }

    /**
     * Inicia (o consulta) la vinculacion. Con $number devuelve ademas un codigo de vinculacion de 8 caracteres
     * (alternativa al QR). Si la instancia ya esta conectada devuelve solo el estado.
     * @return array{state:string, qr:?string, code:?string, pairing_code:?string, count:int}
     */
    public function connect(?string $number = null): array
    {
        $path = '/instance/connect/' . rawurlencode($this->instance);
        if ($number !== null && $number !== '') {
            $path .= '?number=' . rawurlencode($number);
        }
        $j = $this->request('GET', $path, null, 25)['json'] ?? [];
        $state = $j['instance']['state'] ?? null;
        $qr = $j['base64'] ?? $j['qrcode']['base64'] ?? null;
        // Solo se acepta una imagen embebida (data URI) para que el navegador nunca reciba otra cosa en <img src>.
        if (!is_string($qr) || !preg_match('#^data:image/(png|jpeg|gif);base64,[A-Za-z0-9+/=]+$#', $qr)) {
            $qr = null;
        }
        $pairing = $j['pairingCode'] ?? $j['qrcode']['pairingCode'] ?? null;
        $code = $j['code'] ?? $j['qrcode']['code'] ?? null;
        return [
            'state' => is_string($state) ? $state : ($qr || $pairing ? 'connecting' : 'unknown'),
            'qr' => $qr,
            'code' => is_string($code) ? $code : null,
            'pairing_code' => is_string($pairing) && $pairing !== '' ? $pairing : null,
            'count' => (int) ($j['count'] ?? $j['qrcode']['count'] ?? 0),
        ];
    }

    /** Desvincula el telefono (cierra la sesion de WhatsApp de la instancia). */
    public function logout(): void
    {
        $this->request('DELETE', '/instance/logout/' . rawurlencode($this->instance), null, 20);
    }

    /** Reinicia la conexion de la instancia sin perder la sesion. */
    public function restart(): void
    {
        $path = '/instance/restart/' . rawurlencode($this->instance);
        try {
            $this->request('POST', $path, null, 20);
        } catch (EvolutionException $e) {
            if (!in_array($e->httpStatus, [404, 405], true)) {
                throw $e;
            }
            $this->request('PUT', $path, null, 20); // versiones que lo declaran como PUT
        }
    }

    /**
     * Datos del perfil conectado. Tolera los dos formatos que devuelven las versiones de Evolution v2.
     * @return array{number:?string, name:?string}
     */
    public function profile(): array
    {
        $j = $this->request('GET', '/instance/fetchInstances?instanceName=' . rawurlencode($this->instance), null, 10)['json'] ?? [];
        $row = isset($j[0]) && is_array($j[0]) ? $j[0] : $j;
        $row = $row['instance'] ?? $row;
        $jid = $row['ownerJid'] ?? $row['owner'] ?? null;
        $name = $row['profileName'] ?? null;
        $digits = is_string($jid) ? preg_replace('/\D+/', '', explode('@', $jid)[0]) : '';
        return [
            'number' => $digits !== '' ? $digits : null,
            'name' => is_string($name) && $name !== '' ? mb_substr($name, 0, 80) : null,
        ];
    }

    /** Grupos en los que esta el numero: [['jid' => ..., 'name' => ...]] */
    public function groups(): array
    {
        $r = $this->request('GET', '/group/fetchAllGroups/' . rawurlencode($this->instance) . '?getParticipants=false', null, 20);
        $list = is_array($r['json']) ? $r['json'] : [];
        $out = [];
        foreach ($list as $g) {
            if (is_array($g) && isset($g['id']) && is_string($g['id']) && str_ends_with($g['id'], '@g.us')) {
                $out[] = ['jid' => $g['id'], 'name' => is_string($g['subject'] ?? null) ? $g['subject'] : null];
            }
        }
        return $out;
    }

    /** $delayMs: Evolution muestra "escribiendo..." ese tiempo antes de enviar (modo humano de la IA). */
    public function sendText(string $number, string $text, ?array $quoted = null, int $delayMs = 0): array
    {
        $body = ['number' => $number, 'text' => $text];
        if ($quoted) {
            $body['quoted'] = $quoted; // {key:{id}, message:{conversation}}
        }
        if ($delayMs > 0) {
            $body['delay'] = min($delayMs, 20000);
        }
        return $this->request('POST', '/message/sendText/' . rawurlencode($this->instance), $body, $delayMs > 0 ? $this->timeout + (int) ceil($delayMs / 1000) : null)['json'] ?? [];
    }

    /** Presencia general de la cuenta: "available" (en linea) o "unavailable". */
    public function setPresence(string $presence): void
    {
        $this->request('POST', '/instance/setPresence/' . rawurlencode($this->instance), ['presence' => $presence], 10);
    }

    /** Marca como leidos (tildes azules) mensajes recibidos. */
    public function markRead(string $number, array $waIds): void
    {
        if (!$waIds) {
            return;
        }
        $jid = $number . '@s.whatsapp.net';
        $this->request('POST', '/chat/markMessageAsRead/' . rawurlencode($this->instance), [
            'readMessages' => array_map(static fn ($id) => ['remoteJid' => $jid, 'fromMe' => false, 'id' => (string) $id], array_values($waIds)),
        ], 10);
    }

    /** $mediatype: image|video|document. $base64: contenido en base64 (sin prefijo data:). */
    public function sendMedia(string $number, string $mediatype, string $mimetype, string $base64, string $fileName, ?string $caption): array
    {
        $body = [
            'number' => $number,
            'mediatype' => $mediatype,
            'mimetype' => $mimetype,
            'media' => $base64,
            'fileName' => $fileName,
            // Issue publico #2459 de Evolution: para imagenes algunas versiones leen "filename" en minuscula.
            'filename' => $fileName,
        ];
        if ($caption !== null && $caption !== '') {
            $body['caption'] = $caption;
        }
        return $this->request('POST', '/message/sendMedia/' . rawurlencode($this->instance), $body, 120)['json'] ?? [];
    }

    public function sendAudio(string $number, string $base64): array
    {
        $body = ['number' => $number, 'audio' => $base64];
        return $this->request('POST', '/message/sendWhatsAppAudio/' . rawurlencode($this->instance), $body, 120)['json'] ?? [];
    }

    /** Descarga el archivo de un mensaje recibido. @return array{base64:string, mimetype:?string, fileName:?string} */
    public function getMediaBase64(string $waMessageId, ?array $raw = null): array
    {
        // Con el mensaje completo (key + message) Evolution no necesita buscarlo en su base de datos:
        // asi funciona aunque Evolution no guarde los mensajes (DATABASE_SAVE_DATA_NEW_MESSAGE=false).
        $msg = ($raw && is_array($raw['message'] ?? null) && $raw['message']) ? $raw : ['key' => ['id' => $waMessageId]];
        $r = $this->request('POST', '/chat/getBase64FromMediaMessage/' . rawurlencode($this->instance), [
            'message' => $msg,
            'convertToMp4' => false,
        ], 120);
        $j = $r['json'] ?? [];
        $b64 = $j['base64'] ?? null;
        if (!is_string($b64) || $b64 === '') {
            throw new EvolutionException('Evolution no devolvio el archivo (base64 vacio).', $r['status']);
        }
        if (str_starts_with($b64, 'data:') && ($p = strpos($b64, ',')) !== false) {
            $b64 = substr($b64, $p + 1);
        }
        return [
            'base64' => $b64,
            'mimetype' => isset($j['mimetype']) && is_string($j['mimetype']) ? $j['mimetype'] : null,
            'fileName' => isset($j['fileName']) && is_string($j['fileName']) ? $j['fileName'] : null,
        ];
    }

    /** @return array{status:int, json:?array, raw:string} */
    private function request(string $method, string $path, ?array $body = null, ?int $timeout = null): array
    {
        $ch = curl_init($this->baseUrl . $path);
        $headers = ['apikey: ' . $this->apiKey, 'Accept: application/json'];
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout ?? $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false,
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new EvolutionException('No se pudo conectar con Evolution API: ' . $err);
        }
        curl_close($ch);

        $json = json_decode((string) $raw, true);
        if ($status < 200 || $status >= 300) {
            $msg = 'Evolution API respondio HTTP ' . $status;
            if (is_array($json)) {
                $detail = $json['response']['message'] ?? $json['message'] ?? $json['error'] ?? null;
                if (is_array($detail)) {
                    $detail = json_encode($detail, JSON_UNESCAPED_UNICODE);
                }
                if (is_string($detail) && $detail !== '') {
                    $msg .= ': ' . $detail;
                }
            }
            throw new EvolutionException(substr($msg, 0, 450), $status);
        }
        return ['status' => $status, 'json' => is_array($json) ? $json : null, 'raw' => (string) $raw];
    }
}
