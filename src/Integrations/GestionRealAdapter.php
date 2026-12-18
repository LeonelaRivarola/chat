<?php
declare(strict_types=1);

namespace Chat\Integrations;

use Chat\Core\Config;
use Chat\Core\Db;
use Chat\Integrations\Contracts\CustomerProvider;
use Chat\Integrations\GestionReal\GestionRealClient;
use Chat\Integrations\GestionReal\GestionRealException;

/**
 * Datos de abonados desde Gestion Real, normalizados para el panel derecho.
 *
 * - La asociacion telefono <-> cliente es por DNI/CUIT (la API no busca por telefono).
 * - Las respuestas se cachean en la base (tabla gr_cache, GR_CACHE_TTL segundos): sirve con varios servidores
 *   y evita consultar la API en cada apertura de conversacion.
 * - De las conexiones nunca se envian al navegador campos de clave/secreto (password, secret, clave...).
 */
final class GestionRealAdapter implements CustomerProvider
{
    private ?GestionRealClient $client;
    private int $base;

    /** $base: empresa (1 = GR_*, 2 = GR2_*). Ver GestionRealMulti para consultar todas juntas. */
    public function __construct(?GestionRealClient $client = null, int $base = 1)
    {
        $this->client = $client;
        $this->base = max(1, $base);
    }

    public function key(): string { return 'gestion_real'; }
    public function label(): string { return 'Gestion Real'; }

    public function base(): int
    {
        return $this->base;
    }

    /** Nombre de la empresa (GR_NAME, GR2_NAME). */
    public function name(): string
    {
        return (string) GestionRealClient::env($this->base, 'NAME', $this->base === 1 ? 'Gestion Real' : 'Gestion Real ' . $this->base);
    }

    public function isAvailable(): bool
    {
        return $this->client !== null || GestionRealClient::isConfigured($this->base);
    }

    public function client(): GestionRealClient
    {
        return $this->client ??= GestionRealClient::fromConfig($this->base);
    }

    /** Cliente sin cache vigente: lo que hay que pedir (para consultar varias empresas en paralelo). */
    public function clienteCallIfNeeded(string $doc, bool $refresh, bool $allowStale = false): ?array
    {
        $doc = GestionRealClient::normalizeDoc($doc);
        $prev = $this->allowStale;
        $this->allowStale = $allowStale && !$refresh;
        $cached = !$refresh && $this->hasCache('cliente:' . $doc);
        $this->allowStale = $prev;
        if (!GestionRealClient::isValidDoc($doc) || $cached) {
            return null;
        }
        return [$this->client(), 'cliente', ['tipo_documento' => GestionRealClient::docType($doc), 'nro_documento' => $doc]];
    }

    /** Guarda la respuesta de una consulta en paralelo (ver clienteCallIfNeeded). */
    public function storeClienteResponse(string $doc, array $res): void
    {
        $this->store('cliente:' . GestionRealClient::normalizeDoc($doc), GestionRealClient::listOf($res['clientes'] ?? [])[0] ?? ['__not_found' => true]);
    }

    /** La API de Gestion Real no busca por telefono: la asociacion se hace por documento (ver findByDocument). */
    public function findByPhone(string $phoneDigits): array
    {
        return [];
    }

    /** Tarjetas genericas (contrato CustomerProvider). El panel usa profile(), mas completo. */
    public function cards(string $customerRef): array
    {
        $p = $this->profile($customerRef);
        $c = $p['cliente'];
        $cards = [[
            'title' => 'Cliente', 'level' => $c['level'],
            'rows' => [['label' => 'Nombre', 'value' => $c['name']], ['label' => 'Estado', 'value' => $c['status_label']], ['label' => 'Domicilio', 'value' => $c['address']]],
        ]];
        $cards[] = [
            'title' => 'Cuenta', 'level' => $p['cuenta']['level'],
            'rows' => [['label' => 'Deuda', 'value' => number_format($p['cuenta']['debt'], 2, ',', '.')], ['label' => 'Facturas', 'value' => (string) $p['cuenta']['invoices_qty']]],
        ];
        return $cards;
    }

    // ------------------------------------------------------------------ consultas

