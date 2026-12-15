<?php
declare(strict_types=1);

/**
 * PRUEBA DE CARGA del chat. Tres modos:
 *
 *  1) CARGA (desde cualquier maquina con PHP + curl; mejor una distinta al servidor para no robarle CPU):
 *       php bin/stress-test.php --config stress.json
 *     Simula, para cada instalacion (un numero de WhatsApp / un ISP), mensajes ENTRANTES de abonados (webhook de
 *     Evolution) y operadores con el chat abierto (las mismas consultas que hace el panel). Sube el ritmo por escalones
 *     y se detiene en el primero que falla. NUNCA envia mensajes por WhatsApp.
 *
 *  2) INFORME (en el servidor, dentro de la carpeta de cada instalacion; usa su .env):
 *       php bin/stress-test.php --report
 *     Cuantos mensajes de prueba se procesaron, cuantos quedaron pendientes o con error y con cuanta demora.
 *
 *  3) LIMPIEZA (en el servidor, dentro de cada instalacion):
 *       php bin/stress-test.php --cleanup
 *     Borra todo lo generado por la prueba: contactos 54999..., sus conversaciones, mensajes y eventos STRESS-.
 *
 * Los abonados simulados usan telefonos 54999XXXXXXXX (no existen en Argentina) y mensajes con id STRESS-...
 * Los textos no contienen numeros de documento, asi que no disparan consultas a Gestion Real.
 */

$opt = getopt('', ['config:', 'report', 'cleanup', 'since:', 'yes', 'no-stop', 'auto:', 'steps:', 'seconds:', 'operators:']);

if (isset($opt['report']) || isset($opt['cleanup'])) {
    require __DIR__ . '/../src/bootstrap.php';
    serverMode(isset($opt['cleanup']), isset($opt['yes']), $opt['since'] ?? null);
    exit(0);
}
$auto = null;
if (!empty($opt['auto'])) {
    // MODO AUTOMATICO (en el servidor, dentro de la instalacion): todo en un comando.
    require __DIR__ . '/../src/bootstrap.php';
    $auto = autoSetup((string) $opt['auto'], $opt);
    $cfg = $auto['cfg'];
} elseif (empty($opt['config'])) {
    fwrite(STDERR, "Uso:\n  php bin/stress-test.php --auto https://URL-DEL-CHAT   (todo automatico, en el servidor)\n  php bin/stress-test.php --config stress.json   (carga)\n  php bin/stress-test.php --report              (informe, en el servidor)\n  php bin/stress-test.php --cleanup             (limpieza, en el servidor)\n\nEjemplo de stress.json en docs/PRUEBA-DE-CARGA.md\n");
    exit(1);
} else {
    $cfg = json_decode((string) @file_get_contents($opt['config']), true);
}

// ======================================================================= CARGA
if (!is_array($cfg) || empty($cfg['targets'])) {
    fwrite(STDERR, "No se pudo leer {$opt['config']} o no tiene \"targets\".\n");
    exit(1);
}
$steps = $cfg['steps'] ?? [1, 2, 5, 10, 20, 40];               // mensajes entrantes por segundo, POR instalacion
$stepSeconds = (int) ($cfg['step_seconds'] ?? 60);
$opsPer = (int) ($cfg['operators_per_target'] ?? 5);
$subs = max(10, (int) ($cfg['subscribers'] ?? 2000));
$maxConc = (int) ($cfg['max_concurrency'] ?? 300);
$timeout = (int) ($cfg['timeout_seconds'] ?? 15);
$limits = ($cfg['limits'] ?? []) + ['error_pct' => 1.0, 'webhook_p95_ms' => 1000, 'panel_p95_ms' => 1500];
$verify = (bool) ($cfg['verify_tls'] ?? true);

