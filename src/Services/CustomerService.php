<?php
declare(strict_types=1);

namespace Chat\Services;

use Chat\Core\ApiException;
use Chat\Core\Config;
use Chat\Core\Db;
use Chat\Core\Log;
use Chat\Integrations\GestionReal\GestionRealClient;
use Chat\Integrations\GestionReal\GestionRealException;
use Chat\Integrations\GestionRealMulti;

/**
 * Asociacion telefono (contacto de WhatsApp) <-> cliente de Gestion Real, por DNI/CUIT.
 *
 * Puntos de entrada:
 *  - Operador: search() + link() desde el panel derecho (queda como "verificado por operador").
 *  - Automatico: identify() con el texto que escribio el cliente. Lo usa el webhook si GR_AUTO_LINK=1
 *    y es el metodo que va a invocar la IA cuando el cliente responda con su documento.
 *    Lo asociado asi queda marcado como "informado por el cliente" (no verificado).
 */
final class CustomerService
{
    /** Vistas del panel del cliente. La de cada operador sale de su departamento (departments.panel_view). */
    public const VIEWS = ['full' => 'Completa', 'billing' => 'Administracion', 'support' => 'Soporte'];

    public function __construct(private ?GestionRealMulti $gr = null)
    {
    }

    /** Todas las empresas de Gestion Real configuradas (GR_*, GR2_*): un DNI se busca en todas a la vez. */
    public function gr(): GestionRealMulti
    {
        return $this->gr ??= new GestionRealMulti();
    }

    public function available(): bool
    {
        return $this->gr()->isAvailable();
    }

    // ------------------------------------------------------------------ deteccion de documento en texto

    /**
     * Documentos candidatos dentro de un mensaje: "30.123.456", "30123456", "20-30123456-7", "20301234567".
     * Ignora numeros que parecen telefonos (10+ digitos que no son 11 exactos) o montos con decimales.
     * @return list<string>
     */
    public static function detectDocuments(string $text): array
    {
        $out = [];
        if (preg_match_all('/(?<![\d.,\-])(\d{2}-?\d{8}-?\d|\d{1,2}\.\d{3}\.\d{3}|\d{6,11})(?![\d.,\-]?\d)/u', $text, $m)) {
            foreach ($m[1] as $raw) {
                $d = GestionRealClient::normalizeDoc($raw);
                if (preg_match('/^(\d{7,8}|\d{11})$/', $d)) {
                    $out[] = $d;
                }
            }
        }
        return array_values(array_unique($out));
    }

    // ------------------------------------------------------------------ operador

    /** Busca por documento sin asociar (vista previa para el operador). Siempre consulta la API (sin cache). */
    public function search(string $doc): array
    {
        $this->requireAvailable();
        $doc = GestionRealClient::normalizeDoc($doc);
        if (!GestionRealClient::isValidDoc($doc)) {
            throw new ApiException('Documento invalido: DNI sin puntos (7 u 8 digitos) o CUIT de 11 digitos.', 422);
        }
        try {
            $c = $this->gr()->findByDocument($doc, true);
        } catch (GestionRealException $e) {
            throw $this->apiError($e);
        }
        if (!$c) {
            throw new ApiException('No hay ningun cliente con ' . (strlen($doc) === 11 ? 'CUIT ' : 'DNI ') . $doc . ' en Gestion Real' . ($this->gr()->isMulti() ? ' (se busco en todas las empresas)' : '') . '.', 404, ['code' => 'not_found']);
        }
        $other = $this->otherContactsWithDoc($doc, null);
        unset($c['phones']);
        return ['customer' => $c, 'other_contacts' => $other];
    }