    /** Resumen de un cliente por DNI/CUIT, o null si no existe. */
    public function findByDocument(string $doc, bool $refresh = false, bool $allowStale = false): ?array
    {
        $prev = $this->allowStale;
        $this->allowStale = $allowStale && !$refresh;
        try {
            $raw = $this->rawCliente($doc, $refresh);
        } finally {
            $this->allowStale = $prev;
        }
        return $raw ? $this->normalizeCliente($raw, GestionRealClient::normalizeDoc($doc)) : null;
    }

    /**
     * Ficha completa: cliente + cuenta + contratos (con plan y estado) + conexiones (IP, usuario...).
     * Si falla una parte secundaria (un contrato, las conexiones) se informa en 'warnings' y el resto se muestra igual.
     */
    public function profile(string $doc, bool $refresh = false, bool $allowStale = false): array
    {
        $doc = GestionRealClient::normalizeDoc($doc);
        $this->allowStale = $allowStale && !$refresh;
        $this->servedStale = false;
        $raw = $this->rawCliente($doc, $refresh);
        if (!$raw) {
            throw new GestionRealException('El cliente con documento ' . $doc . ' ya no se encuentra en Gestion Real.', 404);
        }
        $warnings = [];
        $cliente = $this->normalizeCliente($raw, $doc);
        $cuenta = $this->normalizeCuenta(is_array($raw['cuentas'] ?? null) ? $raw['cuentas'] : []);

        // Contratos (detalle con estado y cargos; maximo 8 para no demorar) y sus conexiones:
        // cada contrato pide las suyas con "conexiones" + contrato_id, asi cada conexion queda unida a su contrato y domicilio.
        $contratos = [];
        $total = 0;
        $list = array_slice(GestionRealClient::listOf($raw['contratos'] ?? []), 0, 8);
        // Lo que no esta en cache se pide TODO EN PARALELO (contrato + conexiones de cada contrato): una sola espera.
        $need = [];
        foreach ($list as $ct) {
            $id = (string) ($ct['id'] ?? '');
            if ($id === '') { continue; }
            if ($refresh || !$this->hasCache('contrato:' . $id)) { $need['contrato:' . $id] = ['contrato', ['contrato_id' => $id]]; }
            if ($refresh || !$this->hasCache('conexiones_ct:' . $id)) { $need['conexiones_ct:' . $id] = ['conexiones', ['contrato_id' => $id]]; }
        }
        $pre = [];
        foreach ($this->client()->callMany($need) as $key => $res) {
            if ($res instanceof GestionRealException) {
                $pre[$key] = $res;
                continue;
            }
            $v = str_starts_with($key, 'contrato:')
                ? (GestionRealClient::listOf($res['contratos'] ?? [])[0] ?? null)
                : GestionRealClient::listOf($res['conexiones'] ?? []);
            $this->store($key, $v);
            $pre[$key] = $v;
        }
        $get = function (string $key, callable $fetch) use ($pre, $refresh) {
            if (array_key_exists($key, $pre)) {
                if ($pre[$key] instanceof GestionRealException) { throw $pre[$key]; }
                return $pre[$key];
            }
            return $this->cached($key, $fetch, $refresh);
        };
        foreach ($list as $ct) {
            $id = (string) ($ct['id'] ?? '');
            $detail = null;
            $cxs = [];
            if ($id !== '') {
                try {
                    $detail = $get('contrato:' . $id, fn () => $this->client()->contrato($id));
                } catch (GestionRealException $e) {
                    $warnings[] = 'Contrato ' . $id . ': ' . $e->getMessage();
                }
                try {
                    foreach ($get('conexiones_ct:' . $id, fn () => $this->client()->conexionesPorContrato($id)) as $cx) {
                        $cid = (string) ($cx['contrato_id'] ?? '');
                        if ($cid !== '' && $cid !== $id) {
                            continue; // por las dudas: solo las de este contrato
                        }
                        $n = self::normalizeConexion($cx);
                        $n['contrato_id'] = $id;
                        $cxs[] = $n;
                    }
                } catch (GestionRealException $e) {
                    $warnings[] = 'Conexiones del contrato ' . $id . ': ' . $e->getMessage();
                }
            }
            $total += count($cxs);
            $contratos[] = $this->normalizeContrato($ct, is_array($detail) ? $detail : null, $cxs);
        }

        // Respaldo: si ningun contrato devolvio conexiones, se piden por cliente (customer_number) y se reparten por contrato_id.
        $orphans = [];
        $num = $cliente['number'] ?? null;
        if ($total === 0 && $num !== null && $num !== '') {
            try {
                $byContract = [];
                foreach ($this->cached('conexiones:' . $num, fn () => $this->client()->conexiones($num), $refresh) as $cx) {
                    $byContract[(string) ($cx['contrato_id'] ?? '')][] = self::normalizeConexion($cx);
                }
                foreach ($contratos as &$k) {
                    $k['conexiones'] = $byContract[$k['id']] ?? [];
                    unset($byContract[$k['id']]);
                }
                unset($k);
                foreach ($byContract as $list) {
                    array_push($orphans, ...$list);
                }
            } catch (GestionRealException $e) {
                $warnings[] = 'No se pudieron leer las conexiones: ' . $e->getMessage();
            }
        }

        $this->allowStale = false;
        return [
            'cliente' => $cliente,
            'cuenta' => $cuenta,
            'contratos' => $contratos,
            'conexiones_sin_contrato' => $orphans,
            'warnings' => $warnings,
            'fetched_at' => gmdate('Y-m-d\TH:i:s\Z', $this->cacheTime('cliente:' . $doc) ?? time()),
            'stale' => $this->servedStale,
        ];
    }