$targets = [];
foreach ($cfg['targets'] as $i => $t) {
    foreach (['name', 'url', 'webhook_token', 'instance'] as $k) {
        if (empty($t[$k])) { fwrite(STDERR, "targets[$i]: falta \"$k\"\n"); exit(1); }
    }
    $t['url'] = rtrim($t['url'], '/');
    $t['idx'] = $i;
    $t['sessions'] = [];
    if ($opsPer > 0 && !empty($t['operator_email']) && !empty($t['operator_password'])) {
        echo "Login de operadores en {$t['name']}... ";
        for ($o = 0; $o < $opsPer; $o++) {
            $jar = tempnam(sys_get_temp_dir(), 'stress');
            if (!login($t['url'], $t['operator_email'], $t['operator_password'], $jar, $verify)) {
                fwrite(STDERR, "\nNo se pudo iniciar sesion en {$t['url']} con {$t['operator_email']}\n");
                exit(1);
            }
            $t['sessions'][] = ['jar' => $jar, 'next' => 0.0, 'conv' => null, 'tick' => 0];
        }
        echo "ok ($opsPer)\n";
    }
    $targets[] = $t;
}
$nOps = array_sum(array_map(static fn ($t) => count($t['sessions']), $targets));
printf("\nInstalaciones: %d | abonados simulados por instalacion: %d | operadores con el chat abierto: %d en total\n", count($targets), $subs, $nOps);
printf("Escalones (mensajes entrantes/seg por instalacion): %s, %d s cada uno\n", implode(', ', $steps), $stepSeconds);
printf("Limites: errores < %.1f%%, webhook p95 < %d ms, panel p95 < %d ms\n\n", $limits['error_pct'], $limits['webhook_p95_ms'], $limits['panel_p95_ms']);
printf("%-10s %-10s %-8s %-8s %-8s %-10s %-10s %-10s %-10s %s\n", 'msg/s c/u', 'msg/s tot', 'enviad.', 'errores', 'atras.', 'wh p50', 'wh p95', 'panel p95', 'panel/s', 'resultado');

$run = 'STRESS-' . date('Ymd-His') . '-';
$seq = 0;
$results = [];
foreach ($steps as $rate) {
    $r = runStep($targets, (float) $rate, $stepSeconds, $subs, $maxConc, $timeout, $verify, $run, $seq);
    $whP95 = pct($r['wh_ms'], 95);
    $paP95 = pct($r['panel_ms'], 95);
    $errPct = $r['sent'] ? 100 * $r['err'] / $r['sent'] : 0;
    $ok = $errPct < $limits['error_pct'] && $whP95 < $limits['webhook_p95_ms'] && ($r['panel_n'] === 0 || $paP95 < $limits['panel_p95_ms']) && $r['late'] === 0;
    printf("%-10s %-10s %-8d %-8s %-8d %-10s %-10s %-10s %-10s %s\n", $rate, $rate * count($targets), $r['sent'], $r['err'] . sprintf(' %.1f%%', $errPct), $r['late'],
        ms(pct($r['wh_ms'], 50)), ms($whP95), $r['panel_n'] ? ms($paP95) : '-', $r['panel_n'] ? sprintf('%.1f', $r['panel_n'] / $stepSeconds) : '-', $ok ? 'OK' : 'NO AGUANTA');
    if ($r['codes']) {
        echo '           errores: ' . implode(', ', array_map(static fn ($c, $n) => "$c x$n", array_keys($r['codes']), $r['codes'])) . "\n";
    }
    $results[] = ['rate' => $rate, 'ok' => $ok];
    if (!$ok && !isset($opt['no-stop'])) {
        break;
    }
}
$good = array_filter($results, static fn ($x) => $x['ok']);
$last = $good ? max(array_column($good, 'rate')) : 0;
echo "\n";
echo $last
    ? sprintf("Aguanta hasta %s mensajes entrantes/seg por instalacion (%s/seg en total, ~%s mensajes/hora) con %d operadores conectados.\n", $last, $last * count($targets), number_format($last * count($targets) * 3600, 0, ',', '.'), $nOps)
    : "No aguanto ni el primer escalon: revisa los errores de arriba.\n";