    /** Asocia el contacto de la conversacion al cliente con ese documento. */
    public function link(int $convId, string $doc, string $source, ?array $op, ?string $how = null): array
    {
        $this->requireAvailable();
        $contact = $this->contactForConversation($convId);
        $doc = GestionRealClient::normalizeDoc($doc);
        if (!GestionRealClient::isValidDoc($doc)) {
            throw new ApiException('Documento invalido.', 422);
        }
        try {
            $c = $this->gr()->findByDocument($doc, $source === 'operator');
        } catch (GestionRealException $e) {
            throw $this->apiError($e);
        }
        if (!$c) {
            throw new ApiException('No hay ningun cliente con ese documento en Gestion Real.', 404, ['code' => 'not_found']);
        }
        if ($c['id'] === '') {
            throw new ApiException('Gestion Real devolvio el cliente sin idcustomer: no se puede asociar.', 502);
        }

        Db::exec(
            'UPDATE contacts SET customer_ref = ?, customer_doc = ?, customer_number = ?, customer_name = ?,
                    customer_linked_at = UTC_TIMESTAMP(), customer_linked_by = ?, customer_link_source = ?,
                    name = COALESCE(name, ?)
             WHERE id = ?',
            [mb_substr($c['id'], 0, 64), $doc, $c['number'] !== null ? mb_substr($c['number'], 0, 32) : null, mb_substr($c['name'], 0, 150),
             $op['id'] ?? null, $source, mb_substr($c['name'], 0, 150), $contact['id']]
        );

        $who = match ($source) {
            'operator' => ($op['name'] ?? 'Un operador') . ' asocio',
            'ai' => 'La IA asocio (' . ($how ?? 'documento informado por el cliente') . ')',
            default => 'Se asocio automaticamente (documento informado por el cliente)',
        };
        $emp = count($c['empresas'] ?? []) > 1
            ? ' - cliente en ' . implode(' y ', array_map(static fn ($e) => $e['name'] . ' (nro. ' . ($e['number'] ?? $e['id']) . ')', $c['empresas']))
            : ' - nro. ' . ($c['number'] ?? $c['id']) . ($this->gr()->isMulti() ? ' en ' . $c['empresa'] : '');
        $this->systemNote($convId, $op['id'] ?? null, $who . ' el cliente ' . $c['name'] . ' - ' . $c['doc_label'] . ' ' . $doc . $emp);
        Log::audit($op['id'] ?? null, 'customer_link', 'conversation', $convId, $source . ' doc=' . $doc . ' id=' . $c['id']);
        return $c;
    }

    public function unlink(int $convId, array $op): void
    {
        $contact = $this->contactForConversation($convId);
        if (!$contact['customer_ref'] && !$contact['customer_doc']) {
            return;
        }
        Db::exec(
            'UPDATE contacts SET customer_ref = NULL, customer_doc = NULL, customer_number = NULL, customer_name = NULL,
                    customer_linked_at = NULL, customer_linked_by = NULL, customer_link_source = NULL WHERE id = ?',
            [$contact['id']]
        );
        $this->systemNote($convId, (int) $op['id'], $op['name'] . ' quito la asociacion con el cliente ' . ($contact['customer_name'] ?: $contact['customer_ref']));
        Log::audit((int) $op['id'], 'customer_unlink', 'conversation', $convId, 'doc=' . $contact['customer_doc']);
    }

    // ------------------------------------------------------------------ automatico (webhook / IA)

    /**
     * Intenta identificar al cliente a partir del texto que escribio. NO envia mensajes: devuelve el resultado
     * para que quien llama (regla automatica o IA) decida que responder.
     *
     * @return array{status:'linked'|'already_linked'|'no_document'|'ambiguous'|'not_found'|'unavailable'|'error', customer?:array, documents?:list<string>, message?:string}
     */
    public function identify(int $convId, string $text, string $source = 'whatsapp'): array
    {
        if (!$this->available()) {
            return ['status' => 'unavailable'];
        }
        $contact = $this->contactForConversation($convId);
        if ($contact['customer_doc']) {
            return ['status' => 'already_linked', 'documents' => [$contact['customer_doc']]];
        }
        $docs = self::detectDocuments($text);
        if (!$docs) {
            return ['status' => 'no_document'];
        }
        if (count($docs) > 1) {
            return ['status' => 'ambiguous', 'documents' => $docs];
        }
        try {
            return ['status' => 'linked', 'customer' => $this->link($convId, $docs[0], $source, null), 'documents' => $docs];
        } catch (ApiException $e) {
            return ['status' => $e->status === 404 ? 'not_found' : 'error', 'documents' => $docs, 'message' => $e->getMessage()];
        }
    }