    /** Ultimos pagos (recibos), mas recientes primero. */
    public function payments(string $clienteId, bool $refresh = false): array
    {
        $raw = $this->cached('recibos:' . $clienteId, fn () => $this->client()->recibos($clienteId), $refresh);
        $out = [];
        foreach ($raw as $numero => $r) {
            if (!is_array($r)) {
                continue;
            }
            $total = 0.0;
            foreach ((is_array($r['items'] ?? null) ? $r['items'] : []) as $it) {
                $total += is_array($it) ? self::num($it['importe'] ?? 0) : 0;
            }
            $out[] = [
                'numero' => (string) $numero,
                'fecha' => self::str($r['fecha_recibo'] ?? null),
                'recaudador' => self::str($r['recaudador'] ?? null),
                'observaciones' => self::str($r['observaciones'] ?? null),
                'total' => round($total, 2),
            ];
        }
        usort($out, static fn ($a, $b) => self::dateKey($b['fecha']) <=> self::dateKey($a['fecha']));
        return array_slice($out, 0, 30);
    }

    /** Comprobantes oficiales (facturas emitidas), mas recientes primero. */
    public function documents(string $clienteId, bool $refresh = false): array
    {
        $raw = $this->cached('cmpoficiales:' . $clienteId, fn () => $this->client()->cmpoficiales($clienteId), $refresh);
        $out = [];
        foreach ($raw as $id => $c) {
            if (!is_array($c)) {
                continue;
            }
            $tipo = is_array($c['tipo_comprobante'] ?? null) ? ($c['tipo_comprobante']['valor'] ?? '') : ($c['tipo_comprobante'] ?? '');
            $out[] = [
                'id' => (string) $id,
                'tipo' => self::str($tipo),
                'numero' => GestionRealClient::invoiceNumber($tipo, $c['sucursal'] ?? '', $c['numero_comprobante'] ?? ''),
                'total' => self::num(is_array($c['importes'] ?? null) ? ($c['importes']['total'] ?? 0) : 0),
                'fecha_emision' => self::str($c['fecha_emision'] ?? null),
                'periodo_desde' => self::str($c['fecha_servicio_pago'] ?? null),
                'periodo_hasta' => self::str($c['fecha_servicio_hasta'] ?? null),
            ];
        }
        usort($out, static fn ($a, $b) => self::dateKey($b['fecha_emision']) <=> self::dateKey($a['fecha_emision']));
        return array_slice($out, 0, 30);
    }