foreach ($targets as $t) { foreach ($t['sessions'] as $s) { @unlink($s['jar']); } }
if ($auto) {
    autoFinish($auto, (float) $last, count($targets));
    exit(0);
}
echo "Ahora, en el servidor, en cada instalacion: php bin/stress-test.php --report   (verifica que se hayan PROCESADO)\n";
echo "Y al terminar:                              php bin/stress-test.php --cleanup\n";

// ----------------------------------------------------------------------- funciones de carga

function runStep(array &$targets, float $rate, int $seconds, int $subs, int $maxConc, int $timeout, bool $verify, string $run, int &$seq): array
{
    $mh = curl_multi_init();
    curl_multi_setopt($mh, CURLMOPT_PIPELINING, CURLPIPE_NOTHING);
    $live = [];
    $r = ['sent' => 0, 'err' => 0, 'late' => 0, 'wh_ms' => [], 'panel_ms' => [], 'panel_n' => 0, 'codes' => []];
    $t0 = microtime(true);
    $end = $t0 + $seconds;
    $interval = 1 / max(0.01, $rate);
    $nextMsg = array_fill(0, count($targets), $t0);
    foreach ($targets as &$t) { foreach ($t['sessions'] as $k => &$s) { $s['next'] = $t0 + $k * 0.3; } unset($s); } unset($t);

    while (true) {
        $now = microtime(true);
        if ($now < $end) {
            // Mensajes entrantes (webhook) a ritmo fijo por instalacion
            foreach ($targets as $ti => $t) {
                while ($nextMsg[$ti] <= $now) {
                    $nextMsg[$ti] += $interval;
                    if (count($live) >= $maxConc) { $r['late']++; continue; }   // el servidor no da abasto: se acumulan pedidos
                    $phone = sprintf('54999%02d%06d', $t['idx'], random_int(1, $subs));
                    $id = $run . (++$seq);
                    $payload = ['event' => 'messages.upsert', 'instance' => $t['instance'], 'data' => [
                        'key' => ['remoteJid' => $phone . '@s.whatsapp.net', 'fromMe' => false, 'id' => $id],
                        'pushName' => 'Prueba de carga', 'message' => ['conversation' => 'Mensaje de prueba de carga, sin servicio desde hace un rato'],
                        'messageType' => 'conversation', 'messageTimestamp' => time()]];
                    $ch = req($t['url'] . '/webhook.php?token=' . rawurlencode($t['webhook_token']), json_encode($payload), null, $timeout, $verify);
                    $live[(int) $ch] = [$ch, 'wh', null];
                    curl_multi_add_handle($mh, $ch);
                    $r['sent']++;
                }
                // Operadores: lista cada 4 s, conversacion abierta cada 2,5 s, "viendo" cada 12 s (como el panel)
                foreach ($targets[$ti]['sessions'] as $si => $s) {
                    if ($s['next'] > $now || count($live) >= $maxConc) { continue; }
                    $s['tick']++;
                    $url = $s['conv'] && $s['tick'] % 3 !== 0
                        ? $t['url'] . '/api/conversations/' . $s['conv'] . '/poll?after=0&since=' . rawurlencode(gmdate('Y-m-d H:i:s', time() - 5)) . '&note_after=0'
                        : $t['url'] . '/api/conversations?filter=all';
                    $ch = req($url, null, $s['jar'], $timeout, $verify);
                    $live[(int) $ch] = [$ch, 'panel', [$ti, $si, !str_contains($url, '/poll')]];
                    curl_multi_add_handle($mh, $ch);
                    $s['next'] = $now + 1.4;   // ~0,7 consultas/seg por operador
                    $targets[$ti]['sessions'][$si] = $s;
                }
            }
        } elseif (!$live) {
            break;
        }
        curl_multi_exec($mh, $running);
        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle'];
            [$_, $kind, $meta] = $live[(int) $ch];
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $ms = curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000;
            $bad = $info['result'] !== CURLE_OK || $code < 200 || $code >= 300;
            if ($kind === 'wh') {
                $r['wh_ms'][] = $ms;
                if ($bad) { $r['err']++; $key = $info['result'] !== CURLE_OK ? 'timeout/conexion' : 'HTTP ' . $code; $r['codes'][$key] = ($r['codes'][$key] ?? 0) + 1; }
            } else {
                $r['panel_ms'][] = $ms;
                $r['panel_n']++;
                if ($bad) { $key = 'panel ' . ($info['result'] !== CURLE_OK ? 'timeout' : 'HTTP ' . $code); $r['codes'][$key] = ($r['codes'][$key] ?? 0) + 1; }
                elseif ($meta[2]) {   // de la lista se toma una conversacion de prueba para "abrirla"
                    $j = json_decode((string) curl_multi_getcontent($ch), true);
                    foreach ($j['items'] ?? [] as $it) {
                        if (str_starts_with((string) ($it['phone'] ?? ''), '54999')) { $targets[$meta[0]]['sessions'][$meta[1]]['conv'] = $it['id']; break; }
                    }
                }
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            unset($live[(int) $ch]);
        }
        if ($running) { curl_multi_select($mh, 0.005); } else { usleep(2000); }
    }
    curl_multi_close($mh);
    return $r;
}

