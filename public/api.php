<?php
declare(strict_types=1);

/** API interna JSON para la interfaz web. Ruta: /api/<recurso> (ver .htaccess / vhost). */
require __DIR__ . '/../src/bootstrap.php';

use Chat\Core\ApiException;
use Chat\Core\Auth;
use Chat\Core\Db;
use Chat\Core\Http;
use Chat\Core\Log;
use Chat\Integrations\EvolutionAdapter;
use Chat\Integrations\EvolutionException;
use Chat\Integrations\GestionReal\GestionRealException;
use Chat\Services\ChatService;
use Chat\Services\CustomerService;
use Chat\Services\MediaStore;
use Chat\Services\Ai\AiService;
use Chat\Services\Ai\AiSettings;
use Chat\Services\Ai\KnowledgeBase;
use Chat\Services\Ai\OutageService;

Http::securityHeaders();
Auth::start();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = trim((string) ($_GET['r'] ?? ''), '/');
$seg = $path === '' ? [] : explode('/', $path);
$res = $seg[0] ?? '';

try {
    // "Hay novedades?" de la pantalla (cada 3 s por pestaña abierta): solo la sesion + una consulta liviana.
    if ($res === 'sync' && $method === 'GET') {
        if (Auth::uid() <= 0) {
            Http::error('No autenticado', 401);
        }
        $since = (string) ($_GET['since'] ?? '');
        Http::json((new ChatService())->sync(preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $since) ? $since : null, (int) ($_GET['conv'] ?? 0)));
    }
    $me = Auth::require();
    if ($method !== 'GET' && $method !== 'HEAD') {
        Auth::checkCsrf();
    }
    $chat = new ChatService();
    $in = $method === 'GET' ? $_GET : Http::body();
    $isAdmin = $me['role'] === 'admin';
    $isSup = in_array($me['role'], ['admin', 'supervisor'], true);

    // -------- sesion
    if ($res === 'me' && $method === 'GET') {
        Http::json(['user' => $me, 'csrf' => Auth::csrf()]);
    }
    if ($res === 'logout' && $method === 'POST') {
        Auth::logout();
        Http::json(['ok' => true]);
    }

    // -------- conversaciones
    if ($res === 'conversations') {
        if (count($seg) === 1 && $method === 'GET') {
            Http::json($chat->listConversations($me, $_GET));
        }
        $id = (int) ($seg[1] ?? 0);
        $sub = $seg[2] ?? '';
        if ($id <= 0) {
            throw new ApiException('Conversacion invalida', 404);
        }
        if ($sub === '' && $method === 'GET') {
            $chat->conversationOrFail($id);
            Http::json([
                'conversation' => $chat->getConversation($me, $id),
                'messages' => $chat->messages($id, null, 40),
                'notes' => $chat->notes($id),
                'now' => gmdate('Y-m-d H:i:s', time() - 2),
            ]);
        }
        $chat->conversationOrFail($id);

        if ($sub === 'messages' && $method === 'GET') {
            Http::json($chat->messages($id, !empty($_GET['before']) ? (int) $_GET['before'] : null, 40));
        }
        if ($sub === 'messages' && $method === 'POST') {
            $file = isset($_FILES['file']) && is_array($_FILES['file']) && ($_FILES['file']['error'] ?? 4) !== UPLOAD_ERR_NO_FILE ? $_FILES['file'] : null;
            $msg = $chat->sendMessage(
                $me, $id, (string) ($in['text'] ?? ''), $file,
                !empty($in['reply_to']) ? (int) $in['reply_to'] : null,
                !empty($in['force'])
            );
            Http::json(['message' => $msg], 201);
        }
        if ($sub === 'poll' && $method === 'GET') {
            $data = $chat->poll($id, (int) ($_GET['after'] ?? 0), preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) ($_GET['since'] ?? '')) ? $_GET['since'] : gmdate('Y-m-d H:i:s', time() - 10), (int) ($_GET['note_after'] ?? 0));
            $data['conversation'] = $chat->getConversation($me, $id);
            Http::json($data);
        }
        if ($sub === 'notes' && $method === 'POST') {
            Http::json(['note' => $chat->addNote($me, $id, (string) ($in['body'] ?? ''))], 201);
        }
        if ($sub === 'status' && $method === 'POST') {
            $chat->setStatus($me, $id, (string) ($in['status'] ?? ''));
            Http::json(['conversation' => $chat->getConversation($me, $id), 'notes' => $chat->notes($id, (int) ($in['note_after'] ?? PHP_INT_MAX))]);
        }
        if ($sub === 'assign' && $method === 'POST') {
            $target = array_key_exists('operator_id', $in) && $in['operator_id'] !== '' && $in['operator_id'] !== null ? (int) $in['operator_id'] : null;
            $dept = array_key_exists('department_id', $in) && $in['department_id'] !== '' && $in['department_id'] !== null ? (int) $in['department_id'] : null;
            $chat->assign($me, $id, $target, $dept);
            Http::json(['conversation' => $chat->getConversation($me, $id)]);
        }
        if ($sub === 'read' && $method === 'POST') {
            $chat->markRead($id);
            Http::json(['ok' => true]);
        }
        if ($sub === 'viewing' && $method === 'POST') {
            $chat->setViewing($me, $id, !isset($in['on']) || (bool) $in['on']);
            Http::json(['ok' => true]);
        }
        if ($sub === 'contact' && $method === 'POST') {
            $chat->updateContact($me, $id, $in);
            Http::json(['conversation' => $chat->getConversation($me, $id)]);
        }
        if ($sub === 'tags' && $method === 'POST') {
            $chat->setTags($me, $id, is_array($in['tag_ids'] ?? null) ? $in['tag_ids'] : []);
            Http::json(['conversation' => $chat->getConversation($me, $id)]);
        }
        if ($sub === 'ai' && $method === 'POST') {
            AiService::setActive($me, $id, !empty($in['active']));
            Http::json(['conversation' => $chat->getConversation($me, $id), 'notes' => $chat->notes($id, (int) ($in['note_after'] ?? PHP_INT_MAX))]);
        }
        if ($sub === 'customer') {
            customerRoutes($id, $seg[3] ?? '', $method, $in, $me, $chat);
        }
    }

    // -------- mensajes
    if ($res === 'messages' && ($seg[2] ?? '') === 'retry' && $method === 'POST') {
        Http::json(['message' => $chat->retryMessage($me, (int) $seg[1])]);
    }
    if ($res === 'media' && $method === 'GET') {
        $m = Db::one('SELECT media_path, media_mime, media_name, type FROM messages WHERE id = ?', [(int) ($seg[1] ?? 0)]);
        if (!$m || !$m['media_path'] || !MediaStore::exists($m['media_path'])) {
            Http::error('Archivo no encontrado', 404);
        }
        serveFile((string) $m['media_path'], (string) $m['media_mime'], (string) ($m['media_name'] ?: 'archivo'), (string) $m['type']);
    }

    // -------- WhatsApp / catalogos
    if ($res === 'whatsapp' && ($seg[1] ?? '') === 'status' && $method === 'GET') {
        $out = ['configured' => true, 'state' => 'unknown', 'error' => null];
        try {
            $evo = EvolutionAdapter::fromConfig();
            $out['state'] = $evo->connectionState()['state'];
            $out['instance'] = $evo->instance();
            if ($isAdmin && $out['state'] === 'open' && !empty($_GET['detail'])) {
                try {
                    $out['profile'] = $evo->profile();
                } catch (EvolutionException $e) {
                    $out['profile'] = null; // el perfil es solo informativo
                }
            }
        } catch (EvolutionException $e) {
            $out['error'] = $e->getMessage();
            $out['configured'] = !str_contains($e->getMessage(), 'no configurada');
        }
        Http::json($out);
    }
    if ($res === 'whatsapp' && in_array($seg[1] ?? '', ['qr', 'connect', 'logout', 'restart'], true)) {
        if (!$isAdmin) {
            throw new ApiException('Solo administradores', 403);
        }
        whatsappConnectionRoutes($seg[1], $method, $in, $me);
    }
    if ($res === 'operators' && $method === 'GET') {
        Http::json(['items' => Db::all('SELECT id, name, email, role, department_id, is_active FROM operators ORDER BY name')]);
    }
    if ($res === 'departments' && $method === 'GET') {
        Http::json(['items' => Db::all('SELECT id, name, panel_view FROM departments ORDER BY name')]);
    }
    if ($res === 'tags' && $method === 'GET') {
        Http::json(['items' => Db::all('SELECT id, name, color FROM tags ORDER BY name')]);
    }
    if ($res === 'quick-replies' && $method === 'GET') {
        Http::json(['items' => Db::all('SELECT id, shortcut, title, body FROM quick_replies ORDER BY shortcut')]);
    }
    if ($res === 'integrations' && $method === 'GET') {
        Http::json([
            'items' => array_map(static fn ($a) => ['key' => $a->key(), 'label' => $a->label(), 'available' => $a->isAvailable()],
                [new \Chat\Integrations\GestionRealAdapter(), new \Chat\Integrations\OLTCloudAdapter()]),
            'gestion_real' => ['service_orders' => ($grm = new \Chat\Integrations\GestionRealMulti())->hasServiceOrders(), 'auto_link' => \Chat\Core\Config::get('GR_AUTO_LINK') === '1',
                'empresas' => array_values(array_map(static fn ($a) => ['base' => $a->base(), 'name' => $a->name()], $grm->adapters()))],
            'ai' => ['active' => AiSettings::active(), 'configured' => \Chat\Integrations\Ai\LlmClient::isConfigured()],
        ]);
    }

    // -------- administracion
    if ($res === 'admin') {
        adminRoutes($seg, $method, $in, $me, $isAdmin, $isSup);
    }

    throw new ApiException('Ruta no encontrada', 404);
} catch (ApiException $e) {
    Http::error($e->getMessage(), $e->status, $e->extra);
} catch (\Throwable $e) {
    Log::error('api', $e->getMessage(), ['path' => $path, 'method' => $method]);
    // Columna o tabla inexistente: se copiaron archivos nuevos sin actualizar la base.
    if ($e instanceof \PDOException && in_array((string) $e->getCode(), ['42S22', '42S02'], true)) {
        Http::error('La base de datos no esta actualizada: ejecuta "php bin/migrate.php" en el servidor.', 500, ['code' => 'migration_pending']);
    }
    Http::error('Error interno del servidor', 500);
}