    /** Ordenes de servicio, mas recientes primero. */
    public function orders(string $clienteId, bool $refresh = false): array
    {
        $raw = $this->cached('ordenes:' . $clienteId, fn () => $this->client()->ordenesDeServicio($clienteId), $refresh);
        $labels = ['PEND' => 'Pendiente', 'CONF' => 'Confirmada', 'CERR' => 'Cerrada'];
        $out = [];
        foreach ($raw as $id => $o) {
            $estado = strtoupper(self::str($o['estado'] ?? ''));
            $out[] = [
                'id' => (string) $id,
                'estado' => $estado,
                'estado_label' => $labels[$estado] ?? ($estado ?: '-'),
                'level' => $estado === 'CERR' ? 'ok' : ($estado === 'PEND' || $estado === 'CONF' ? 'warn' : 'unknown'),
                'contrato' => self::str($o['contrato'] ?? null),
                'grupo_id' => self::str($o['grupo_id'] ?? null),
                'creado' => self::str($o['creado'] ?? null),
                'confirmada_en' => self::str($o['confirmada_en'] ?? null),
                'cerrada' => self::str($o['cerrada'] ?? null),
                'observaciones' => self::str($o['observaciones'] ?? null),
            ];
        }
        usort($out, static fn ($a, $b) => [self::dateKey($b['creado']), $b['id']] <=> [self::dateKey($a['creado']), $a['id']]);
        return array_slice($out, 0, 30);
    }

    /** Crea una orden de servicio verificada (ver GestionRealClient::createServiceOrder) e invalida la cache de ordenes. */
    public function createServiceOrder(string $clienteId, string $contratoId, string $observaciones): array
    {
        $grupo = GestionRealClient::env($this->base, 'OS_GRUPO_ID');
        if (!$grupo) {
            throw new GestionRealException('Falta ' . ($this->base > 1 ? 'GR' . $this->base . '_' : 'GR_') . 'OS_GRUPO_ID en .env (grupo de las ordenes de servicio de ' . $this->name() . ').');
        }
        $r = $this->client()->createServiceOrder($clienteId, $contratoId, $grupo, $observaciones, (string) GestionRealClient::env($this->base, 'OS_TIPO', 'CO'), (string) GestionRealClient::env($this->base, 'OS_SUCURSAL', '4'));
        $this->forget('ordenes:' . $clienteId);
        return $r;
    }

    public function forgetDocument(string $doc): void
    {
        $this->forget('cliente:' . GestionRealClient::normalizeDoc($doc));
    }

    // ------------------------------------------------------------------ normalizacion

    /** Documento cuyo cliente ya se acaba de pedir (en paralelo con las otras empresas): no se vuelve a pedir. */
    private ?string $freshDoc = null;

    public function markClienteFresh(string $doc): void
    {
        $this->freshDoc = GestionRealClient::normalizeDoc($doc);
    }

    private function rawCliente(string $doc, bool $refresh): ?array
    {
        $doc = GestionRealClient::normalizeDoc($doc);
        if ($refresh && $this->freshDoc === $doc) {
            $this->freshDoc = null;   // vale una sola vez (y sin refresh se respeta la vigencia normal de la cache)
            $refresh = false;
        }
        if (!GestionRealClient::isValidDoc($doc)) {
            throw new GestionRealException('Documento invalido: ingresa un DNI (sin puntos) o un CUIT de 11 digitos.', 422);
        }
        $r = $this->cached('cliente:' . $doc, fn () => $this->client()->cliente($doc) ?? ['__not_found' => true], $refresh);
        return isset($r['__not_found']) ? null : $r;
    }

    private function normalizeCliente(array $c, string $doc): array
    {
        $status = trim(self::str($c['a_status'] ?? ''));
        [$label, $level] = match (mb_strtolower($status)) {
            'activo' => ['Activo', 'ok'],
            'baja' => ['Baja', 'bad'],
            '' => ['Sin estado', 'unknown'],
            default => ['Suspendido', 'warn'],
        };
        $companyCuit = null;
        $company = self::str($c['company_id'] ?? '');
        if ($company !== '' && ($p = strrpos($company, '-')) !== false) {
            $companyCuit = substr($company, $p + 1) ?: null;
        }
        // Localidad: city; si esta vacia, la del primer contrato que la tenga.
        $city = trim(self::str($c['city'] ?? ''));
        if ($city === '') {
            foreach (GestionRealClient::listOf($c['contratos'] ?? []) as $ct) {
                if (trim(self::str($ct['localidad'] ?? '')) !== '') {
                    $city = trim(self::str($ct['localidad']));
                    break;
                }
            }
        }
        $deb = $c['debito_automatico'] ?? null;
        $debLabel = match (true) {
            $deb === null || $deb === '' => '-',
            in_array(is_string($deb) ? mb_strtolower($deb) : $deb, [true, 1, '1', 'si', 'sí', 's', 'yes'], true) => 'Si',
            in_array(is_string($deb) ? mb_strtolower($deb) : $deb, [false, 0, '0', 'no', 'n'], true) => 'No',
            default => self::str($deb),
        };
        return [
            'id' => self::str($c['idcustomer'] ?? ''),
            'number' => isset($c['customer_number']) && $c['customer_number'] !== '' ? self::str($c['customer_number']) : null,
            'name' => trim(self::str($c['name'] ?? '')) ?: 'Sin nombre',
            'doc' => $doc,
            'doc_label' => strlen($doc) === 11 ? 'CUIT' : 'DNI',
            'address' => trim(self::str($c['address'] ?? '')),
            'city' => $city,
            'status' => $status,
            'status_label' => $label,
            'level' => $level,
            'debito_automatico' => $debLabel,
            'company_cuit' => $companyCuit,
            // Telefonos registrados (solo digitos): sirven para verificar que quien escribe es el titular. No se muestran.
            'phones' => array_values(array_unique(array_filter(array_map(
                static fn ($v) => is_scalar($v) ? preg_replace('/\D+/', '', (string) $v) : '',
                [$c['phone'] ?? null, $c['phone_mobile'] ?? null, $c['telefono'] ?? null, $c['celular'] ?? null]
            ), static fn ($d) => strlen((string) $d) >= 6))),
        ];
    }