    /** Hook del webhook: con GR_AUTO_LINK=1 asocia sola una conversacion sin cliente cuando el mensaje trae un documento valido. */
    public function onInboundText(int $convId, ?string $text): void
    {
        if (Config::get('GR_AUTO_LINK') !== '1' || $text === null || $text === '' || !self::detectDocuments($text)) {
            return;
        }
        try {
            $r = $this->identify($convId, $text, 'whatsapp');
            if ($r['status'] === 'not_found') {
                $this->systemNote($convId, null, 'El cliente escribio el documento ' . $r['documents'][0] . ' pero no existe en Gestion Real.');
            } elseif ($r['status'] === 'error') {
                Log::error('gestion_real', 'Auto-asociacion: ' . ($r['message'] ?? ''), ['conversation' => $convId]);
            }
        } catch (\Throwable $e) {
            Log::error('gestion_real', 'Auto-asociacion: ' . $e->getMessage(), ['conversation' => $convId]);
        }
    }

    // ------------------------------------------------------------------ vistas por departamento

    /** Admin y supervisor: completa, o la que pidan para "ver como". Resto: la vista de su departamento (sin departamento = completa). */
    public static function viewFor(array $me, ?string $requested = null): string
    {
        if (in_array($me['role'] ?? '', ['admin', 'supervisor'], true)) {
            return isset(self::VIEWS[$requested ?? '']) ? $requested : 'full';
        }
        $v = !empty($me['department_id']) ? Db::val('SELECT panel_view FROM departments WHERE id = ?', [$me['department_id']]) : null;
        return isset(self::VIEWS[$v ?? '']) ? $v : 'full';
    }

    public static function canSwitchView(array $me): bool
    {
        return in_array($me['role'] ?? '', ['admin', 'supervisor'], true);
    }

    /**
     * Recorta la ficha segun la vista (en el servidor: lo que no corresponde ni siquiera llega al navegador).
     *  - billing: sin conexiones (IP, usuario, MAC).
     *  - support: sin importes, facturas ni links de pago; solo un aviso si tiene deuda.
     */
    public static function filterProfile(array $p, string $view): array
    {
        if ($view === 'billing') {
            foreach ($p['contratos'] as &$k) {
                $k['conexiones'] = [];
            }
            unset($k);
            $p['conexiones_sin_contrato'] = [];
        } elseif ($view === 'support') {
            $cut = static fn (array $cu) => ['has_debt' => $cu['debt'] > 0.009, 'overdue_qty' => $cu['overdue_qty'], 'level' => $cu['level']]
                + (isset($cu['empresa']) ? ['empresa' => $cu['empresa'], 'base' => $cu['base']] : []);
            $p['cuenta'] = $cut($p['cuenta']);
            if (isset($p['cuentas'])) {
                $p['cuentas'] = array_map($cut, $p['cuentas']);
            }
        }
        return $p;
    }

    // ------------------------------------------------------------------ lectura para el panel