function req(string $url, ?string $body, ?string $jar, int $timeout, bool $verify)
{
    $ch = curl_init($url);
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_SSL_VERIFYPEER => $verify, CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json']];
    if ($body !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = $body; }
    if ($jar) { $o[CURLOPT_COOKIEFILE] = $jar; }
    curl_setopt_array($ch, $o);
    return $ch;
}

function login(string $base, string $email, string $pass, string $jar, bool $verify): bool
{
    $ch = curl_init($base . '/login.php');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_SSL_VERIFYPEER => $verify, CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0, CURLOPT_TIMEOUT => 15]);
    $html = (string) curl_exec($ch);
    curl_close($ch);
    if (!preg_match('/name="csrf" value="([^"]+)"/', $html, $m)) { return false; }
    $ch = curl_init($base . '/login.php');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['csrf' => html_entity_decode($m[1]), 'email' => $email, 'password' => $pass]),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_SSL_VERIFYPEER => $verify, CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0, CURLOPT_TIMEOUT => 15]);
    curl_exec($ch);
    curl_close($ch);
    $ch = curl_init($base . '/api/me');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $jar, CURLOPT_SSL_VERIFYPEER => $verify, CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0, CURLOPT_TIMEOUT => 15]);
    curl_exec($ch);
    $ok = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
    curl_close($ch);
    return $ok;
}

function pct(array $a, int $p): float
{
    if (!$a) { return 0.0; }
    sort($a);
    return $a[(int) min(count($a) - 1, floor(count($a) * $p / 100))];
}

function ms(float $v): string { return $v >= 1000 ? sprintf('%.1f s', $v / 1000) : sprintf('%d ms', $v); }

// ======================================================================= INFORME / LIMPIEZA (en el servidor)