    private function normalizeCuenta(array $cu): array
    {
        $today = GestionRealClient::today();
        $payLinks = static function ($p): array {   // { MercadoPago, Siro, PagoFacil, Macro } -> solo links http(s)
            $out = [];
            foreach (['MercadoPago' => 'mercadopago', 'Siro' => 'siro', 'PagoFacil' => 'pagofacil', 'Macro' => 'macro'] as $src => $k) {
                if (is_array($p) && ($u = self::url($p[$src] ?? null))) {
                    $out[$k] = $u;
                }
            }
            return $out;
        };
        $invoices = [];
        foreach (GestionRealClient::listOf($cu['invoices'] ?? []) as $f) {
            $saldo = self::num($f['saldo'] ?? 0);
            $vto = self::str($f['fecha_vto'] ?? null);
            $pay = $payLinks($f['payments_url'] ?? null);
            $invoices[] = [
                'numero' => GestionRealClient::invoiceNumber($f['tipo'] ?? '', $f['sucursal'] ?? '', $f['numero'] ?? ''),
                'fecha' => self::str($f['fecha'] ?? null),
                'fecha_vto' => $vto,
                'importe' => self::num($f['importe'] ?? 0),
                'saldo' => $saldo,
                'vencida' => $saldo > 0 && self::dateKey($vto) !== '' && self::dateKey($vto) < $today,
                'url_pdf' => self::url($f['url_pdf'] ?? null),
                'cupon_pdf' => self::url($f['cupon_pdf'] ?? null),
                'pay_mercadopago' => $pay['mercadopago'] ?? null,
                'pay_siro' => $pay['siro'] ?? null,
            ];
        }
        usort($invoices, static fn ($a, $b) => [$b['saldo'] > 0, self::dateKey($b['fecha'])] <=> [$a['saldo'] > 0, self::dateKey($a['fecha'])]);
        $debt = self::num($cu['debt'] ?? 0);
        $overdue = count(array_filter($invoices, static fn ($i) => $i['vencida']));
        $unpaid = array_values(array_filter($invoices, static fn ($i) => $i['saldo'] > 0));

        // Link para pagar el SALDO TOTAL (cuentas.payments_url_saldos). Si no viene y hay una sola factura impaga, sirve el de esa factura.
        $total = $payLinks($cu['payments_url_saldos'] ?? null);
        $totalSource = $total ? 'saldo' : null;
        if (!$total && count($unpaid) === 1) {
            $total = array_filter(['mercadopago' => $unpaid[0]['pay_mercadopago'], 'siro' => $unpaid[0]['pay_siro']]);
            $totalSource = $total ? 'factura' : null;
        }
        return [
            'debt' => $debt,
            'debt_overdue' => ($cu['duedebt'] ?? '') !== '' ? self::num($cu['duedebt']) : null,
            'invoices_qty' => (int) ($cu['invoices_qty'] ?? count($unpaid)),
            'overdue_qty' => $overdue,
            'level' => $debt > 0.009 ? ($overdue > 0 ? 'bad' : 'warn') : 'ok',
            'pay_total' => $total,
            'pay_total_source' => $totalSource,
            'invoices' => array_slice($invoices, 0, 12),
        ];
    }