    /** Estado de la asociacion + ficha (si hay) + documento sugerido (si no hay). */
    public function panel(int $convId, bool $refresh = false, string $view = 'full', bool $allowStale = false): array
    {
        $contact = $this->contactForConversation($convId);
        $out = [
            'view' => $view,
            'available' => $this->available(),
            'linked' => (bool) $contact['customer_doc'],
            'link' => null,
            'profile' => null,
            'error' => null,
            'suggestions' => [],
            'other_contacts' => [],
        ];
        if (!$out['available']) {
            return $out;
        }
        if (!$contact['customer_doc']) {
            $out['suggestions'] = $this->suggestions($convId);
            return $out;
        }
        $out['link'] = [
            'doc' => $contact['customer_doc'],
            'customer_ref' => $contact['customer_ref'],
            'customer_number' => $contact['customer_number'],
            'name' => $contact['customer_name'],
            'source' => $contact['customer_link_source'],
            'verified' => $contact['customer_link_source'] === 'operator',
            'linked_at' => $contact['customer_linked_at'] ? str_replace(' ', 'T', $contact['customer_linked_at']) . 'Z' : null,
            'linked_by' => $contact['customer_linked_by'] ? Db::val('SELECT name FROM operators WHERE id = ?', [$contact['customer_linked_by']]) : null,
        ];
        $out['other_contacts'] = $this->otherContactsWithDoc($contact['customer_doc'], (int) $contact['id']);
        try {
            $out['profile'] = self::filterProfile($this->gr()->profile($contact['customer_doc'], $refresh, $allowStale), $view);
            unset($out['profile']['cliente']['phones']);
            $name = $out['profile']['cliente']['name'];
            if ($name !== $contact['customer_name']) {
                Db::exec('UPDATE contacts SET customer_name = ? WHERE id = ?', [mb_substr($name, 0, 150), $contact['id']]);
            }
        } catch (GestionRealException $e) {
            $out['error'] = $e->getMessage();
            Log::error('gestion_real', $e->getMessage(), ['conversation' => $convId]);
        }
        return $out;
    }

    /**
     * Estado tecnico en TEXTO PLANO para el contexto de la IA (no rompe nunca: ante errores devuelve una frase).
     * Ej: - Conexion "Contreras Paola" (802.1x / 815, IP 192.168.41.108): estado=Online, modelo=HG6143D, RX=-19.2 dBm, ...
     */
    public function techStatusText(int $convId): string
    {
        $contact = $this->contactForConversation($convId);
        if (!$contact['customer_doc']) {
            return 'Sin cliente asociado (no se pudo consultar estado tecnico).';
        }
        return $this->techStatusForDoc((string) $contact['customer_doc']);
    }

    public function techStatusForDoc(string $doc, bool $refresh = false): string
    {
        return $this->techStatusDetail($doc, $refresh)['text'];
    }