/**
 * Cliente de Gestion Real asociado a la conversacion:
 *   GET  conversations/{id}/customer[?refresh=1]   ficha (cliente, cuenta, contratos, conexiones) o sugerencias si no esta asociada
 *   POST conversations/{id}/customer/search {doc}  vista previa por DNI/CUIT (no asocia)
 *   POST conversations/{id}/customer/link {doc}    asocia (verificado por operador)
 *   POST conversations/{id}/customer/unlink
 *   GET  conversations/{id}/customer/payments | invoices | orders   (bajo demanda)
 *   POST conversations/{id}/customer/orders {contrato_id, observaciones}   crea una orden de servicio verificada
 */
function customerRoutes(int $convId, string $action, string $method, array $in, array $me, ChatService $chat): never
{
    $svc = new CustomerService();
    $refresh = !empty($in['refresh']);
    $view = CustomerService::viewFor($me, isset($in['view']) ? (string) $in['view'] : null);
    try {
        if ($action === '' && $method === 'GET') {
            // stale=1: devuelve al instante lo ultimo guardado (aunque tenga mas de GR_CACHE_TTL); el panel pide la version fresca aparte.
            Http::json($svc->panel($convId, $refresh, $view, !empty($in['stale'])) + ['can_switch_view' => CustomerService::canSwitchView($me)]);
        }
        if ($action === 'search' && $method === 'POST') {
            Http::json($svc->search((string) ($in['doc'] ?? '')));
        }
        if ($action === 'link' && $method === 'POST') {
            $svc->link($convId, (string) ($in['doc'] ?? ''), 'operator', $me);
            Http::json(['conversation' => $chat->getConversation($me, $convId), 'customer' => $svc->panel($convId, false, $view) + ['can_switch_view' => CustomerService::canSwitchView($me)]]);
        }
        if ($action === 'unlink' && $method === 'POST') {
            $svc->unlink($convId, $me);
            Http::json(['conversation' => $chat->getConversation($me, $convId), 'customer' => $svc->panel($convId, false, $view) + ['can_switch_view' => CustomerService::canSwitchView($me)]]);
        }
        if ($action === 'onu' && $method === 'GET') {
            // Estado de las ONU de las conexiones del cliente (OLT Cloud). Los SN salen de la ficha de Gestion Real,
            // nunca del navegador: no se puede consultar cualquier equipo.
            if ($view === 'billing') {
                throw new ApiException('Tu departamento no tiene acceso a los datos tecnicos.', 403);
            }
            $olt = new \Chat\Integrations\OLTCloudAdapter();
            if (!$olt->isAvailable()) {
                Http::json(['available' => false, 'items' => []]);
            }
            $contact = $svc->linkedCustomer($convId);
            $targets = \Chat\Integrations\OLTCloudAdapter::targetsFromProfile($svc->gr()->profile((string) $contact['customer_doc'], false, true));   // todas las empresas
            Http::json(['available' => true, 'items' => $targets ? $olt->status($targets, $refresh) : (object) []]);
        }
        if (in_array($action, ['payments', 'invoices'], true) && $view === 'support') {
            throw new ApiException('Tu departamento no tiene acceso a pagos ni comprobantes.', 403);
        }
        if (in_array($action, ['payments', 'invoices', 'orders'], true) && $method === 'GET') {
            // De todas las empresas donde esta el cliente (cada item dice de cual, si hay varias).
            Http::json(['items' => $svc->gr()->history($action, (string) $svc->linkedCustomer($convId)['customer_doc'], $refresh)]);
        }
        if ($action === 'orders' && $method === 'POST') {
            $contact = $svc->linkedCustomer($convId);
            $contrato = trim((string) ($in['contrato_id'] ?? ''));
            $obs = trim((string) ($in['observaciones'] ?? ''));
            if ($contrato === '' || !preg_match('/^(\d:)?[\w-]{1,32}$/', $contrato)) {
                throw new ApiException('Elegi el contrato de la orden.');
            }
            if ($obs === '' || mb_strlen($obs) > 1000) {
                throw new ApiException('Escribi el motivo de la orden (hasta 1000 caracteres).');
            }
            $doc = (string) $contact['customer_doc'];
            $r = $svc->gr()->createServiceOrder($doc, $contrato, $obs);
            Db::exec("INSERT INTO internal_notes (conversation_id, operator_id, kind, body) VALUES (?, ?, 'system', ?)",
                [$convId, $me['id'], $me['name'] . ' creo la orden de servicio #' . $r['order_id'] . ' (contrato ' . $contrato . ($svc->gr()->isMulti() ? ', ' . $r['empresa'] : '') . '): ' . mb_substr($obs, 0, 300)]);
            Log::audit((int) $me['id'], 'service_order_create', 'conversation', $convId, 'os=' . $r['order_id'] . ' contrato=' . $contrato . ' via=' . $r['confirmed_by']);
            Http::json(['order_id' => $r['order_id'], 'confirmed_by' => $r['confirmed_by'], 'items' => $svc->gr()->history('orders', $doc, true)], 201);
        }
    } catch (GestionRealException $e) {
        throw $svc->apiError($e);
    }
    throw new ApiException('Ruta no encontrada', 404);
}