    private function normalizeContrato(array $ct, ?array $detail, array $conexiones): array
    {
        $plan = [];
        foreach (GestionRealClient::listOf($detail['cargos'] ?? []) as $cargo) {
            $item = $cargo['item'] ?? null;
            if (is_array($item)) {
                $item = $item['nombre'] ?? $item['descripcion'] ?? $item['detalle'] ?? json_encode($item, JSON_UNESCAPED_UNICODE);
            }
            if (is_scalar($item) && trim((string) $item) !== '') {
                $plan[] = trim((string) $item);
            }
        }
        $estado = trim(self::str($detail['estado'] ?? ''));
        $baja = trim(self::str($ct['baja'] ?? ''));
        $isBaja = ($baja !== '' && !preg_match('/^0{4}-0{2}-0{2}/', $baja)) || mb_strtolower($estado) === 'baja';
        $lvl = $isBaja ? 'bad' : (in_array(mb_strtolower($estado), ['activo', 'activa', 'vigente', 'habilitado', 'habilitada', 'en servicio', ''], true) ? ($estado === '' ? 'unknown' : 'ok') : 'warn');
        $auto = $ct['autorenovable'] ?? null;
        return [
            'id' => self::str($ct['id'] ?? ''),
            'nombre' => trim(self::str($ct['nombre'] ?? '')),
            'domicilio' => trim(self::str($ct['domicilio'] ?? '')),
            'localidad' => trim(self::str($ct['localidad'] ?? '')),
            'inicio' => self::str($ct['inicio'] ?? null),
            'baja' => $isBaja ? $baja : '',
            'periodicidad' => trim(self::str($ct['periodicidad_detalle'] ?? '')),
            'autorenovable' => $auto === null || $auto === '' ? null : in_array(is_string($auto) ? mb_strtolower($auto) : $auto, [true, 1, '1', 'si', 'sí', 's'], true),
            'estado' => $estado,
            'level' => $lvl,
            'plan' => $plan,
            'conexiones' => $conexiones,
        ];
    }

    /**
     * Las sublistas (radius, ochoquince, queues_secret, iptv) no tienen formato documentado:
     * se extraen IPs, usuarios y MAC por nombre de campo/valor y el resto se muestra como pares clave/valor,
     * SIEMPRE sin claves ni secretos.
     */
    public static function normalizeConexion(array $cx): array
    {
        $ips = [];
        $users = [];
        $macs = [];
        $onus = [];
        $aliases = [];
        $nodos = [];
        $states = [];
        $groups = [];
        // Datos sueltos en la conexion misma (fuera de las listas): pueden traer el estado
        foreach ($cx as $k => $v) {
            if (is_scalar($v) && ($st = self::connState(strtolower((string) $k), trim((string) $v)))) {
                $states[] = $st;
            }
        }
        foreach (['radius' => 'RADIUS', 'ochoquince' => '802.1x / 815', 'queues_secret' => 'Colas / PPPoE', 'iptv' => 'IPTV'] as $key => $label) {
            $entries = GestionRealClient::listOf($cx[$key] ?? []);
            if (!$entries) {
                continue;
            }
            $rows = [];
            foreach ($entries as $entry) {
                foreach (self::flatten($entry) as $k => $v) {
                    $leaf = strtolower((string) preg_replace('/^.*\./', '', $k));
                    if (preg_match('/pass|secret|clave|pwd|token|psk/', $leaf)) {
                        continue; // nunca credenciales al navegador
                    }
                    if ($v === '') {
                        continue;
                    }
                    if (preg_match('/^(\d{1,3}\.){3}\d{1,3}(\/\d{1,2})?$/', $v) && (str_contains($leaf, 'ip') || str_contains($leaf, 'addr') || str_contains($leaf, 'target') || str_contains($leaf, 'framed'))) {
                        $ips[] = preg_replace('#/32$#', '', $v);
                    } elseif (preg_match('/^(user|username|user_name|usuario|pppoe|pppoe_user|login)$/', $leaf)) {
                        $users[] = $v;
                        $aliases[] = $v;
                    } elseif (str_contains($leaf, 'mac') && preg_match('/^[0-9a-f]{2}([:-]?[0-9a-f]{2}){5}$/i', $v)) {
                        $macs[] = strtoupper($v);
                    } elseif (preg_match('/onu|serial|^sn$|gpon/', $leaf) || preg_match('/^[a-z]{4}[0-9a-f]{8}$/i', $v)) {
                        // Serie GPON de la ONU: 4 letras de fabricante + 8 hex (ej. FHTT9857d5e0). Clave para OLT Cloud.
                        if (preg_match('/^[a-z]{4}[0-9a-f]{8}$/i', $v)) {
                            $onus[] = strtoupper(substr($v, 0, 4)) . substr($v, 4);
                        }
                    }
                    if (in_array($leaf, ['nodo', 'node', 'nas', 'node_name', 'nodo_nombre'], true)) {
                        $nodos[] = $v;
                    }
                    if ($leaf === 'nombre') {
                        array_unshift($aliases, $v);   // alias en OLT Cloud: nombre, si no el usuario
                    }
                    if ($st = self::connState($leaf, $v)) {
                        $states[] = $st;
                    }
                    if (count($rows) < 14) {
                        $rows[] = ['label' => $k, 'value' => mb_substr($v, 0, 120)];
                    }
                }
            }
            $groups[] = ['tipo' => $label, 'count' => count($entries), 'rows' => $rows];
        }
        // Estado de la conexion: si alguna parte esta bloqueada, la conexion se informa bloqueada.
        $estado = null;
        foreach ($states as $st) {
            if ($st['level'] === 'bad') { $estado = $st; break; }
            $estado ??= $st;
            if ($estado['level'] === 'unknown' && $st['level'] === 'ok') { $estado = $st; }
        }
        return [
            'contrato_id' => self::str($cx['contrato_id'] ?? ''),
            'ips' => array_values(array_unique($ips)),
            'usuarios' => array_values(array_unique($users)),
            'macs' => array_values(array_unique($macs)),
            'onus' => array_values(array_unique($onus)),
            'aliases' => array_values(array_unique($aliases)),
            'nodos' => array_values(array_unique($nodos)),
            'estado' => $estado,
            'grupos' => $groups,
        ];
    }