    /**
     * Estado tecnico para la IA: 'text' (lo que lee la IA) y 'faults' (contrato => linea con FALLA DE FIBRA CONFIRMADA).
     * Las ordenes de servicio solo se crean para un contrato que aparece en 'faults'.
     */
    public function techStatusDetail(string $doc, bool $refresh = false): array
    {
        try {
            $p = $this->gr()->profile($doc, $refresh, !$refresh);
        } catch (\Throwable $e) {
            return ['text' => 'No se pudo consultar el estado tecnico de las conexiones: ' . $e->getMessage(), 'faults' => [], 'contracts' => []];
        }
        $olt = new \Chat\Integrations\OLTCloudAdapter();
        $st = [];
        if ($olt->isAvailable() && ($targets = \Chat\Integrations\OLTCloudAdapter::targetsFromProfile($p))) {
            try { $st = $olt->status($targets); } catch (\Throwable $e) { $st = []; }
        }
        $lines = [];
        $faults = [];
        $contracts = [];   // contrato => domicilio (solo los que tienen conexion)
        $multi = count($p['empresas'] ?? []) > 1;
        foreach ($p['contratos'] as $k) {
            $kid = (string) ($k['key'] ?? $k['id']);
            $emp = $multi ? ' de ' . $k['empresa'] : '';
            if ($k['conexiones']) {
                $contracts[$kid] = trim($k['domicilio'] . ', ' . $k['localidad'], ', ')
                    . (\Chat\Integrations\OLTCloudAdapter::isWiredContract($k) ? ' (cableado)' : '') . $emp;
            }
            if (!$k['conexiones']) {
                $lines[] = '- Contrato ' . $kid . $emp . ' (' . ($k['plan'][0] ?? $k['nombre'] ?: 'Contrato ' . $k['id']) . ', estado ' . ($k['estado'] ?: '-') . '): sin conexion tecnica registrada';
                continue;
            }
            $wired = \Chat\Integrations\OLTCloudAdapter::isWiredContract($k);
            foreach ($k['conexiones'] as $cx) {
                $name = $cx['aliases'][0] ?? ($cx['usuarios'][0] ?? 'contrato ' . $k['id']);
                $tipo = implode('/', array_column($cx['grupos'], 'tipo')) ?: 'conexion';
                $head = '- Conexion "' . $name . '" (' . $tipo . ', IP ' . ($cx['ips'][0] ?? '-') . ', ONU ' . ($wired ? 'no tiene' : ($cx['onus'][0] ?? '-')) . ($cx['nodos'] ? ', nodo ' . $cx['nodos'][0] : '') . ')'
                    . ($cx['estado'] ? ' [' . $cx['estado']['label'] . ']' : '') . ' - contrato ' . $kid . $emp . ' en ' . trim($k['domicilio'] . ', ' . $k['localidad'], ', ');
                if ($wired) {
                    $lines[] = $head . ': CONEXION CABLEADA (le llega un cable UTP desde el equipo del edificio): el cliente NO tiene fibra ni ONU en su casa. Trata el caso como cliente SIN informacion de ONU: no hay falla de fibra ni orden de servicio.';
                    continue;
                }
                $key = !empty($cx['onus']) ? 'sn:' . strtoupper($cx['onus'][0]) : (!empty($cx['aliases'][0]) ? 'alias:' . mb_strtolower($cx['aliases'][0]) : null);
                $o = $key ? ($st[$key] ?? null) : null;
                if (!$o || empty($o['found'])) {
                    // "Sin datos" NO es "sin servicio": el cliente puede estar navegando bien
                    $lines[] = $head . ': sin datos de ONU disponibles (no indica falla de servicio)';
                    continue;
                }
                $line = $head . ': estado=' . $o['status'] . ($o['model'] ? ', modelo=' . $o['model'] : '')
                    . (!empty($o['no_reading']) ? ', sin lectura de potencia (no indica falla)' : ', RX=' . ($o['device_rx'] ?? '-') . ' dBm, TX=' . ($o['device_tx'] ?? '-') . ' dBm, OLT_RX=' . ($o['olt_rx'] ?? '-') . ' dBm')
                    . ($o['temperature'] !== null ? ', temp=' . $o['temperature'] . '°C' : '') . ($o['olt'] ? ', OLT=' . $o['olt'] : '')
                    . (!empty($o['distance']) ? ', distancia=' . round((float) $o['distance']) . 'm' : '')
                    . (!empty($o['last_alarm']) ? ', ultima alarma=' . $o['last_alarm'] . (!empty($o['last_disconnection']) ? ' (' . $o['last_disconnection'] . ')' : '') : '')
                    . (($o['intermittency'] ?? null) === 'si' ? ', CON INTERMITENCIA' : '')
                    . (($o['signal_age_days'] ?? 0) >= 1 ? ', ultima medicion hace ' . $o['signal_age_days'] . ' dia(s)' : '')
                    . (!empty($o['fiber_fault']) ? ', FALLA DE FIBRA CONFIRMADA: ' . $o['fiber_fault'] : '');
                if (!empty($o['fiber_fault'])) {
                    $faults[$kid] = $line . (($o['by'] ?? 'sn') === 'alias' ? ' [ONU encontrada en OLT Cloud por el nombre "' . ($o['alias_used'] ?? '') . '"' . (!empty($o['serial']) ? ', serie ' . $o['serial'] : '') . ']' : '');
                }
                $lines[] = $line;
            }
        }
        return ['text' => $lines ? implode("\n", $lines) : 'El cliente no tiene conexiones tecnicas registradas en Gestion Real.', 'faults' => $faults, 'contracts' => $contracts];
    }

