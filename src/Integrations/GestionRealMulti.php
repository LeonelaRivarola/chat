<?php
declare(strict_types=1);

namespace Chat\Integrations;

use Chat\Integrations\GestionReal\GestionRealClient;
use Chat\Integrations\GestionReal\GestionRealException;

/**
 * Varias empresas en Gestion Real (misma URL, distinto CUIT y secret): GR_* es la 1, GR2_* la 2.
 * Un DNI se busca en TODAS a la vez (en paralelo) y, si esta en mas de una, se junta todo en una sola ficha:
 * contratos, cuentas, pagos, comprobantes y ordenes de cada empresa, marcados con su nombre.
 *
 * Identificadores: los de la empresa 1 quedan como estaban ("310625"); los de las demas llevan la empresa
 * adelante ("2:310625"). Asi lo ya guardado (contacts.customer_ref) sigue valiendo y no se confunden numeros
 * iguales de empresas distintas.
 */
final class GestionRealMulti
{
    /** @var array<int, GestionRealAdapter> */
    private array $ad = [];

    /** @param list<GestionRealAdapter>|null $adapters */
    public function __construct(?array $adapters = null)
    {
        foreach ($adapters ?? self::defaultAdapters() as $a) {
            $this->ad[$a->base()] = $a;
        }
    }

    /** @return list<GestionRealAdapter> */
    public static function defaultAdapters(): array
    {
        $out = [new GestionRealAdapter(null, 1)];
        for ($b = 2; $b <= 5; $b++) {
            if (GestionRealClient::isConfigured($b)) {
                $out[] = new GestionRealAdapter(null, $b);
            }
        }
        return $out;
    }

    /** @return array<int, GestionRealAdapter> solo las configuradas */
    public function adapters(): array
    {
        return array_filter($this->ad, static fn (GestionRealAdapter $a) => $a->isAvailable());
    }

    public function adapter(int $base): GestionRealAdapter
    {
        if (!isset($this->ad[$base]) || !$this->ad[$base]->isAvailable()) {
            throw new GestionRealException('La empresa ' . $base . ' de Gestion Real no esta configurada.', 422);
        }
        return $this->ad[$base];
    }

    public function isAvailable(): bool
    {
        return (bool) $this->adapters();
    }

    /** Hay mas de una empresa configurada. */
    public function isMulti(): bool
    {
        return count($this->adapters()) > 1;
    }

    /** Alguna empresa tiene configurado el grupo de las ordenes de servicio. */
    public function hasServiceOrders(): bool
    {
        foreach ($this->adapters() as $b => $a) {
            if (GestionRealClient::env($b, 'OS_GRUPO_ID')) {
                return true;
            }
        }
        return false;
    }

    public static function encode(int $base, string $id): string
    {
        return $base === 1 ? $id : $base . ':' . $id;
    }

    /** @return array{0:int, 1:string} */
    public static function decode(string $key): array
    {
        return preg_match('/^(\d):(.+)$/', $key, $m) ? [(int) $m[1], $m[2]] : [1, $key];
    }

    // ------------------------------------------------------------------ busqueda en todas las empresas

    /**
     * El documento en cada empresa (consultadas en paralelo).
     * @return list<array{base:int, name:string, customer:array}>
     */
    public function findAll(string $doc, bool $refresh = false, bool $allowStale = false): array
    {
        $doc = GestionRealClient::normalizeDoc($doc);
        if (!GestionRealClient::isValidDoc($doc)) {
            throw new GestionRealException('Documento invalido: ingresa un DNI (sin puntos) o un CUIT de 11 digitos.', 422);
        }
        $ads = $this->adapters();
        // Lo que no esta en cache se pide a todas las empresas a la vez: una sola espera.
        if (count($ads) > 1) {
            $calls = [];
            foreach ($ads as $b => $a) {
                if ($c = $a->clienteCallIfNeeded($doc, $refresh, $allowStale)) {
                    $calls[$b] = $c;
                }
            }
            foreach (GestionRealClient::parallel($calls) as $b => $res) {
                if (is_array($res)) {
                    $ads[$b]->storeClienteResponse($doc, $res);
                    $ads[$b]->markClienteFresh($doc);   // recien pedido: la ficha no lo vuelve a pedir
                }
                // si fallo, la consulta normal de abajo lo reintenta y reporta el error
            }
            $refresh = false;
        }
        $out = [];
        $errors = [];
        foreach ($ads as $b => $a) {
            try {
                $c = $a->findByDocument($doc, $refresh, $allowStale);
            } catch (GestionRealException $e) {
                if ($e->httpStatus === 422) {
                    throw $e;
                }
                $errors[] = $a->name() . ': ' . $e->getMessage();
                continue;
            }
            if ($c) {
                $out[] = ['base' => $b, 'name' => $a->name(), 'customer' => $c];
            }
        }
        // Si fallaron todas (o fallo alguna y en las demas no esta), no se puede decir "no existe".
        if (!$out && $errors) {
            throw new GestionRealException(implode(' | ', $errors));
        }
        return $out;
    }