    /** Interpreta un campo de estado de conexion. @return array{label:string,level:string,raw:string}|null */
    private static function connState(string $leaf, string $v): ?array
    {
        if ($v === '' || preg_match('/onu|olt|contrato|cliente|factura|tipo|type|fecha|date/', $leaf)) {
            return null;
        }
        $lv = mb_strtolower($v);
        $truthy = in_array($lv, ['1', 'si', 'sí', 's', 'true', 'yes', 'y'], true);
        $falsy = in_array($lv, ['0', 'no', 'n', 'false'], true);
        $active = ['label' => 'Activa', 'level' => 'ok', 'raw' => $v];
        $blocked = ['label' => 'Bloqueada', 'level' => 'bad', 'raw' => $v];
        if (preg_match('/bloq|block|cortad|^corte$|suspend|disabled|inhabil/', $leaf)) {          // "bloqueado: 1"
            return $truthy ? $blocked : ($falsy ? $active : null);
        }
        if (preg_match('/^(habilitad[oa]|enabled|activ[oa]|active)$/', $leaf)) {              // "habilitado: 1"
            return $truthy ? $active : ($falsy ? $blocked : null);
        }
        if (preg_match('/estado|status|state/', $leaf)) {                                       // "estado: Activo / Bloqueado"
            if (preg_match('/bloq|block|cort|suspend|inhab|disab|moros|baja|^b$|^s$|^0$/u', $lv)) { return $blocked; }
            if (preg_match('/activ|habil|enable|vigente|online|conect|^ok$|^a$|^1$/u', $lv)) { return $active; }
            return ['label' => mb_substr($v, 0, 30), 'level' => 'unknown', 'raw' => $v];
        }
        return null;
    }