/**
 * Vinculacion del telefono (solo administradores). El navegador nunca ve la apikey ni la URL de Evolution:
 *   GET  whatsapp/qr        sondeo: estado + QR vigente (no inicia nada si la instancia esta desconectada)
 *   POST whatsapp/connect   inicia la vinculacion: {number?} -> con numero devuelve codigo de vinculacion
 *   POST whatsapp/logout    desvincula el telefono
 *   POST whatsapp/restart   reinicia la conexion
 */
function whatsappConnectionRoutes(string $action, string $method, array $in, array $me): never
{
    try {
        $evo = EvolutionAdapter::fromConfig();
        $state = $evo->connectionState()['state'];
        if ($method === 'POST') {
            \Chat\Services\WhatsAppGuard::manualAction();   // vinculando o desvinculando a mano: el vigilante no se mete
        }

        if ($action === 'qr' && $method === 'GET') {
            $out = ['state' => $state, 'qr' => null, 'pairing_code' => null, 'count' => 0];
            if ($state === 'connecting') {
                $c = $evo->connect(); // en "connecting" Evolution devuelve el QR vigente sin reiniciar nada
                $out = ['state' => $c['state'] === 'open' ? 'open' : 'connecting', 'qr' => $c['qr'], 'pairing_code' => $c['pairing_code'], 'count' => $c['count']];
            }
            Http::json($out);
        }

        if ($action === 'connect' && $method === 'POST') {
            if ($state === 'open') {
                Http::json(['state' => 'open', 'qr' => null, 'pairing_code' => null, 'count' => 0]);
            }
            $number = null;
            if (isset($in['number']) && $in['number'] !== '') {
                $number = \Chat\Core\Phone::digits((string) $in['number']);
                if (strlen($number) < 10 || strlen($number) > 15) {
                    throw new ApiException('Numero invalido: ingresalo con codigo de pais, solo digitos (ej: 5492302123456).');
                }
                if ($state === 'connecting') {
                    // Para generar un codigo hay que arrancar de cero: se descarta el intento de QR en curso.
                    try { $evo->logout(); } catch (EvolutionException $e) { $evo->restart(); }
                    usleep(1500000);
                }
            }
            $c = $evo->connect($number);
            // Evolution genera el codigo de vinculacion unos segundos despues: se vuelve a pedir (hasta ~8 s).
            for ($i = 0; $number !== null && $c['pairing_code'] === null && $c['state'] !== 'open' && $i < 4; $i++) {
                usleep(2000000);
                $c = $evo->connect($number);
            }
            Log::audit((int) $me['id'], 'whatsapp_connect', 'whatsapp', null, $number !== null ? 'codigo de vinculacion' : 'qr');
            Http::json(['state' => $c['state'], 'qr' => $c['qr'], 'pairing_code' => $c['pairing_code'], 'count' => $c['count']]);
        }

        if ($action === 'logout' && $method === 'POST') {
            $evo->logout();
            Log::audit((int) $me['id'], 'whatsapp_logout', 'whatsapp');
            Http::json(['ok' => true]);
        }

        if ($action === 'restart' && $method === 'POST') {
            $evo->restart();
            Log::audit((int) $me['id'], 'whatsapp_restart', 'whatsapp');
            Http::json(['ok' => true]);
        }
    } catch (EvolutionException $e) {
        $msg = $e->getMessage();
        $notFound = $e->httpStatus === 404 || str_contains($msg, 'does not exist');
        throw new ApiException($notFound ? 'La instancia no existe en Evolution API: crearla desde el Manager (ver docs/INSTALACION.md).' : $msg, $e->httpStatus >= 400 && $e->httpStatus < 500 ? 400 : 502, ['evolution_status' => $e->httpStatus]);
    }
    throw new ApiException('Ruta no encontrada', 404);
}

