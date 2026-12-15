<?php
declare(strict_types=1);

/**
 * API de Gestion Real SIMULADA, solo para pruebas automaticas. Verifica la autenticacion exacta y la forma del cuerpo
 * segun la documentacion recibida. NO reemplaza la prueba contra la API real (ver docs/PRUEBAS.md).
 * Uso: GR_FAKE_LOG=/ruta/log.jsonl php -S 127.0.0.1:8084 tests/fake_gestionreal.php
 */
const CUIT = '30712345678';
const SECRET = 'testsecret';
const NO_CUIT = ['contrato', 'conexiones', 'recibos', 'cmpoficiales', 'ordenesdeservicio', 'new_os'];

$log = getenv('GR_FAKE_LOG') ?: sys_get_temp_dir() . '/fake_gr.jsonl';
$osFile = $log . '.os.json';
header('Content-Type: application/json');
if ($d = (int) getenv('FAKE_GR_DELAY_MS')) { usleep($d * 1000); }   // simula una API lenta
$out = static function (array $d, int $code = 200): void { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); };

if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== '/index.php' || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $out(['error' => 1, 'descripcion' => 'ruta'], 404);
    return;
}
$fecha = (new DateTimeImmutable('now', new DateTimeZone('America/Argentina/Buenos_Aires')))->format('Y-m-d');
$expected = 'Basic ' . base64_encode(CUIT . ':' . md5(CUIT . SECRET . $fecha));
$b = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
$action = (string) ($b['action'] ?? '');
file_put_contents($log, json_encode(['auth_ok' => ($_SERVER['HTTP_AUTHORIZATION'] ?? '') === $expected, 'ct' => $_SERVER['CONTENT_TYPE'] ?? '', 'body' => $b]) . "\n", FILE_APPEND);

if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== $expected) {
    $out(['error' => 1, 'status' => 'No autorizado'], 401);
    return;
}
if (in_array($action, NO_CUIT, true)) {
    if (isset($b['cuit']) || isset($b['fecha']) && $action !== 'new_os') {
        $out(['error' => 1, 'descripcion' => "$action no admite cuit ni fecha"]);
        return;
    }
} elseif (($b['cuit'] ?? '') !== CUIT || ($b['fecha'] ?? '') !== $fecha) {
    $out(['error' => 1, 'descripcion' => 'cuit/fecha faltantes o incorrectos']);
    return;
}

$orders = is_file($osFile) ? json_decode((string) file_get_contents($osFile), true) : null;
if (!is_array($orders)) {
    $orders = ['700' => ['estado' => 'CERR', 'cliente' => 1501, 'contrato' => 9001, 'grupo_id' => 3, 'confirmada_en' => '2026-10-02', 'cerrada' => '2026-10-03', 'creado' => '2026-10-01 10:00:00', 'observaciones' => 'Cambio de router']];
}