    /** @return array<string,string> */
    private static function flatten(array $a, string $prefix = ''): array
    {
        $out = [];
        foreach ($a as $k => $v) {
            $key = $prefix === '' ? (string) $k : $prefix . '.' . $k;
            if (is_array($v)) {
                $out += self::flatten($v, $key);
            } elseif (is_bool($v)) {
                $out[$key] = $v ? 'si' : 'no';
            } elseif (is_scalar($v)) {
                $out[$key] = trim((string) $v);
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ helpers

    private static function str(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    /** Importe tolerante: 1234.5 | "1234.50" | "1.234,50". */
    public static function num(mixed $v): float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        $s = preg_replace('/[^\d,.\-]/', '', (string) $v) ?? '';
        if ($s === '') {
            return 0.0;
        }
        if (str_contains($s, ',')) {
            $s = str_replace(['.', ','], ['', '.'], $s);
        }
        return is_numeric($s) ? (float) $s : 0.0;
    }

    /** Fecha comparable YYYY-MM-DD a partir de YYYY-MM-DD[...] o DD/MM/YYYY o DD-MM-YYYY. */
    public static function dateKey(?string $d): string
    {
        $d = trim((string) $d);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $d, $m)) {
            return "$m[1]-$m[2]-$m[3]";
        }
        if (preg_match('#^(\d{1,2})[/-](\d{1,2})[/-](\d{4})#', $d, $m)) {
            return sprintf('%s-%02d-%02d', $m[3], $m[2], $m[1]);
        }
        return '';
    }

    private static function url(mixed $v): ?string
    {
        $s = trim(self::str($v));
        return preg_match('#^https?://#i', $s) ? $s : null;
    }

    // ------------------------------------------------------------------ cache en base

    private function ttl(): int
    {
        return max(0, (int) Config::get('GR_CACHE_TTL', '300'));
    }

    /** true = en esta respuesta se uso al menos un dato guardado con mas de GR_CACHE_TTL (se muestra y se refresca aparte). */
    public bool $servedStale = false;
    private bool $allowStale = false;

    /** Clave de cache por empresa (la 1 sin prefijo, compatible con lo ya guardado). */
    private function ck(string $key): string
    {
        return $this->base === 1 ? $key : 'b' . $this->base . ':' . $key;
    }

    private function cached(string $key, callable $fetch, bool $refresh): mixed
    {
        $key = $this->ck($key);
        $ttl = $this->ttl();
        if (!$refresh && $ttl > 0) {
            $row = Db::one('SELECT payload, fetched_at > UTC_TIMESTAMP() - INTERVAL ? SECOND AS fresh FROM gr_cache WHERE cache_key = ?', [$ttl, $key]);
            if ($row && ((int) $row['fresh'] === 1 || $this->allowStale)) {
                $v = json_decode((string) $row['payload'], true);
                if ($v !== null) {
                    if ((int) $row['fresh'] !== 1) {
                        $this->servedStale = true;
                    }
                    return $v;
                }
            }
        }
        $v = $fetch();
        $this->storeRaw($key, $v);
        return $v;
    }

    /** Hay dato usable en cache (vigente, o cualquiera si se permite mostrar lo ultimo guardado). */
    private function hasCache(string $key): bool
    {
        $key = $this->ck($key);
        $ttl = $this->ttl();
        if ($ttl <= 0) {
            return false;
        }
        $row = Db::one('SELECT fetched_at > UTC_TIMESTAMP() - INTERVAL ? SECOND AS fresh FROM gr_cache WHERE cache_key = ?', [$ttl, $key]);
        return $row && ((int) $row['fresh'] === 1 || $this->allowStale);
    }

    private function store(string $key, mixed $v): void
    {
        $this->storeRaw($this->ck($key), $v);
    }

    private function storeRaw(string $key, mixed $v): void
    {
        if ($this->ttl() > 0 && $v !== null) {
            Db::exec(
                'INSERT INTO gr_cache (cache_key, payload, fetched_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE payload = VALUES(payload), fetched_at = VALUES(fetched_at)',
                [$key, json_encode($v, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]
            );
        }
    }

    private function cacheTime(string $key): ?int
    {
        $t = Db::val('SELECT fetched_at FROM gr_cache WHERE cache_key = ?', [$this->ck($key)]);
        return $t ? (int) strtotime($t . ' UTC') : null;
    }

    private function forget(string $key): void
    {
        Db::exec('DELETE FROM gr_cache WHERE cache_key = ?', [$this->ck($key)]);
    }

    /** Limpia entradas viejas (cron). */
    public static function purgeCache(int $olderThanSeconds = 86400): int
    {
        return Db::exec('DELETE FROM gr_cache WHERE fetched_at < UTC_TIMESTAMP() - INTERVAL ? SECOND', [$olderThanSeconds]);
    }
}