function adminRoutes(array $seg, string $method, array $in, array $me, bool $isAdmin, bool $isSup): never
{
    $kind = $seg[1] ?? '';
    $id = (int) ($seg[2] ?? 0);

    if ($kind === 'quick-replies') {
        if (!$isSup) { throw new ApiException('Sin permiso', 403); }
        if ($method === 'POST') {
            $short = strtolower(trim((string) ($in['shortcut'] ?? ''), " /\t"));
            $title = trim((string) ($in['title'] ?? ''));
            $body = trim((string) ($in['body'] ?? ''));
            if (!preg_match('/^[a-z0-9_-]{1,40}$/', $short) || $title === '' || $body === '') {
                throw new ApiException('Atajo (letras/numeros), titulo y texto son obligatorios.');
            }
            Db::exec('INSERT INTO quick_replies (shortcut, title, body, created_by) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE title = VALUES(title), body = VALUES(body)', [$short, mb_substr($title, 0, 120), mb_substr($body, 0, 4000), $me['id']]);
            Log::audit((int) $me['id'], 'quick_reply_save', 'quick_reply', null, $short);
            Http::json(['ok' => true], 201);
        }
        if ($method === 'DELETE' && $id > 0) {
            Db::exec('DELETE FROM quick_replies WHERE id = ?', [$id]);
            Log::audit((int) $me['id'], 'quick_reply_delete', 'quick_reply', $id);
            Http::json(['ok' => true]);
        }
    }

    if ($kind === 'ai') {
        aiRoutes(array_slice($seg, 2), $method, $in, $me, $isAdmin, $isSup);
    }
    if ($kind === 'reports') {
        if (!$isSup) { throw new ApiException('Sin permiso', 403); }
        $today = (new DateTimeImmutable('now', new DateTimeZone('America/Argentina/Buenos_Aires')))->format('Y-m-d');
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['from'] ?? '')) ? $_GET['from'] : date('Y-m-d', strtotime($today . ' -29 days'));
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['to'] ?? '')) ? $_GET['to'] : $today;
        $rep = \Chat\Services\Reports::build($from, $to);
        if (($seg[2] ?? '') === 'csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="reporte-chat-' . $from . '-a-' . $to . '.csv"');
            header('Cache-Control: no-store');
            echo \Chat\Services\Reports::csv($rep);
            exit;
        }
        Http::json($rep);
    }
    if ($kind === 'outages') {
        outageRoutes(array_slice($seg, 2), $method, $in, $me, $isAdmin, $isSup);
    }

    if (!$isAdmin) {
        throw new ApiException('Solo administradores', 403);
    }

    if ($kind === 'departments') {
        if ($method === 'POST' && $id === 0) {
            $name = trim((string) ($in['name'] ?? ''));
            if ($name === '') { throw new ApiException('Nombre obligatorio'); }
            $pv = (string) ($in['panel_view'] ?? 'full');
            Db::exec('INSERT IGNORE INTO departments (name, panel_view) VALUES (?, ?)', [mb_substr($name, 0, 100), isset(CustomerService::VIEWS[$pv]) ? $pv : 'full']);
            Log::audit((int) $me['id'], 'department_create', 'department', null, $name);
            Http::json(['ok' => true], 201);
        }
        if ($method === 'POST' && $id > 0) {
            $pv = (string) ($in['panel_view'] ?? '');
            if (!isset(CustomerService::VIEWS[$pv])) { throw new ApiException('Vista invalida'); }
            Db::exec('UPDATE departments SET panel_view = ? WHERE id = ?', [$pv, $id]);
            Log::audit((int) $me['id'], 'department_view', 'department', $id, $pv);
            Http::json(['ok' => true]);
        }
        if ($method === 'DELETE' && $id > 0) {
            Db::exec('DELETE FROM departments WHERE id = ?', [$id]);
            Log::audit((int) $me['id'], 'department_delete', 'department', $id);
            Http::json(['ok' => true]);
        }
    }

    if ($kind === 'tags') {
        if ($method === 'POST') {
            $name = trim((string) ($in['name'] ?? ''));
            $color = (string) ($in['color'] ?? '#6b7280');
            if ($name === '' || !preg_match('/^#[0-9a-fA-F]{6}$/', $color)) { throw new ApiException('Nombre y color (#rrggbb) obligatorios'); }
            Db::exec('INSERT INTO tags (name, color) VALUES (?, ?) ON DUPLICATE KEY UPDATE color = VALUES(color)', [mb_substr($name, 0, 60), $color]);
            Log::audit((int) $me['id'], 'tag_save', 'tag', null, $name);
            Http::json(['ok' => true], 201);
        }
        if ($method === 'DELETE' && $id > 0) {
            Db::exec('DELETE FROM tags WHERE id = ?', [$id]);
            Log::audit((int) $me['id'], 'tag_delete', 'tag', $id);
            Http::json(['ok' => true]);
        }
    }

    if ($kind === 'operators') {
        if ($method === 'POST' && $id === 0) {
            $name = trim((string) ($in['name'] ?? ''));
            $email = strtolower(trim((string) ($in['email'] ?? '')));
            $pass = (string) ($in['password'] ?? '');
            $role = (string) ($in['role'] ?? 'operator');
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pass) < 10 || !in_array($role, ['admin', 'supervisor', 'operator'], true)) {
                throw new ApiException('Nombre, email valido, contrasena (min. 10 caracteres) y rol son obligatorios.');
            }
            try {
                $newId = Db::insert('INSERT INTO operators (name, email, password_hash, role, department_id) VALUES (?,?,?,?,?)',
                    [mb_substr($name, 0, 120), $email, password_hash($pass, PASSWORD_DEFAULT), $role, !empty($in['department_id']) ? (int) $in['department_id'] : null]);
            } catch (\PDOException $e) {
                if (Db::isDuplicate($e)) { throw new ApiException('Ya existe un operador con ese email.', 409); }
                throw $e;
            }
            Log::audit((int) $me['id'], 'operator_create', 'operator', $newId, $email);
            Http::json(['ok' => true, 'id' => $newId], 201);
        }
        if ($method === 'POST' && $id > 0) {
            $target = Db::one('SELECT * FROM operators WHERE id = ?', [$id]);
            if (!$target) { throw new ApiException('Operador no encontrado', 404); }
            $role = isset($in['role']) ? (string) $in['role'] : $target['role'];
            $active = isset($in['is_active']) ? (int) (bool) $in['is_active'] : (int) $target['is_active'];
            if (!in_array($role, ['admin', 'supervisor', 'operator'], true)) { throw new ApiException('Rol invalido'); }
            if ($id === (int) $me['id'] && ($role !== 'admin' || !$active)) {
                throw new ApiException('No podes quitarte el rol de administrador ni desactivarte a vos mismo.');
            }
            Db::exec('UPDATE operators SET name = ?, role = ?, is_active = ?, department_id = ? WHERE id = ?',
                [mb_substr(trim((string) ($in['name'] ?? $target['name'])), 0, 120), $role, $active, array_key_exists('department_id', $in) ? ($in['department_id'] ? (int) $in['department_id'] : null) : $target['department_id'], $id]);
            if (!empty($in['password'])) {
                if (strlen((string) $in['password']) < 10) { throw new ApiException('La contrasena debe tener al menos 10 caracteres.'); }
                Db::exec('UPDATE operators SET password_hash = ? WHERE id = ?', [password_hash((string) $in['password'], PASSWORD_DEFAULT), $id]);
            }
            Log::audit((int) $me['id'], 'operator_update', 'operator', $id);
            Http::json(['ok' => true]);
        }
    }

    if ($kind === 'audit' && $method === 'GET') {
        Http::json(['items' => Db::all('SELECT a.id, a.action, a.entity, a.entity_id, a.details, a.ip, a.created_at, o.name AS operator FROM audit_log a LEFT JOIN operators o ON o.id = a.operator_id ORDER BY a.id DESC LIMIT 100')]);
    }
    if ($kind === 'health' && $method === 'GET') {
        Http::json(\Chat\Services\WhatsAppHealth::get(!empty($_GET['refresh'])));
    }
    if ($kind === 'errors' && $method === 'GET') {
        Http::json(['items' => Db::all('SELECT id, source, message, created_at FROM error_log ORDER BY id DESC LIMIT 100'),
            'webhooks_failed' => (int) Db::val("SELECT COUNT(*) FROM webhook_events WHERE status = 'failed'")]);
    }

    throw new ApiException('Ruta no encontrada', 404);
}