function serverMode(bool $cleanup, bool $yes, ?string $since): void
{
    $db = \Chat\Core\Db::class;
    if ($cleanup) {
        $n = (int) $db::val("SELECT COUNT(*) FROM contacts WHERE phone LIKE '54999%'");
        $e = (int) $db::val("SELECT COUNT(*) FROM webhook_events WHERE payload LIKE '%\"STRESS-%'");
        echo "Se van a borrar $n contactos de prueba (54999...) con sus conversaciones y mensajes, y $e eventos de webhook de prueba.\n";
        if (!$yes) {
            echo "Confirmar? Escribi SI: ";
            if (trim((string) fgets(STDIN)) !== 'SI') { echo "Cancelado.\n"; return; }
        }
        do { $d = $db::exec("DELETE FROM contacts WHERE phone LIKE '54999%' LIMIT 500"); } while ($d > 0);
        do { $d = $db::exec("DELETE FROM webhook_events WHERE payload LIKE '%\"STRESS-%' LIMIT 1000"); } while ($d > 0);
        $o = $db::exec("DELETE FROM operators WHERE email LIKE 'prueba-carga-%@prueba.invalid'");
        echo "Listo." . ($o ? " Tambien se borraron $o operadores temporales de pruebas anteriores." : '') . "\n";
        return;
    }
    $where = "payload LIKE '%\"STRESS-%'" . ($since ? ' AND created_at >= ' . \Chat\Core\Db::pdo()->quote($since) : '');
    $rows = $db::all("SELECT status, COUNT(*) n, AVG(TIMESTAMPDIFF(SECOND, created_at, processed_at)) avg_lag, MAX(TIMESTAMPDIFF(SECOND, created_at, processed_at)) max_lag FROM webhook_events WHERE $where GROUP BY status");
    if (!$rows) { echo "No hay eventos de prueba en esta instalacion.\n"; return; }
    $total = array_sum(array_column($rows, 'n'));
    echo "Eventos de prueba recibidos: $total\n";
    foreach ($rows as $r) {
        printf("  %-10s %6d%s\n", $r['status'], $r['n'], $r['status'] === 'processed' ? sprintf('   demora promedio %.1f s, maxima %d s', $r['avg_lag'], $r['max_lag']) : '');
    }
    $msgs = (int) $db::val("SELECT COUNT(*) FROM messages WHERE wa_message_id LIKE 'STRESS-%'");
    $convs = (int) $db::val("SELECT COUNT(*) FROM conversations c JOIN contacts ct ON ct.id = c.contact_id WHERE ct.phone LIKE '54999%'");
    echo "Mensajes guardados: $msgs | conversaciones de prueba: $convs\n";
    $pend = (int) $db::val("SELECT COUNT(*) FROM webhook_events WHERE $where AND status IN ('received','failed')");
    echo $pend ? "ATENCION: $pend eventos sin procesar (el cron bin/process-events.php los reintenta). Si no bajan, el servidor no dio abasto.\n" : "Todos los eventos se procesaron.\n";
    $err = $db::all("SELECT error, COUNT(*) n FROM webhook_events WHERE $where AND status = 'failed' GROUP BY error ORDER BY n DESC LIMIT 5");
    foreach ($err as $x) { echo "  error: {$x['error']} (x{$x['n']})\n"; }
}

// ======================================================================= MODO AUTOMATICO