    /**
     * Resumen de la cuenta en TEXTO PLANO para la IA: estado, deuda, facturas vencidas, link de pago y estado de las conexiones.
     */
    public function accountTextForDoc(string $doc): string
    {
        try {
            $p = $this->gr()->profile($doc, false, true);
        } catch (\Throwable $e) {
            return 'No se pudo consultar la cuenta: ' . $e->getMessage();
        }
        $money = static fn (float $v) => '$' . number_format($v, 2, ',', '.');
        $multi = count($p['empresas'] ?? []) > 1;
        $l = ['Cliente: ' . $p['cliente']['name'] . ($multi
            ? ' (cliente de ' . implode(' y ', array_map(static fn ($e) => $e['name'] . ' nro. ' . ($e['number'] ?? $e['id']) . ', estado ' . ($e['status_label'] ?: '-'), $p['empresas'])) . ')'
            : ' (nro. ' . ($p['cliente']['number'] ?? $p['cliente']['id']) . ', estado ' . ($p['cliente']['status_label'] ?: '-') . ')')];
        foreach ($multi ? $p['cuentas'] : [$p['cuenta']] as $cu) {
            $pre = $multi ? $cu['empresa'] . ': ' : '';
            if ($cu['debt'] > 0.009) {
                $l[] = $pre . 'Deuda total: ' . $money($cu['debt']) . ($cu['overdue_qty'] > 0 ? ' (' . $cu['overdue_qty'] . ' factura(s) vencida(s))' : ' (sin facturas vencidas)');
                $link = $cu['pay_total']['mercadopago'] ?? $cu['pay_total']['siro'] ?? null;
                $l[] = $pre . ($link ? 'Link para pagar el saldo total: ' . $link : 'No hay link de pago disponible: puede pagar por los medios habituales o pedir ayuda a administracion.');
            } else {
                $l[] = $pre . 'No tiene deuda.';
            }
        }
        if ($multi) {
            $l[] = 'Son empresas distintas: cada una tiene su deuda y su link de pago. Si el cliente pregunta por "su deuda", decile la de cada una.';
        }
        $l[] = 'Debito automatico: ' . $p['cliente']['debito_automatico'];
        foreach ($p['contratos'] as $k) {
            $states = array_values(array_unique(array_filter(array_map(static fn ($c) => $c['estado']['label'] ?? null, $k['conexiones']))));
            $l[] = '- Contrato ' . ($k['key'] ?? $k['id']) . ($multi ? ' de ' . $k['empresa'] : '') . ' (' . ($k['plan'][0] ?? $k['nombre'] ?: 'sin plan') . ') en ' . trim($k['domicilio'] . ', ' . $k['localidad'], ', ')
                . ': contrato ' . ($k['estado'] ?: '-') . ($states ? ', conexion ' . implode('/', $states) : '');
        }
        return implode("\n", $l);
    }

    /**
     * Verificacion de titular para la IA.
     *  - phone: el telefono de WhatsApp coincide con uno registrado en Gestion Real (ultimos 6 digitos, admite 0/15 del formato local).
     * @return array{found:bool, customer?:array, phone_match?:bool}
     */
    public function lookupForAi(string $doc, string $phoneDigits): array
    {
        $doc = GestionRealClient::normalizeDoc($doc);
        if (!GestionRealClient::isValidDoc($doc)) {
            return ['found' => false, 'invalid' => true];
        }
        $c = $this->gr()->findByDocument($doc, false);
        if (!$c || $c['id'] === '') {
            return ['found' => false];
        }
        $wa = substr(preg_replace('/\D+/', '', $phoneDigits) ?? '', -6);
        $match = false;
        foreach ($c['phones'] ?? [] as $ph) {
            if (strlen($wa) === 6 && substr((string) $ph, -6) === $wa) {
                $match = true;
                break;
            }
        }
        return ['found' => true, 'customer' => $c, 'phone_match' => $match];
    }