/**
 * Administracion > IA.
 *   GET  admin/ai                    configuracion + estado + consumo
 *   POST admin/ai                    guardar configuracion (solo administradores)
 *   GET  admin/ai/docs               documentos de la base de conocimiento
 *   POST admin/ai/docs               crear (JSON {title, content} o formulario con "file")
 *   GET  admin/ai/docs/{id}          ver
 *   POST admin/ai/docs/{id}          editar / activar / desactivar
 *   DELETE admin/ai/docs/{id}        eliminar
 *   POST admin/ai/test               consola de prueba
 */
function aiRoutes(array $seg, string $method, array $in, array $me, bool $isAdmin, bool $isSup): never
{
    if (!$isSup) {
        throw new ApiException('Sin permiso', 403);
    }
    $kind = $seg[0] ?? '';
    $id = (int) ($seg[1] ?? 0);
    if ($kind === '' && $method === 'GET') {
        $s = AiSettings::all(true);
        Http::json([
            'settings' => ['enabled' => $s['ai_enabled'] === '1', 'company' => $s['ai_company'], 'instructions' => $s['ai_instructions'], 'reasoning' => $s['ai_reasoning'],
                'dept_support' => $s['ai_dept_support'] !== '' ? (int) $s['ai_dept_support'] : null, 'dept_billing' => $s['ai_dept_billing'] !== '' ? (int) $s['ai_dept_billing'] : null,
                'dept_sales' => $s['ai_dept_sales'] !== '' ? (int) $s['ai_dept_sales'] : null,
                'human' => $s['ai_human'] !== '0', 'human_typos' => $s['ai_human_typos'] !== '0'],
            'hours' => \Chat\Services\Ai\BusinessHours::config(),
            'hours_open_now' => \Chat\Services\Ai\BusinessHours::isOpen(),
            'hours_closed_preview' => \Chat\Services\Ai\BusinessHours::closedMessage(),
            'status' => AiService::status(),
            'can_edit_settings' => $isAdmin,
        ]);
    }
    if ($kind === '' && $method === 'POST') {
        if (!$isAdmin) { throw new ApiException('Solo administradores', 403); }
        AiSettings::save($in);
        Log::audit((int) $me['id'], 'ai_settings', null, null, 'enabled=' . AiSettings::get('ai_enabled'));
        Http::json(['ok' => true]);
    }
    if ($kind === 'docs') {
        if ($id === 0 && $method === 'GET') {
            Http::json(['items' => KnowledgeBase::list(), 'inline_limit' => (int) \Chat\Core\Config::get('AI_KB_INLINE_CHARS', '15000')]);
        }
        if ($id === 0 && $method === 'POST') {
            $file = isset($_FILES['file']) && is_array($_FILES['file']) && ($_FILES['file']['error'] ?? 4) !== UPLOAD_ERR_NO_FILE ? $_FILES['file'] : null;
            $content = $file ? KnowledgeBase::textFromUpload($file) : (string) ($in['content'] ?? '');
            $title = trim((string) ($in['title'] ?? '')) ?: ($file ? pathinfo((string) $file['name'], PATHINFO_FILENAME) : '');
            $newId = KnowledgeBase::create($title, $content, $file ? (string) $file['name'] : null, (int) $me['id']);
            Log::audit((int) $me['id'], 'ai_doc_create', 'ai_document', $newId, $title);
            Http::json(['document' => KnowledgeBase::get($newId)], 201);
        }
        if ($id > 0 && $method === 'GET') {
            Http::json(['document' => KnowledgeBase::get($id)]);
        }
        if ($id > 0 && $method === 'POST') {
            KnowledgeBase::update($id, $in, (int) $me['id']);
            Log::audit((int) $me['id'], 'ai_doc_update', 'ai_document', $id, isset($in['is_active']) ? 'activo=' . (int) !empty($in['is_active']) : null);
            Http::json(['document' => KnowledgeBase::get($id)]);
        }
        if ($id > 0 && $method === 'DELETE') {
            $title = KnowledgeBase::get($id)['title'];
            KnowledgeBase::delete($id);
            Log::audit((int) $me['id'], 'ai_doc_delete', 'ai_document', $id, $title);
            Http::json(['ok' => true]);
        }
    }
    if ($kind === 'test' && $method === 'POST') {
        Http::json((new AiService())->test(is_array($in['history'] ?? null) ? $in['history'] : [], is_array($in['state'] ?? null) ? $in['state'] : [], (string) ($in['phone'] ?? '')));
    }
    throw new ApiException('Ruta no encontrada', 404);
}