/** Arma todo desde el .env de esta instalacion y crea un operador temporal (se borra siempre al terminar). */
function autoSetup(string $url, array $opt): array
{
    $db = \Chat\Core\Db::class;
    $cfgGet = [\Chat\Core\Config::class, 'get'];
    $url = rtrim(trim($url), '/');
    if (!preg_match('~^https?://[^/\s]+~i', $url)) {
        fwrite(STDERR, "La URL tiene que ser la del chat, por ejemplo: https://chat.tudominio.com\n");
        exit(1);
    }
    $token = $cfgGet('WEBHOOK_TOKEN');
    $instance = $cfgGet('EVOLUTION_INSTANCE');
    if (!$token || !$instance) {
        fwrite(STDERR, "Falta WEBHOOK_TOKEN o EVOLUTION_INSTANCE en el .env de esta instalacion. Corre el comando dentro de la carpeta del chat.\n");
        exit(1);
    }
    $steps = array_values(array_filter(array_map('floatval', explode(',', (string) ($opt['steps'] ?? '1,2,5,10,20,40'))), static fn ($x) => $x > 0));
    $seconds = max(10, (int) ($opt['seconds'] ?? 60));
    $ops = max(0, (int) ($opt['operators'] ?? 8));

    $email = 'prueba-carga-' . bin2hex(random_bytes(3)) . '@prueba.invalid';
    $pass = bin2hex(random_bytes(16));
    $since = (string) $db::val('SELECT NOW()');
    $state = (object) ['email' => $email, 'done' => false, 'since' => $since];

    // Pase lo que pase (error, Ctrl+C, se corta el SSH): borrar el operador temporal y los datos de prueba.
    register_shutdown_function(static function () use ($state, $db) {
        try {
            $db::exec('DELETE FROM operators WHERE email = ?', [$state->email]);
            $db::exec('DELETE FROM login_attempts WHERE email = ?', [$state->email]);
            if (!$state->done) {
                echo "\nLimpiando los datos de prueba...\n";
                do { $d = $db::exec("DELETE FROM contacts WHERE phone LIKE '54999%' LIMIT 500"); } while ($d > 0);
                do { $d = $db::exec("DELETE FROM webhook_events WHERE payload LIKE '%\"STRESS-%' LIMIT 1000"); } while ($d > 0);
                echo "Listo, no quedo nada de la prueba.\n";
            }
        } catch (\Throwable $e) {
            fwrite(STDERR, "No se pudo limpiar automaticamente: corre  php bin/stress-test.php --cleanup\n");
        }
    });
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM, SIGHUP] as $sig) {
            pcntl_signal($sig, static function () { echo "\nPrueba cancelada.\n"; exit(130); });
        }
    }

    $db::exec("INSERT INTO operators (name, email, password_hash, role) VALUES (?,?,?, 'operator')",
        ['Prueba de carga (temporal)', $email, password_hash($pass, PASSWORD_DEFAULT)]);

    echo "PRUEBA DE CARGA AUTOMATICA contra $url\n";
    echo "- Simula abonados escribiendo y $ops operadores con el chat abierto. NO envia mensajes por WhatsApp.\n";
    echo "- Escalones: " . implode(', ', $steps) . " mensajes/seg, $seconds s cada uno (maximo ~" . ceil(count($steps) * $seconds / 60) . " min).\n";
    echo "- Al terminar (o si la cancelas con Ctrl+C) se borra todo: operador temporal, chats y mensajes de prueba.\n";
    echo "- Hacela fuera del horario de atencion: los operadores conectados ven aparecer los chats de prueba.\n\n";
    echo "Empieza en 10 segundos (Ctrl+C para cancelar)...\n";
    sleep(10);

    return [
        'state' => $state,
        'cfg' => [
            'targets' => [['name' => 'chat', 'url' => $url, 'webhook_token' => $token, 'instance' => $instance,
                'operator_email' => $email, 'operator_password' => $pass]],
            'steps' => $steps, 'step_seconds' => $seconds, 'operators_per_target' => $ops, 'subscribers' => 2000,
        ],
    ];
}

function autoFinish(array $auto, float $last, int $nTargets): void
{
    $db = \Chat\Core\Db::class;
    $state = $auto['state'];
    $where = "payload LIKE '%\"STRESS-%' AND created_at >= " . \Chat\Core\Db::pdo()->quote($state->since);
    echo "\nEsperando que el servidor termine de procesar los mensajes recibidos";
    $t0 = time();
    while (time() - $t0 < 180) {
        $pend = (int) $db::val("SELECT COUNT(*) FROM webhook_events WHERE $where AND status = 'received'");
        if ($pend === 0) { break; }
        echo '.';
        sleep(3);
    }
    echo "\n\n";
    serverMode(false, true, $state->since);
    echo "\n";
    serverMode(true, true, null);
    $state->done = true;

    echo "\n================ CONCLUSION ================\n";
    $maxStep = max($auto['cfg']['steps']);
    if ($last > 0 && $last >= $maxStep && $maxStep < 40) {
        echo "Paso todos los escalones (hasta $last mensajes/seg): el limite esta mas arriba. Para encontrarlo: --steps 10,20,40,60\n";
    } elseif ($last <= 0) {
        echo "No aguanto ni el escalon mas bajo. Mandame la tabla de arriba.\n";
    } elseif ($last >= 40) {
        echo "Aguanta 40 mensajes/seg o mas: alcanza para los 4 ISP en pleno corte masivo (se necesitan ~32/seg en total).\n";
    } elseif ($last >= 10) {
        echo "Aguanta $last mensajes/seg. Alcanza para 1 ISP con mucho margen; para 4 ISP en corte masivo hacen falta ~32/seg en total.\n";
    } else {
        echo "Aguanta $last mensajes/seg. Para un corte masivo de 1 ISP se recomienda al menos 10/seg: hay que ajustar el servidor.\n";
    }
    echo "Si el informe de arriba dice que quedaron eventos sin procesar, el limite real es menor que el de la tabla.\n";
}