    /** El nombre que escribio el cliente coincide con el del titular? (tolera tildes, orden, mayusculas y un error de tipeo por palabra). */
    public static function nameMatches(string $registered, string $given): bool
    {
        $norm = static function (string $s): array {
            $s = mb_strtolower($s, 'UTF-8');
            $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
            $w = preg_split('/[^a-z]+/', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            return array_values(array_filter($w, static fn ($x) => strlen($x) >= 3 && !in_array($x, ['del', 'las', 'los', 'etiqueta', 'nro', 'debito', 'srl', 'sas'], true)));
        };
        $reg = $norm($registered);
        $giv = array_values(array_unique($norm($given)));
        if (!$reg || !$giv) {
            return false;
        }
        $hits = 0;
        foreach ($giv as $g) {
            foreach ($reg as $r) {
                if ($g === $r || (strlen($g) >= 5 && levenshtein($g, $r) <= 1)) {
                    $hits++;
                    break;
                }
            }
        }
        // Nombre y apellido: al menos 2 palabras correctas (o 1 si el registro tiene una sola), y nada inventado de mas.
        $need = min(2, count($reg));
        return $hits >= $need && $hits >= count($giv) - 1;
    }

    /**
     * Ordenes de servicio abiertas (Pendiente o Confirmada) del cliente en todas sus empresas, consultadas en el momento.
     * Con $contractKey ("310625" o "2:310625"), solo las de ese contrato. Sin importar la antiguedad.
     */
    public function openOrders(string $doc, ?string $contractKey = null): array
    {
        return array_values(array_filter($this->gr()->history('orders', $doc, true), static fn ($o) =>
            in_array($o['estado'], ['PEND', 'CONF'], true) && ($contractKey === null || $contractKey === '' || (string) $o['contrato_key'] === $contractKey)));
    }

    public function openOrdersForDoc(string $doc): array
    {
        return $this->openOrders($doc);
    }

    /** idcustomer de la conversacion (para recibos, comprobantes y ordenes). */
    public function linkedCustomer(int $convId): array
    {
        $contact = $this->contactForConversation($convId);
        if (!$contact['customer_ref'] || !$contact['customer_doc']) {
            throw new ApiException('La conversacion no esta asociada a un cliente de Gestion Real.', 409);
        }
        return $contact;
    }

    public function apiError(GestionRealException $e): ApiException
    {
        Log::error('gestion_real', $e->getMessage());
        if ($e->httpStatus === 422) {
            return new ApiException($e->getMessage(), 422);
        }
        if ($e->httpStatus === 404) {
            return new ApiException($e->getMessage(), 404);
        }
        return new ApiException($e->getMessage(), 502, ['code' => 'gestion_real']);
    }

    // ------------------------------------------------------------------ internos

    private function requireAvailable(): void
    {
        if (!$this->available()) {
            throw new ApiException('Gestion Real no esta configurado (GR_CUIT y GR_SECRET en .env).', 503);
        }
    }

    private function contactForConversation(int $convId): array
    {
        $c = Db::one('SELECT ct.* FROM conversations c JOIN contacts ct ON ct.id = c.contact_id WHERE c.id = ?', [$convId]);
        if (!$c) {
            throw new ApiException('Conversacion no encontrada', 404);
        }
        return $c;
    }

    /** Documentos que el cliente escribio en los ultimos mensajes (para sugerir la asociacion al operador). */
    private function suggestions(int $convId): array
    {
        $rows = Db::all("SELECT body FROM messages WHERE conversation_id = ? AND direction = 'in' AND type = 'text' AND body IS NOT NULL ORDER BY id DESC LIMIT 15", [$convId]);
        $docs = [];
        foreach ($rows as $r) {
            foreach (self::detectDocuments((string) $r['body']) as $d) {
                $docs[$d] = true;
            }
        }
        return array_slice(array_map('strval', array_keys($docs)), 0, 3); // las claves numericas vuelven como int
    }

    private function otherContactsWithDoc(string $doc, ?int $exceptContactId): array
    {
        return array_map(
            static fn ($r) => ['phone' => $r['phone'], 'name' => $r['name'] ?: $r['push_name'], 'conversation_id' => $r['conv_id'] !== null ? (int) $r['conv_id'] : null],
            Db::all('SELECT ct.phone, ct.name, ct.push_name, c.id AS conv_id FROM contacts ct LEFT JOIN conversations c ON c.contact_id = ct.id WHERE ct.customer_doc = ? AND ct.id <> ? LIMIT 10', [$doc, $exceptContactId ?? 0])
        );
    }

    private function systemNote(int $convId, ?int $opId, string $text): void
    {
        Db::exec("INSERT INTO internal_notes (conversation_id, operator_id, kind, body) VALUES (?, ?, 'system', ?)", [$convId, $opId, $text]);
    }
}