/**
 * Administracion > Cortes.
 *   GET  admin/outages              activos, resueltos, ultimos mensajes del grupo interpretados
 *   POST admin/outages              cargar un corte a mano {zone, detail}
 *   POST admin/outages/{id}         editar {zone, detail} o cambiar estado {status: resolved|active}
 *   DELETE admin/outages/{id}       borrar
 *   GET  admin/outages/groups       grupos de WhatsApp del numero (para elegir el de cortes)
 *   POST admin/outages/group        elegir el grupo {jid} (solo administradores)
 */
function outageRoutes(array $seg, string $method, array $in, array $me, bool $isAdmin, bool $isSup): never
{
    if (!$isSup) {
        throw new ApiException('Sin permiso', 403);
    }
    $sub = $seg[0] ?? '';
    $id = ctype_digit($sub) ? (int) $sub : 0;
    if ($sub === '' && $method === 'GET') {
        Http::json(OutageService::adminList());
    }
    if ($sub === '' && $method === 'POST') {
        $newId = OutageService::create((string) ($in['zone'] ?? ''), (string) ($in['detail'] ?? ''), $me);
        Log::audit((int) $me['id'], 'outage_create', 'outage', $newId, (string) ($in['zone'] ?? ''));
        Http::json(['id' => $newId], 201);
    }
    if ($sub === 'groups' && $method === 'GET') {
        Http::json(OutageService::groups());
    }
    if ($sub === 'group' && $method === 'POST') {
        if (!$isAdmin) { throw new ApiException('Solo administradores', 403); }
        AiSettings::save(['outage_group' => (string) ($in['jid'] ?? '')]);
        Log::audit((int) $me['id'], 'outage_group', null, null, (string) ($in['jid'] ?? ''));
        Http::json(['ok' => true]);
    }
    if ($id > 0 && $method === 'POST') {
        (new OutageService())->update($id, $in, $me);
        Log::audit((int) $me['id'], 'outage_update', 'outage', $id, isset($in['status']) ? 'estado=' . $in['status'] : null);
        Http::json(['ok' => true]);
    }
    if ($id > 0 && $method === 'DELETE') {
        OutageService::delete($id);
        Log::audit((int) $me['id'], 'outage_delete', 'outage', $id, null);
        Http::json(['ok' => true]);
    }
    throw new ApiException('Ruta no encontrada', 404);
}

