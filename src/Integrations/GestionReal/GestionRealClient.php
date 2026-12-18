<?php
declare(strict_types=1);

namespace Chat\Integrations\GestionReal;

use Chat\Core\Config;

/**
 * Cliente HTTP de la API de Gestion Real.
 *
 * Authorization: Basic base64(cuit:md5(cuit+secret+fecha))
 * fecha = YYYY-MM-DD en America/Argentina/Buenos_Aires.
 * POST {GR_URL}  {"action":"...", ...}   Content-Type: application/json
 *
 * contrato, conexiones, recibos, cmpoficiales, ordenesdeservicio y new_os
 * van SIN cuit ni fecha en el cuerpo. El resto los lleva.
 */
final class GestionRealClient
{
    /** @var list<string> */
    private const NO_CUIT = ['contrato', 'conexiones', 'recibos', 'cmpoficiales', 'ordenesdeservicio', 'new_os'];

    public function __construct(
        private string $cuit,
        private string $secret,
        private string $url,
        private int $timeout = 20,
    ) {
    }

    /**
     * Varias empresas (bases de Gestion Real): la 1 usa GR_CUIT, GR_SECRET...; la 2 usa GR2_CUIT, GR2_SECRET...
     * La URL, el timeout y los datos de las ordenes se heredan de la 1 si la otra no los define.
     */
    public static function env(int $base, string $name, ?string $default = null): ?string
    {
        if ($base > 1) {
            $v = Config::get('GR' . $base . '_' . $name);
            if ($v !== null && $v !== '') {
                return (string) $v;
            }
            if (in_array($name, ['CUIT', 'SECRET', 'OS_GRUPO_ID', 'NAME'], true)) {
                return $default;   // propios de cada empresa: no se heredan
            }
        }
        $v = Config::get('GR_' . $name);
        return $v !== null && $v !== '' ? (string) $v : $default;
    }

    public static function isConfigured(int $base = 1): bool
    {
        return (string) self::env($base, 'CUIT', '') !== '' && (string) self::env($base, 'SECRET', '') !== '';
    }

    public static function fromConfig(int $base = 1): self
    {
        if (!self::isConfigured($base)) {
            throw new GestionRealException('Gestion Real no configurado (' . ($base > 1 ? 'GR' . $base . '_' : 'GR_') . 'CUIT y ' . ($base > 1 ? 'GR' . $base . '_' : 'GR_') . 'SECRET en .env).');
        }
        return new self(
            (string) self::env($base, 'CUIT'),
            (string) self::env($base, 'SECRET'),
            (string) self::env($base, 'URL', ''),
            max(3, (int) self::env($base, 'TIMEOUT', '20')),
        );
    }

