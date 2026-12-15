<?php
declare(strict_types=1);

namespace Chat\Integrations;

use Chat\Core\Config;
use Chat\Core\Db;
use Chat\Integrations\Contracts\CustomerProvider;
use Chat\Integrations\OltCloud\OltCloudClient;
use Chat\Integrations\OltCloud\OltCloudException;

/**
 * OLT Cloud: estado tecnico de la ONU (solo lectura). OLT Cloud no conoce clientes: conoce equipos por serie (SN) o alias.
 * El vinculo cliente -> equipo lo da Gestion Real (conexiones de cada contrato). Se busca primero por SN y, solo si la
 * conexion no tiene SN, por alias (nombre). El estado se guarda OLT_CACHE_TTL segundos (60 por defecto): tiene que ser actual.
 */
final class OLTCloudAdapter implements CustomerProvider
{
    public function __construct(private ?OltCloudClient $client = null)
    {
    }

    public function key(): string { return 'olt_cloud'; }
    public function label(): string { return 'OLT Cloud'; }
    public function isAvailable(): bool { return $this->client !== null || OltCloudClient::isConfigured(); }
    public function findByPhone(string $phoneDigits): array { return []; }
    public function cards(string $customerRef): array { return []; }

    public function client(): OltCloudClient
    {
        return $this->client ??= OltCloudClient::fromConfig();
    }

    /**
     * Estado de varias ONU en paralelo. $targets = [clave => ['sn' => ..] | ['alias' => ..]].
     * @return array<string, array> clave => {found:true, ...datos} | {found:false} | {error:string}
     */
    public function status(array $targets, bool $refresh = false): array
    {
        $ttl = max(0, (int) Config::get('OLT_CACHE_TTL', '60'));
        $out = [];
        $need = [];
        foreach ($targets as $k => $t) {
            $t['aliases'] = self::cleanList($t['aliases'] ?? (isset($t['alias']) ? [$t['alias']] : []));
            $ck = 'olt:onu:' . md5(json_encode([strtoupper(trim((string) ($t['sn'] ?? ''))), array_map('mb_strtolower', $t['aliases'])]));
            if (!$refresh && $ttl > 0) {
                $row = Db::one('SELECT payload FROM gr_cache WHERE cache_key = ? AND fetched_at > UTC_TIMESTAMP() - INTERVAL ? SECOND', [$ck, $ttl]);
                if ($row && ($v = json_decode((string) $row['payload'], true)) !== null) {
                    $out[$k] = $v;
                    continue;
                }
            }
            $need[$k] = $t + ['_ck' => $ck];
        }
        if (!$need) {
            return $out;
        }
        $found = [];      // clave => [resultado, por, alias usado]
        $tried = [];      // clave => nombres probados
        $ambiguous = [];  // clave => nombre que coincidio con varios equipos
        $errors = [];
        try {
            // a) Por serie (dato exacto): primer resultado.
            $bySn = array_filter($need, static fn ($t) => !empty($t['sn']));
            foreach ($this->client()->searchMany(array_map(static fn ($t) => ['sn' => $t['sn']], $bySn)) as $k => $r) {
                if ($r instanceof OltCloudException) { $errors[$k] = $r->getMessage(); continue; }
                if ($r) { $found[$k] = [$r[0], 'sn', null]; }
            }
            // b) Sin serie, o la serie no aparece: cada version del nombre, en orden, en paralelo entre conexiones.
            //    Por nombre SOLO se acepta un resultado unico: si hay varios equipos con ese nombre no se elige ninguno.
            $max = max(array_map(static fn ($t) => count($t['aliases']), $need));
            for ($i = 0; $i < $max; $i++) {
                $round = [];
                foreach ($need as $k => $t) {
                    if (!isset($found[$k]) && !isset($errors[$k]) && isset($t['aliases'][$i])) {
                        $round[$k] = ['alias' => $t['aliases'][$i]];
                        $tried[$k][] = $t['aliases'][$i];
                    }
                }
                if (!$round) { break; }
                foreach ($this->client()->searchMany($round) as $k => $r) {
                    if ($r instanceof OltCloudException) { $errors[$k] = $r->getMessage(); continue; }
                    if (count($r) === 1) { $found[$k] = [$r[0], 'alias', $round[$k]['alias']]; }
                    elseif (count($r) > 1) { $ambiguous[$k] ??= $round[$k]['alias']; }
                }
            }
            // c) Detalle de cada equipo encontrado (GET /equipment/{id}): ahi estan las lecturas del modulo optico.
            //    El listado puede traer -99.99 (sin lectura) aunque el detalle tenga la medicion real.
            $ids = [];
            foreach ($found as $k => [$row]) {
                if (isset($row['id']) && is_scalar($row['id'])) { $ids[$k] = $row['id']; }
            }
            $details = $ids ? $this->client()->equipmentMany($ids) : [];
        } catch (OltCloudException $e) {          // token/credenciales/caida: todas sin datos, sin romper nada
            foreach ($need as $k => $_) {
                $out[$k] = ['found' => false, 'error' => $e->getMessage()];
            }
            return $out;
        }
        foreach ($need as $k => $t) {
            if (isset($found[$k])) {
                $det = $details[$k] ?? null;   // si el detalle fallo, se usa lo del listado
                $out[$k] = self::normalize($found[$k][0], $found[$k][1], is_array($det) ? $det : null) + ['alias_used' => $found[$k][2]];
            } elseif (isset($errors[$k])) {
                $out[$k] = ['found' => false, 'error' => $errors[$k]];
                continue;   // no se guarda: se reintenta la proxima vez
            } else {
                // Sin resultados NO es un error: "sin datos del equipo" (no indica falla de servicio)
                $out[$k] = ['found' => false, 'searched_sn' => !empty($t['sn']), 'tried' => $tried[$k] ?? [], 'ambiguous' => $ambiguous[$k] ?? null,
                    'searched' => !empty($t['sn']) ? (!empty($tried[$k]) ? 'sn+alias' : 'sn') : 'alias'];
            }
            if ($ttl > 0) {
                Db::exec('INSERT INTO gr_cache (cache_key, payload, fetched_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE payload = VALUES(payload), fetched_at = VALUES(fetched_at)',
                    [$t['_ck'], json_encode($out[$k], JSON_UNESCAPED_UNICODE)]);
            }
        }
        return $out;
    }