/** Sirve un archivo con cabeceras seguras y soporte de Range (necesario para audio/video en Safari). */
function serveFile(string $path, string $mime, string $name, string $type): never
{
    $inline = in_array($type, ['image', 'video', 'audio', 'sticker'], true) || $mime === 'application/pdf';
    $safeMime = preg_match('#^(image/(jpeg|png|webp|gif)|video/(mp4|3gpp|quicktime|webm)|audio/[a-z0-9.+-]+|application/pdf)$#', $mime) ? $mime : 'application/octet-stream';
    $size = MediaStore::size($path);
    $start = 0;
    $end = $size - 1;
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
        if ($m[1] !== '') { $start = (int) $m[1]; if ($m[2] !== '') { $end = min((int) $m[2], $end); } }
        elseif ($m[2] !== '') { $start = max(0, $size - (int) $m[2]); }
        if ($start > $end || $start >= $size) {
            header('Content-Range: bytes */' . $size);
            http_response_code(416);
            exit;
        }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }
    header('Content-Type: ' . $safeMime);
    header('Accept-Ranges: bytes');
    header('Content-Length: ' . ($end - $start + 1));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: sandbox; default-src 'none'");
    header('Cache-Control: private, max-age=86400');
    header('Content-Disposition: ' . ($inline && $safeMime !== 'application/octet-stream' ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode($name));
    MediaStore::streamRange($path, $start, $end);
    exit;
}