switch ($action) {
    case 'cliente':
        $doc = (string) ($b['nro_documento'] ?? '');
        $tipo = (int) ($b['tipo_documento'] ?? 0);
        if ($tipo !== (strlen($doc) === 11 ? 80 : 96)) {
            $out(['error' => 1, 'descripcion' => 'tipo_documento incorrecto']);
            return;
        }
        if ($doc === '99999999') { $out(['error' => 1, 'descripcion' => 'Error interno de prueba']); return; }
        if ($doc === '88888888') { $out(['error' => 'x'], 500); return; }
        if ($doc === '30123456') {
            $out(['error' => 0, 'clientes' => [[
                'idcustomer' => 1501, 'customer_number' => 4242, 'name' => 'PEREZ JUAN', 'address' => 'Calle 15 Nro 1234', 'city' => '', 'phone' => '02302-15 444555', 'phone_mobile' => '',
                'a_status' => 'Activo', 'debito_automatico' => 'NO', 'company_id' => 'velonet-sa-30712345678',
                'contratos' => [
                    ['id' => 9001, 'nombre' => 'Internet Hogar', 'domicilio' => 'Calle 15 Nro 1234', 'localidad' => 'General Pico', 'inicio' => '2023-05-10', 'baja' => '', 'periodicidad_detalle' => 'Mensual', 'autorenovable' => 1],
                    ['id' => 9002, 'nombre' => 'Internet Campo', 'domicilio' => 'Ruta 1 km 5', 'localidad' => 'Dorila', 'inicio' => '2020-01-01', 'baja' => '2024-02-01', 'periodicidad_detalle' => 'Mensual', 'autorenovable' => 0],
                ],
                'cuentas' => ['debt' => '15000.50', 'duedebt' => '15000.50', 'noduedebt' => '', 'invoices_qty' => '1',
                    'payments_url_saldos' => ['MercadoPago' => 'https://pagos.example/saldo-mp', 'Siro' => 'https://pagos.example/saldo-siro', 'PagoFacil' => 'https://pagos.example/saldo-pf', 'Macro' => 'javascript:alert(1)'],
                    'invoices' => [
                    ['tipo' => 'B', 'sucursal' => '0004', 'numero' => '00001234', 'fecha' => '01-10-2026', 'fecha_vto' => '10-10-2026', 'importe' => '15000.50', 'saldo' => '15000.50', 'url_pdf' => 'https://gr.example/f/1234.pdf', 'cupon_pdf' => 'https://gr.example/c/1234.pdf', 'payments_url' => ['MercadoPago' => 'https://mpago.la/abc', 'Siro' => 'https://siro.example/x']],
                    ['tipo' => 'B', 'sucursal' => '0004', 'numero' => '00001100', 'fecha' => '2026-09-01', 'fecha_vto' => '2026-09-10', 'importe' => '14000', 'saldo' => '0', 'url_pdf' => 'javascript:alert(1)', 'payments_url' => []],
                ]],
            ]]]);
            return;
        }
        if ($doc === '27178200432') {   // caso real: conexion sin serie y nombre con errores ("Claudiia ... Etiqueta Nro")
            $out(['error' => 0, 'clientes' => [['idcustomer' => 113520, 'customer_number' => 113520, 'name' => 'Diaz Claudia Beatriz DEBITO', 'address' => 'Calle 7 Nro 315 esq 2', 'city' => 'General Pico', 'a_status' => 'Activo',
                'contratos' => [['id' => 314235, 'nombre' => 'Contrato modelo', 'domicilio' => 'Calle 7 Nro 315 esq 2', 'localidad' => 'General Pico', 'inicio' => '2026-01-10', 'baja' => '']],
                'cuentas' => ['debt' => 0, 'invoices_qty' => 0, 'invoices' => []]]]]);
            return;
        }
        if ($doc === '22333444') {   // sus contratos no devuelven conexiones por contrato_id: solo por cliente
            $out(['error' => 0, 'clientes' => [['idcustomer' => 55, 'customer_number' => 5555, 'name' => 'RESPALDO ANA', 'address' => 'Calle 9 100', 'city' => 'General Pico', 'a_status' => 'Activo',
                'contratos' => [['id' => 9100, 'nombre' => 'Hogar', 'domicilio' => 'Calle 9 100', 'localidad' => 'General Pico', 'inicio' => '2025-01-01', 'baja' => '']],
                'cuentas' => ['debt' => '9000', 'invoices_qty' => '1', 'invoices' => [['tipo' => 'FB', 'sucursal' => '00013', 'numero' => '000076306', 'fecha' => '01-12-2026', 'fecha_vto' => '15-12-2099',
                    'importe' => 9000, 'saldo' => 9000, 'payments_url' => ['MercadoPago' => 'https://pagos.example/fact-mp']]]]]]]);
            return;
        }
        if ($doc === '27444555') {   // fibra cortada (para la orden de servicio de la IA)
            $out(['error' => 0, 'clientes' => [['idcustomer' => 66, 'customer_number' => 6666, 'name' => 'FIBRA ROTA', 'address' => 'Calle 1 1', 'city' => 'General Pico', 'a_status' => 'Activo',
                'contratos' => [['id' => 9200, 'nombre' => 'Hogar', 'domicilio' => 'Calle 1 1', 'localidad' => 'General Pico', 'inicio' => '2025-01-01', 'baja' => '']],
                'cuentas' => ['debt' => 0, 'invoices_qty' => 0, 'invoices' => []]]]]);
            return;
        }
        if ($doc === '20301234567') {
            $out(['error' => '0', 'clientes' => [['idcustomer' => 77, 'customer_number' => 77, 'name' => 'ACME SRL', 'address' => 'Av. San Martin 100', 'city' => 'Santa Rosa', 'a_status' => 'Moroso', 'company_id' => 'x-30712345678', 'contratos' => [], 'cuentas' => ['debt' => 0, 'invoices_qty' => 0, 'invoices' => []]]]]);
            return;
        }
        $out(['error' => 0, 'clientes' => []]);
        return;

    case 'contrato':
        $id = (string) ($b['contrato_id'] ?? '');
        $out(['contratos' => $id === '9001'
            ? [['estado' => 'Vigente', 'cargos' => [['item' => 'Internet 300 Mb'], ['item' => 'IPTV Basico']]]]
            : [['estado' => 'Baja', 'cargos' => [['item' => 'Internet 10 Mb']]]]]);
        return;

    case 'conexiones':
        if (isset($b['contrato_id'])) {   // por contrato: la respuesta no repite contrato_id
            if ((string) $b['contrato_id'] === '314235') {
                $out(['conexiones' => [['radius' => [], 'ochoquince' => [['ip' => '192.168.43.21', 'nombre' => 'Diaz Claudiia Beatriz Etiqueta Nro 3452640']], 'queues_secret' => [], 'iptv' => []]]]);
                return;
            }
            $out(['conexiones' => (string) $b['contrato_id'] === '9001' ? [[
                'radius' => [['username' => 'jperez', 'password' => 'SECRETO-RADIUS', 'framed_ip_address' => '100.64.1.20', 'nas' => 'BRAS-1', 'estado' => 'Bloqueado']],
                'ochoquince' => [['ip' => '100.64.1.20', 'nombre' => 'PEREZ JUAN', 'ONU' => 'FHTT9857d5e0']],
                'queues_secret' => [['name' => 'q-jperez', 'target' => '100.64.1.20/32', 'secret' => 'SECRETO-PPPOE', 'max_limit' => '300M/300M']],
                'iptv' => [['mac' => 'aa:bb:cc:dd:ee:ff', 'paquete' => 'Basico']],
            ]] : []]);
            return;
        }
        if ((string) ($b['cliente_id'] ?? '') === '6666') {
            $out(['conexiones' => [['contrato_id' => 9200, 'radius' => [['username' => 'frota', 'framed_ip_address' => '100.64.9.10']]]]]);
            return;
        }
        if ((string) ($b['cliente_id'] ?? '') === '5555') {
            $out(['conexiones' => [['contrato_id' => 9100, 'radius' => [['username' => 'aresp', 'framed_ip_address' => '100.64.9.9']]]]]);
            return;
        }
        if ((string) ($b['cliente_id'] ?? '') !== '4242') {
            $out(['conexiones' => []]);
            return;
        }
        $out(['conexiones' => [[
            'contrato_id' => 9001,
            'radius' => [['username' => 'jperez', 'password' => 'SECRETO-RADIUS', 'framed_ip_address' => '100.64.1.20', 'nas' => 'BRAS-1']],
            'ochoquince' => [],
            'queues_secret' => [['name' => 'q-jperez', 'target' => '100.64.1.20/32', 'secret' => 'SECRETO-PPPOE', 'max_limit' => '300M/300M']],
            'iptv' => [['mac' => 'aa:bb:cc:dd:ee:ff', 'paquete' => 'Basico']],
        ]]]);
        return;

    case 'recibos':
        $out(['recibos' => (string) ($b['cliente_id'] ?? '') === '1501' ? [
            'R-0001-0050' => ['fecha_recibo' => '2026-09-05', 'recaudador' => 'Mercado Pago', 'observaciones' => '', 'items' => ['1' => ['importe' => '10000'], '2' => ['importe' => '4000']]],
            'R-0001-0010' => ['fecha_recibo' => '2026-08-04', 'recaudador' => 'Caja', 'observaciones' => 'Efectivo', 'items' => ['1' => ['importe' => 13500]]],
        ] : []]);
        return;

    case 'cmpoficiales':
        $out(['cmpoficiales' => ['55' => ['tipo_comprobante' => ['valor' => 'FB'], 'sucursal' => '0004', 'numero_comprobante' => '00001234', 'importes' => ['total' => '15000.50'], 'fecha_emision' => '2026-10-01', 'fecha_servicio_pago' => '2026-10-01', 'fecha_servicio_hasta' => '2026-10-31']]]);
        return;

    case 'ordenesdeservicio':
        $out($orders);
        return;

    case 'new_os':
        foreach (['tipo' => 'CO', 'estado' => 'PEND', 'sucursal' => '4'] as $k => $v) {
            if (($b[$k] ?? null) !== $v) { $out(['error' => 1, 'descripcion' => "$k invalido"]); return; }
        }
        if (!preg_match('/^\d{2}-\d{2}-\d{2}$/', (string) ($b['fecha'] ?? '')) || empty($b['grupo_id']) || empty($b['cliente_id']) || empty($b['contrato_id'])) {
            $out(['error' => 1, 'descripcion' => 'datos incompletos']);
            return;
        }
        $obs = (string) ($b['observaciones'] ?? '');
        $new = ['estado' => 'PEND', 'cliente' => $b['cliente_id'], 'contrato' => $b['contrato_id'], 'grupo_id' => $b['grupo_id'], 'confirmada_en' => null, 'cerrada' => null, 'creado' => date('Y-m-d H:i:s'), 'observaciones' => $obs];
        if (str_contains($obs, 'GHOST')) {      // responde sin error pero no crea nada
            $out(['error' => 0]);
            return;
        }
        $id = (string) (max(array_map('intval', array_keys($orders))) + 1);
        $orders[$id] = $new;
        file_put_contents($osFile, json_encode($orders));
        $out(str_contains($obs, 'SILENT') ? ['error' => 0] : ['error' => 0, 'orden_id' => (int) $id]);
        return;

    case 'debauto_conf':
        $out(['debauto' => ['VISA' => 'Visa credito'], 'cant' => 1]);
        return;
}
$out(['error' => 1, 'descripcion' => 'action desconocida']);