    /** Campos que se muestran. status se compara EXACTO: Online = ok; "Sem Energia" / Offline = warn; otro = unknown. Señal en dBm crudos. */
    public static function normalize(array $r, string $by = 'sn', ?array $d = null): array
    {
        $src = $d ?? [];
        $pick = static fn (string ...$keys) => (static function () use ($keys, $src, $r) {
            foreach ($keys as $k) { if (array_key_exists($k, $src) && $src[$k] !== null && $src[$k] !== '') { return $src[$k]; } }
            foreach ($keys as $k) { if (array_key_exists($k, $r) && $r[$k] !== null && $r[$k] !== '') { return $r[$k]; } }
            return null;
        })();
        $status = is_scalar($x = $pick('status')) ? trim((string) $x) : '';
        [$label, $level] = match ($status) {
            'Online' => ['Online', 'ok'],
            'Sem Energia' => ['Sin energia', 'warn'],
            'Offline' => ['Offline', 'warn'],
            '' => ['Sin estado', 'unknown'],
            default => [$status, 'unknown'],
        };
        $v = static fn ($x) => is_scalar($x) && trim((string) $x) !== '' ? trim((string) $x) : null;
        // OLT Cloud usa valores "sin lectura" (ej. -99.99 dBm): una potencia de -50 dBm o menos no es una medicion real.
        $power = static function ($x) use ($v): ?string {
            $s = $v($x);
            return $s === null || !is_numeric($s) || (float) $s <= -50 ? null : $s;
        };
        // Lecturas: primero el detalle; si en el detalle no hay lectura real, la del listado (si es real).
        $read = static function (string $key) use ($src, $r, $power): ?string {
            return $power($src[$key] ?? null) ?? $power($r[$key] ?? null);
        };
        $rx = $read('device_rx');
        $oltRx = $read('olt_rx');
        $tx = $read('device_tx');
        $temp = $v($src['optical_module_temperature'] ?? null) ?? $v($src['temperature'] ?? null) ?? $v($r['temperature'] ?? null);
        if ($rx === null && $oltRx === null) {
            // Sin ninguna lectura de recepcion, TX 0 y temperatura 0 tambien son "sin dato".
            if ($tx !== null && (float) $tx === 0.0) { $tx = null; }
            if ($temp !== null && is_numeric($temp) && (float) $temp === 0.0) { $temp = null; }
        }
        $num = static fn ($x) => $v($x) !== null && is_numeric($v($x)) ? $v($x) : null;
        $alarm = $v($src['optical_module_last_alarm'] ?? null);
        $inter = $src['optical_module_intermittency'] ?? null;
        return [
            'found' => true,
            'by' => $by,
            'detail' => $d !== null,
            'status' => $status,
            'status_label' => $label,
            'level' => $level,
            'model' => $v($pick('model')),
            'serial' => $v($pick('serial_number', 'sn')),
            'device_rx' => $rx,
            'device_tx' => $tx,
            'olt_rx' => $oltRx,
            'temperature' => $temp,
            'volt' => $num($src['optical_module_volt'] ?? null),
            'current' => $num($src['optical_module_current'] ?? null),
            'distance' => $num($src['optical_module_distance'] ?? null) ?? $num($pick('distance')),
            'last_alarm' => $alarm === 'Sem Energia' ? 'Sin energia' : $alarm,
            'intermittency' => is_bool($inter) ? ($inter ? 'si' : 'no') : $v($inter),
            'last_disconnection' => $v($pick('last_disconnection')),
            'uptime_since' => $v($pick('uptime_since')),
            'olt' => $v($pick('olt')),
            // last_signal_update solo viene en el listado: si hay detalle no se usa (puede ser vieja y confundir)
            'last_signal_update' => $d === null ? $v($r['last_signal_update'] ?? null) : null,
            'signal_age_days' => $d === null ? self::ageDays($v($r['last_signal_update'] ?? null)) : null,
            'no_reading' => $rx === null && $oltRx === null,
            'fiber_fault' => self::fiberFault($status, $rx),
        ];
    }