    /**
     * Llamadas en paralelo a VARIAS empresas (clientes distintos) en una sola espera.
     * @param array<string, array{0: self, 1: string, 2?: array}> $calls
     * @return array<string, array|GestionRealException>
     */
    public static function parallel(array $calls): array
    {
        if (!$calls) {
            return [];
        }
        $mh = curl_multi_init();
        $hs = [];
        foreach ($calls as $key => $spec) {
            $ch = $spec[0]->handle($spec[1], $spec[2] ?? []);
            curl_multi_add_handle($mh, $ch);
            $hs[$key] = [$spec[0], $ch];
        }
        do {
            $st = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running && $st === CURLM_OK);
        $out = [];
        foreach ($hs as $key => [$client, $ch]) {
            $out[$key] = $client->interpret($ch, curl_errno($ch) ? false : curl_multi_getcontent($ch), curl_error($ch));
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $out;
    }

    public static function normalizeDoc(string $doc): string
    {
        return preg_replace('/\D+/', '', $doc) ?? '';
    }

    /** 11 digitos = CUIT (80), el resto se trata como DNI (96). */
    public static function docType(string $doc): int
    {
        return strlen(self::normalizeDoc($doc)) === 11 ? 80 : 96;
    }

    public static function isValidDoc(string $doc): bool
    {
        $n = strlen(self::normalizeDoc($doc));
        return $n === 7 || $n === 8 || $n === 11;
    }

    /** B-0004-00001234 -> B-4-1234. Un cero solo se conserva. */
    public static function invoiceNumber(string $tipo, string $sucursal, string $numero): string
    {
        $trim = static function (string $s): string {
            $t = ltrim($s, '0');
            return $t === '' ? '0' : $t;
        };
        return $tipo . '-' . $trim($sucursal) . '-' . $trim($numero);
    }

    public static function authHeader(string $cuit, string $secret, string $fecha): string
    {
        return 'Basic ' . base64_encode($cuit . ':' . md5($cuit . $secret . $fecha));
    }

    public static function today(string $format = 'Y-m-d'): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('America/Argentina/Buenos_Aires')))->format($format);
    }

    /**
     * Lista de registros. Acepta una lista, un unico objeto o vacio.
     *
     * @return list<array>
     */
    public static function listOf(mixed $v): array
    {
        if (!is_array($v) || $v === []) {
            return [];
        }
        if (array_is_list($v)) {
            return array_values(array_filter($v, 'is_array'));
        }
        return [$v];
    }

    /** Primer cliente, o null si la API responde sin coincidencias. */
    public function cliente(string $doc): ?array
    {
        $doc = self::normalizeDoc($doc);
        $j = $this->call('cliente', [
            'tipo_documento' => self::docType($doc),
            'nro_documento' => $doc,
        ]);
        return self::listOf($j['clientes'] ?? [])[0] ?? null;
    }

    public function contrato(string $id): ?array
    {
        $j = $this->call('contrato', ['contrato_id' => $id]);
        return self::listOf($j['contratos'] ?? [])[0] ?? null;
    }

    /** @return list<array> */
    public function conexionesPorContrato(string $contratoId): array
    {
        $j = $this->call('conexiones', ['contrato_id' => $contratoId]);
        return self::listOf($j['conexiones'] ?? []);
    }

    /** @return list<array> */
    public function conexiones(string $clienteId): array
    {
        $j = $this->call('conexiones', ['cliente_id' => $clienteId]);
        return self::listOf($j['conexiones'] ?? []);
    }

    public function recibos(string $clienteId): array
    {
        $j = $this->call('recibos', ['cliente_id' => $clienteId]);
        return is_array($j['recibos'] ?? null) ? $j['recibos'] : [];
    }

    public function cmpoficiales(string $clienteId): array
    {
        $j = $this->call('cmpoficiales', ['cliente_id' => $clienteId]);
        return is_array($j['cmpoficiales'] ?? null) ? $j['cmpoficiales'] : [];
    }

    public function ordenesDeServicio(string $clienteId): array
    {
        $j = $this->call('ordenesdeservicio', ['cliente_id' => $clienteId]);
        unset($j['error'], $j['descripcion'], $j['status']);
        return $j;
    }

    public function debautoConf(): array
    {
        return $this->call('debauto_conf', []);
    }

    /** Adhesion a debito automatico. Los datos de tarjeta no se persisten. */
    public function debautoAdhesion(array $datos): array
    {
        return $this->call('debauto_adhesion', $datos);
    }

    /**
     * Crea una orden y solo la da por hecha si la API devuelve un id,
     * o si al reconsultar aparece una orden nueva en PEND/CONF.
     *
     * @return array{order_id:string, confirmed_by:string}
     */
    public function createServiceOrder(string $clienteId, string $contratoId, string $grupoId, string $observaciones, string $tipo = 'CO', string $sucursal = '4'): array
    {
        $before = [];
        foreach ($this->ordenesDeServicio($clienteId) as $id => $row) {
            if (is_array($row)) {
                $before[(string) $id] = true;
            }
        }
        $res = $this->call('new_os', [
            'tipo' => $tipo,
            'estado' => 'PEND',
            'fecha' => self::today('d-m-y'),
            'sucursal' => $sucursal,
            'grupo_id' => $grupoId,
            'cliente_id' => $clienteId,
            'contrato_id' => $contratoId,
            'observaciones' => $observaciones,
        ]);
        foreach (['orden_id', 'order_id', 'os_id'] as $k) {
            if (isset($res[$k]) && $res[$k] !== '' && $res[$k] !== null) {
                return ['order_id' => (string) $res[$k], 'confirmed_by' => 'respuesta'];
            }
        }
        foreach ($this->ordenesDeServicio($clienteId) as $id => $row) {
            if (!is_array($row) || isset($before[(string) $id])) {
                continue;
            }
            $estado = strtoupper(trim((string) ($row['estado'] ?? '')));
            if ($estado === 'PEND' || $estado === 'CONF') {
                return ['order_id' => (string) $id, 'confirmed_by' => 'reconsulta'];
            }
        }
        throw new GestionRealException('Gestion Real no confirmo la creacion de la orden de servicio.');
    }

    /**
     * Varias actions en paralelo. Un error no corta al resto: esa clave trae la excepcion.
     *
     * @param array<string, array{0:string, 1:array}> $calls
     * @return array<string, array|GestionRealException>
     */
    public function callMany(array $calls): array
    {
        if (!$calls) {
            return [];
        }
        $mh = curl_multi_init();
        curl_multi_setopt($mh, CURLMOPT_PIPELINING, CURLPIPE_NOTHING);
        curl_multi_setopt($mh, CURLMOPT_MAX_HOST_CONNECTIONS, 16);
        $hs = [];
        foreach ($calls as $key => $spec) {
            $ch = $this->handle($spec[0], $spec[1] ?? []);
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
            $out[$key] = $this->interpret($ch, curl_errno($ch) ? false : curl_multi_getcontent($ch), curl_error($ch));
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $out;
    }

    public function call(string $action, array $params = []): array
    {
        $ch = $this->handle($action, $params);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $res = $this->interpret($ch, $raw === false ? false : $raw, $err);
        curl_close($ch);
        if ($res instanceof GestionRealException) {
            throw $res;
        }
        return $res;
    }

    private function handle(string $action, array $params): \CurlHandle
    {
        $body = ['action' => $action] + $params;
        if (!in_array($action, self::NO_CUIT, true)) {
            $body['cuit'] = $this->cuit;
            $body['fecha'] = self::today();
        }
        $ch = curl_init($this->url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: ' . self::authHeader($this->cuit, $this->secret, self::today()),
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        return $ch;
    }

    private function interpret(\CurlHandle $ch, string|false|null $raw, string $err): array|GestionRealException
    {
        if ($raw === false || $raw === null) {
            return new GestionRealException('No se pudo conectar con Gestion Real: ' . $err);
        }
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $j = json_decode((string) $raw, true);
        if ($code < 200 || $code >= 300) {
            $detail = is_array($j) ? (string) ($j['descripcion'] ?? $j['status'] ?? '') : '';
            return new GestionRealException('HTTP ' . $code . ($detail !== '' ? ': ' . $detail : ''), $code ?: 502);
        }
        if (!is_array($j)) {
            return new GestionRealException('Gestion Real devolvio una respuesta no valida', $code ?: 502);
        }
        if (array_key_exists('error', $j) && (string) $j['error'] !== '0') {
            $detail = (string) ($j['descripcion'] ?? $j['status'] ?? 'Error de Gestion Real');
            return new GestionRealException($detail, $code);
        }
        return $j;
    }
}
