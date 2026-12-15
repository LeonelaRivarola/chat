<?php
declare(strict_types=1);

namespace Chat\Integrations\OltCloud;

use Chat\Core\Config;
use Chat\Core\Db;

/**
 * Cliente HTTP de OLT Cloud (sistema de red). Solo LECTURA: estado de la ONU. No configura ni reinicia equipos.
 *
 *  POST {OLT_URL}/api/token {username, password} -> {access, refresh}; luego Authorization: Bearer {access}.
 *  El token se guarda (tabla gr_cache, compartida entre servidores) hasta poco antes de su vencimiento (exp del JWT).
 *  401 -> se pide un token nuevo y se reintenta UNA vez. 403 -> error con "detail" (permiso insuficiente).
 */
final class OltCloudClient
{
    public const DEFAULT_URL = 'https://velonet.oltcloud.co';

    public function __construct(
        private string $baseUrl,
        private string $username,
        private string $password,
        private int $timeout = 15
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public static function isConfigured(): bool
    {
        return (bool) Config::get('OLT_USERNAME') && (bool) Config::get('OLT_PASSWORD');
    }

    public static function fromConfig(): self
    {
        if (!self::isConfigured()) {
            throw new OltCloudException('OLT Cloud no configurado (OLT_USERNAME y OLT_PASSWORD en .env).');
        }
        return new self((string) (Config::get('OLT_URL') ?: self::DEFAULT_URL), (string) Config::get('OLT_USERNAME'), (string) Config::get('OLT_PASSWORD'), (int) Config::get('OLT_TIMEOUT', '15'));
    }

    // ------------------------------------------------------------------ endpoints

    /** ONU por numero de serie. null si no existe (o si el SN viene vacio: no se llama a la API). */
    public function onu(string $sn): ?array
    {
        $sn = trim($sn);
        return $sn === '' ? null : $this->first($this->get('/api/v2/ftth/equipment/list?serial_number=' . rawurlencode($sn)));
    }

    /** ONU por alias (solo como respaldo cuando la conexion no tiene SN). */
    public function onuByAlias(string $alias): ?array
    {
        $alias = trim($alias);
        return $alias === '' ? null : $this->first($this->get('/api/v2/ftth/equipment/list?device_alias=' . rawurlencode($alias)));
    }

    /**
     * Detalle de varios equipos en paralelo: GET /api/v2/ftth/equipment/{id} (el id sale del listado).
     * Trae las lecturas del modulo optico (device_rx, olt_rx, optical_module_temperature/volt/current/distance,
     * optical_module_last_alarm, optical_module_intermittency...). Devuelve [clave => array (equipment) | OltCloudException].
     */
    public function equipmentMany(array $ids): array
    {
        $paths = [];
        foreach ($ids as $key => $id) {
            if (is_scalar($id) && (string) $id !== '') {
                $paths[$key] = '/api/v2/ftth/equipment/' . rawurlencode((string) $id);
            }
        }
        $out = [];
        foreach ($this->getMany($paths) as $key => $res) {
            $out[$key] = $res instanceof OltCloudException ? $res : (is_array($res['equipment'] ?? null) ? $res['equipment'] : $res);
        }
        return $out;
    }

    /** Informacion TR-069 (ACS) del equipo. Puede dar 403 si el usuario de la API no tiene permiso. */
    public function acsInfo(string $sn): array
    {
        return $this->get('/api/v2/acs/' . rawurlencode(trim($sn)) . '/info');
    }

    public function health(): array
    {
        return $this->get('/api/health');
    }

    /**
     * Varias ONU en paralelo. $targets = [clave => ['sn' => ..] | ['alias' => ..]].
     * Devuelve [clave => array (results[0]) | null (no existe) | OltCloudException]: una falla no corta a las demas.
     */
    public function onuMany(array $targets): array
    {
        $out = [];
        foreach ($this->searchMany($targets) as $key => $res) {
            $out[$key] = $res instanceof OltCloudException ? $res : ($res[0] ?? null);
        }
        return $out;
    }

    /**
     * Igual que onuMany pero devuelve TODOS los resultados de cada busqueda (lista, vacia si no hay) o la excepcion.
     * Sirve para saber si un alias coincide con mas de un equipo.
     */
    public function searchMany(array $targets): array
    {
        $paths = [];
        foreach ($targets as $key => $t) {
            if (!empty($t['sn']) && trim((string) $t['sn']) !== '') {
                $paths[$key] = '/api/v2/ftth/equipment/list?serial_number=' . rawurlencode(trim((string) $t['sn']));
            } elseif (!empty($t['alias']) && trim((string) $t['alias']) !== '') {
                $paths[$key] = '/api/v2/ftth/equipment/list?device_alias=' . rawurlencode(trim((string) $t['alias']));
            }
        }
        $out = array_fill_keys(array_keys($targets), []);
        foreach ($this->getMany($paths) as $key => $res) {
            $out[$key] = $res instanceof OltCloudException ? $res : array_values(array_filter(is_array($res['results'] ?? null) ? $res['results'] : [], 'is_array'));
        }
        return $out;
    }

    // ------------------------------------------------------------------ transporte

    private function first(array $j): ?array
    {
        $r = $j['results'] ?? [];
        return is_array($r) && isset($r[0]) && is_array($r[0]) ? $r[0] : null;
    }

    public function get(string $path): array
    {
        $r = $this->getMany(['x' => $path])['x'];
        if ($r instanceof OltCloudException) {
            throw $r;
        }
        return $r;
    }

    /** GET en paralelo. Si alguno da 401 (token vencido) se renueva el token y se reintentan esos, una sola vez. */
    private function getMany(array $paths): array
    {
        if (!$paths) {
            return [];
        }
        $out = $this->multi($paths, $this->token());
        $retry = array_filter($out, static fn ($r) => $r instanceof OltCloudException && $r->httpStatus === 401);
        if ($retry) {
            $again = $this->multi(array_intersect_key($paths, $retry), $this->token(true));
            $out = $again + $out;
        }
        return $out;
    }

    private function multi(array $paths, string $token): array
    {
        $mh = curl_multi_init();
        curl_multi_setopt($mh, CURLMOPT_PIPELINING, CURLPIPE_NOTHING);
        curl_multi_setopt($mh, CURLMOPT_MAX_HOST_CONNECTIONS, 16);
        $hs = [];
        foreach ($paths as $key => $path) {
            $ch = curl_init($this->baseUrl . $path);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Bearer ' . $token],
            ]);
            curl_multi_add_handle($mh, $ch);
            $hs[$key] = $ch;
        }
        do {
            $st = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running && $st === CURLM_OK);
        $out = [];
        foreach ($hs as $key => $ch) {
            $out[$key] = $this->parse($ch, curl_errno($ch) ? false : curl_multi_getcontent($ch));
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $out;
    }