    /**
     * Resumen del cliente (como GestionRealAdapter::findByDocument). Con varias empresas: el de la primera donde
     * esta, con 'id' codificado, 'empresas' (todas donde esta) y los telefonos de todas.
     */
    public function findByDocument(string $doc, bool $refresh = false): ?array
    {
        $all = $this->findAll($doc, $refresh);
        if (!$all) {
            return null;
        }
        $c = $all[0]['customer'];
        $c['id'] = $c['id'] !== '' ? self::encode($all[0]['base'], $c['id']) : '';
        $c['empresa'] = $all[0]['name'];
        $c['empresas'] = array_map(static fn ($x) => [
            'base' => $x['base'], 'name' => $x['name'], 'number' => $x['customer']['number'], 'id' => $x['customer']['id'],
            'status_label' => $x['customer']['status_label'], 'level' => $x['customer']['level'],
        ], $all);
        $phones = [];
        foreach ($all as $x) {
            array_push($phones, ...($x['customer']['phones'] ?? []));
        }
        $c['phones'] = array_values(array_unique($phones));
        return $c;
    }

    /**
     * Ficha completa juntando todas las empresas donde esta el documento.
     * Cada contrato lleva 'key' (identificador unico entre empresas), 'base' y 'empresa'.
     * 'cuentas' tiene la cuenta de cada empresa; 'cuenta' es la suma (deuda, facturas).
     */
    public function profile(string $doc, bool $refresh = false, bool $allowStale = false): array
    {
        $doc = GestionRealClient::normalizeDoc($doc);
        // Con una sola empresa, la ficha ya vuelve a pedir el cliente si hay refresh: no se pide dos veces.
        $found = $this->findAll($doc, $refresh && $this->isMulti(), $allowStale);
        if (!$found) {
            throw new GestionRealException('El cliente con documento ' . $doc . ' ya no se encuentra en Gestion Real.', 404);
        }
        $profiles = [];
        $warnings = [];
        foreach ($found as $f) {
            try {
                $profiles[] = ['base' => $f['base'], 'name' => $f['name'], 'p' => $this->ad[$f['base']]->profile($doc, $refresh, $allowStale)];
            } catch (GestionRealException $e) {
                if (count($found) === 1) {
                    throw $e;
                }
                $warnings[] = $f['name'] . ': ' . $e->getMessage();
            }
        }
        if (!$profiles) {
            throw new GestionRealException(implode(' | ', $warnings));
        }
        $multi = count($profiles) > 1;
        $first = $profiles[0]['p'];
        $cliente = $first['cliente'];
        $cliente['id'] = $cliente['id'] !== '' ? self::encode($profiles[0]['base'], $cliente['id']) : '';
        $cliente['empresa'] = $profiles[0]['name'];
        $cliente['empresas'] = array_map(static fn ($x) => [
            'base' => $x['base'], 'name' => $x['name'], 'number' => $x['p']['cliente']['number'], 'id' => $x['p']['cliente']['id'],
            'status_label' => $x['p']['cliente']['status_label'], 'level' => $x['p']['cliente']['level'],
        ], $profiles);
        $phones = [];
        $contratos = [];
        $orphans = [];
        $cuentas = [];
        $stale = false;
        $fetched = null;
        foreach ($profiles as $x) {
            $p = $x['p'];
            array_push($phones, ...($p['cliente']['phones'] ?? []));
            foreach ($p['contratos'] as $k) {
                $k['key'] = self::encode($x['base'], (string) $k['id']);
                $k['base'] = $x['base'];
                $k['empresa'] = $x['name'];
                $contratos[] = $k;
            }
            foreach ($p['conexiones_sin_contrato'] as $cx) {
                $cx['empresa'] = $x['name'];
                $orphans[] = $cx;
            }
            $cuentas[] = ['base' => $x['base'], 'empresa' => $x['name']] + $p['cuenta'];
            foreach ($p['warnings'] as $w) {
                $warnings[] = ($multi ? $x['name'] . ': ' : '') . $w;
            }
            $stale = $stale || !empty($p['stale']);
            $fetched = $fetched === null || $p['fetched_at'] < $fetched ? $p['fetched_at'] : $fetched;
        }
        $cliente['phones'] = array_values(array_unique($phones));
        return [
            'cliente' => $cliente,
            'cuenta' => $multi ? self::sumCuentas($cuentas) : $first['cuenta'],
            'cuentas' => $cuentas,
            'empresas' => $cliente['empresas'],
            'contratos' => $contratos,
            'conexiones_sin_contrato' => $orphans,
            'warnings' => $warnings,
            'fetched_at' => $fetched,
            'stale' => $stale,
        ];
    }