    /** Dias desde la ultima medicion (null si no se puede leer la fecha). */
    private static function ageDays(?string $d): ?int
    {
        if ($d === null) { return null; }
        try {
            $tz = new \DateTimeZone('America/Argentina/Buenos_Aires');
            $t = new \DateTimeImmutable($d, $tz);
            return max(0, (int) floor(((new \DateTimeImmutable('now', $tz))->getTimestamp() - $t->getTimestamp()) / 86400));
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Falla de fibra confirmada SOLO con datos de la ONU, equipo no apagado (ni "Sem Energia" ni Offline) y ademas
     * estado LOS/loss o RX fuera de -27 a -8 dBm. Sin datos de ONU nunca hay falla confirmada.
     */
    public static function fiberFault(string $status, ?string $rx): ?string
    {
        if (in_array($status, ['Sem Energia', 'Offline', ''], true)) {
            return null;
        }
        if (in_array(mb_strtolower($status), ['los', 'loss'], true)) {
            return 'Estado ' . $status;
        }
        if ($rx !== null && is_numeric($rx) && ((float) $rx < -27 || (float) $rx > -8)) {
            return 'RX ' . $rx . ' dBm fuera de rango (-27 a -8)';
        }
        return null;
    }

    /** Destinos a consultar a partir de las conexiones normalizadas de Gestion Real: SN primero, alias solo si no hay SN. */
    public static function targetsFromProfile(array $profile): array
    {
        $t = [];
        $all = [];
        foreach ($profile['contratos'] ?? [] as $k) {
            if (self::isWiredContract($k)) {
                continue;   // cableado: la ONU es la del edificio, no la del cliente
            }
            array_push($all, ...($k['conexiones'] ?? []));
        }
        array_push($all, ...($profile['conexiones_sin_contrato'] ?? []));
        $clientName = (string) ($profile['cliente']['name'] ?? '');
        foreach ($all as $cx) {
            $aliases = self::aliasCandidates($cx['aliases'] ?? [], $clientName);
            if (!empty($cx['onus'])) {
                foreach ($cx['onus'] as $sn) {
                    $t['sn:' . strtoupper($sn)] = ['sn' => $sn, 'aliases' => $aliases];   // nombres: respaldo si la serie no aparece
                }
            } elseif ($aliases) {
                $t['alias:' . mb_strtolower((string) ($cx['aliases'][0] ?? $aliases[0]))] = ['aliases' => $aliases];
            }
        }
        return $t;
    }

    /**
     * Contrato cableado: al cliente le llega un cable UTP desde la ONU del edificio (en el techo), no tiene fibra ni ONU
     * propia. Se detecta por el nombre del plan o del contrato ("SER1000154 - (Cableado) 100M").
     */
    public static function isWiredContract(array $contrato): bool
    {
        $txt = implode(' ', array_merge((array) ($contrato['plan'] ?? []), [(string) ($contrato['nombre'] ?? '')]));
        return (bool) preg_match('/cablead|\butp\b/iu', $txt);
    }

    /**
     * Versiones del nombre para buscar en OLT Cloud, en orden:
     *  1) el nombre de la conexion tal cual ("Diaz Claudiia Beatriz Etiqueta Nro 3452640")
     *  2) sin agregados como "Etiqueta Nro 123" o "Nro 123" ("Diaz Claudiia Beatriz")
     *  3) el nombre del cliente en Gestion Real sin marcas en mayusculas al final ("Diaz Claudia Beatriz DEBITO" -> "Diaz Claudia Beatriz")
     */
    public static function aliasCandidates(array $connAliases, string $clientName): array
    {
        $c = [];
        foreach ($connAliases as $a) {
            $c[] = $a;
            $c[] = self::stripTags((string) $a);
        }
        if (trim($clientName) !== '') {
            $c[] = self::stripTags($clientName);
        }
        return self::cleanList($c);
    }

    public static function stripTags(string $name): string
    {
        $n = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $n = (string) preg_replace('/\s+(etiqueta|etiq\.?)\b.*$/iu', '', $n);                  // "... Etiqueta Nro 3452640"
        $n = (string) preg_replace('/\s+(nro\.?|n°|nº|#)\s*\d+.*$/iu', '', $n);                // "... Nro 123"
        // Marcas en MAYUSCULAS al final ("DEBITO", "BAJA") solo si el resto del nombre esta en minusculas/mixto:
        // en un nombre todo en mayusculas ("PEREZ JUAN") no se toca nada.
        if (preg_match('/\p{Ll}/u', $n)) {
            $n = (string) preg_replace('/(\s+[\p{Lu}0-9]{3,})+$/u', '', $n);
        }
        return trim($n, " -,.");
    }

    /** Sin vacios, sin muy cortos y sin repetidos (sin distinguir mayusculas). */
    private static function cleanList(array $list): array
    {
        $out = [];
        foreach ($list as $a) {
            $a = trim(preg_replace('/\s+/u', ' ', (string) $a) ?? '');
            if (mb_strlen($a) >= 4 && !isset($out[mb_strtolower($a)])) {
                $out[mb_strtolower($a)] = $a;
            }
        }
        return array_values($out);
    }
}