    private function parse($ch, string|false|null $raw): array|OltCloudException
    {
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($raw === false || $raw === null) {
            return new OltCloudException('No se pudo conectar con OLT Cloud: ' . curl_error($ch));
        }
        $j = json_decode((string) $raw, true);
        if ($status === 403) {
            return new OltCloudException('OLT Cloud: ' . (is_array($j) && is_scalar($j['detail'] ?? null) ? $j['detail'] : 'permiso insuficiente'), 403);
        }
        if ($status < 200 || $status >= 300) {
            $d = is_array($j) && is_scalar($j['detail'] ?? null) ? (string) $j['detail'] : 'status ' . $status;
            return new OltCloudException('OLT Cloud: ' . $d, $status);
        }
        return is_array($j) ? $j : new OltCloudException('OLT Cloud devolvio una respuesta no valida', $status);
    }

    /** Token de acceso guardado hasta 60 s antes de su vencimiento. */
    public function token(bool $force = false): string
    {
        $key = 'olt:token:' . md5($this->baseUrl . '|' . $this->username);
        if (!$force) {
            $row = Db::one('SELECT payload FROM gr_cache WHERE cache_key = ?', [$key]);
            $t = $row ? json_decode((string) $row['payload'], true) : null;
            if (is_array($t) && !empty($t['access']) && (int) ($t['exp'] ?? 0) > time() + 60) {
                return (string) $t['access'];
            }
        }
        $ch = curl_init($this->baseUrl . '/api/token');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['username' => $this->username, 'password' => $this->password]),
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new OltCloudException('No se pudo conectar con OLT Cloud: ' . $err);
        }
        if ($status < 200 || $status >= 300) {
            throw new OltCloudException('OLT Cloud auth error: ' . $status . ($status === 401 ? ' (revisa OLT_USERNAME / OLT_PASSWORD)' : ''), $status);
        }
        $j = json_decode((string) $raw, true);
        if (!is_array($j) || empty($j['access'])) {
            throw new OltCloudException('OLT Cloud: respuesta de auth sin access token');
        }
        $access = (string) $j['access'];
        $exp = self::jwtExp($access) ?? (time() + 240);
        Db::exec('INSERT INTO gr_cache (cache_key, payload, fetched_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE payload = VALUES(payload), fetched_at = VALUES(fetched_at)',
            [$key, json_encode(['access' => $access, 'exp' => $exp])]);
        return $access;
    }

    /** "exp" del JWT (sin verificar firma: solo para saber cuando renovarlo). */
    private static function jwtExp(string $jwt): ?int
    {
        $p = explode('.', $jwt);
        if (count($p) !== 3) {
            return null;
        }
        $json = json_decode((string) base64_decode(strtr($p[1], '-_', '+/') . str_repeat('=', (4 - strlen($p[1]) % 4) % 4)), true);
        return is_array($json) && is_numeric($json['exp'] ?? null) ? (int) $json['exp'] : null;
    }
}