    /** Cuenta total de varias empresas (los links de pago son por empresa: van en 'cuentas'). */
    private static function sumCuentas(array $cuentas): array
    {
        $debt = 0.0;
        $qty = 0;
        $overdue = 0;
        $invoices = [];
        foreach ($cuentas as $c) {
            $debt += (float) $c['debt'];
            $qty += (int) $c['invoices_qty'];
            $overdue += (int) $c['overdue_qty'];
            foreach ($c['invoices'] ?? [] as $i) {
                $invoices[] = $i + ['empresa' => $c['empresa']];
            }
        }
        return [
            'debt' => round($debt, 2),
            'debt_overdue' => null,
            'invoices_qty' => $qty,
            'overdue_qty' => $overdue,
            'level' => $debt > 0.009 ? ($overdue > 0 ? 'bad' : 'warn') : 'ok',
            'pay_total' => [],
            'pay_total_source' => null,
            'invoices' => $invoices,
            'multi' => true,
        ];
    }

    // ------------------------------------------------------------------ historial (todas las empresas)

    /** Pagos, comprobantes u ordenes de todas las empresas donde esta el documento, mas recientes primero. */
    public function history(string $what, string $doc, bool $refresh = false): array
    {
        $found = $this->findAll($doc);
        $multi = count($found) > 1;
        $out = [];
        foreach ($found as $f) {
            $a = $this->ad[$f['base']];
            $id = (string) $f['customer']['id'];
            if ($id === '') {
                continue;
            }
            $items = match ($what) {
                'payments' => $a->payments($id, $refresh),
                'invoices' => $a->documents($id, $refresh),
                'orders' => $a->orders($id, $refresh),
            };
            foreach ($items as $it) {
                $it['base'] = $f['base'];
                $it['empresa'] = $multi ? $f['name'] : null;
                if ($what === 'orders') {
                    $it['contrato_key'] = ($it['contrato'] ?? '') !== '' ? self::encode($f['base'], (string) $it['contrato']) : '';
                }
                $out[] = $it;
            }
        }
        $date = match ($what) { 'payments' => 'fecha', 'invoices' => 'fecha_emision', default => 'creado' };
        usort($out, static fn ($x, $y) => strcmp((string) ($y[$date] ?? ''), (string) ($x[$date] ?? '')));
        return array_slice($out, 0, 40);
    }

    /** Crea la orden en la empresa del contrato ($contractKey: "310625" o "2:310625"). */
    public function createServiceOrder(string $doc, string $contractKey, string $observaciones): array
    {
        [$base, $contrato] = self::decode($contractKey);
        $a = $this->adapter($base);
        $c = $a->findByDocument($doc);
        if (!$c || $c['id'] === '') {
            throw new GestionRealException('El cliente no esta en ' . $a->name() . '.', 404);
        }
        return $a->createServiceOrder((string) $c['id'], $contrato, $observaciones) + ['base' => $base, 'empresa' => $a->name()];
    }

    public function forgetDocument(string $doc): void
    {
        foreach ($this->adapters() as $a) {
            $a->forgetDocument($doc);
        }
    }
}
