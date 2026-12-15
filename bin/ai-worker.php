<?php
declare(strict_types=1);

/**
 * Responde con IA los mensajes pendientes. Pensado para correr como servicio (systemd), uno por instalacion:
 *   php bin/ai-worker.php          bucle continuo
 *   php bin/ai-worker.php --once   una pasada y termina (lo usa el cron como respaldo)
 * Con varios servidores puede correr en todos: cada conversacion la toma uno solo.
 * Se reinicia solo cada hora (systemd lo vuelve a levantar) para no acumular memoria.
 *
 * Consumo de la base (TiDB cobra por consulta): el servicio NO consulta la base cada segundo.
 *  - Cuando entra un mensaje, el webhook deja un aviso local (storage/ai-wake) y el servicio lo ve en menos de 1 s.
 *  - Con una sola consulta liviana sabe cuando vence la proxima pendiente y vuelve a mirar recien ahi.
 *  - Sin avisos, revisa la base cada AI_IDLE_CHECK_SECONDS (por defecto 15) por si algun aviso se perdio.
 *  - Configuracion: se relee con cada aviso (guardar en Administracion > IA tambien avisa) y una vez por minuto.
 *  - Mantenimiento de cortes y "latido" del servicio: una vez por minuto.
 */
require __DIR__ . '/../src/bootstrap.php';

use Chat\Core\Config;
use Chat\Core\Log;
use Chat\Services\Ai\AiService;
use Chat\Services\Ai\AiSettings;
use Chat\Services\Ai\OutageService;
use Chat\Services\Ai\Wake;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$svc = new AiService();
if (in_array('--once', $argv, true)) {
    try {
        AiService::heartbeat();
        $svc->runDue(10);
    } catch (\Throwable $e) {
        Log::error('ai-worker', $e->getMessage());
        exit(1);
    }
    exit(0);
}

$stop = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT] as $sig) {
        pcntl_signal($sig, static function () use (&$stop) { $stop = true; });
    }
}

$idle = max(5, (int) Config::get('AI_IDLE_CHECK_SECONDS', '15'));
$started = time();
$minute = 0;          // ultima vez que se hizo lo de "una vez por minuto"
$nextCheck = 0;       // cuando volver a mirar la base
$wake = Wake::read();
$misses = 0;          // vueltas seguidas con algo "vencido" que no se pudo responder (evita insistir cada segundo)

while (!$stop && time() - $started < 3600) {
    $now = time();
    try {
        if ($now - $minute >= 60) {
            AiService::heartbeat();
            AiSettings::all(true);
            (new OutageService())->maintenance();
            $minute = $now;
        }
        $w = Wake::read();
        if ($w !== $wake) {
            $wake = $w;
            AiSettings::all(true); // por si el aviso es un cambio de configuracion desde el panel
            $nextCheck = 0;
            $misses = 0;
        }
        if ($now >= $nextCheck) {
            // Primero la consulta liviana; el trabajo completo solo si hay algo vencido.
            $due = $svc->nextDue();
            $n = 0;
            if ($due === 0) {
                $n = $svc->runDue(10, false);
                if ($n > 0) {
                    echo gmdate('c') . " respondidas: $n\n";
                    $misses = 0;
                }
                $due = $svc->nextDue();
            }
            if ($due === null) {
                $nextCheck = $now + $idle;
                $misses = 0;
            } elseif ($due > 0) {
                $nextCheck = $now + min($due, $idle);
            } else {
                // Algo pendiente que ya deberia salir (por ejemplo, la esta respondiendo otro servidor): reintento escalonado.
                $misses = $n > 0 ? 0 : $misses + 1;
                $nextCheck = $now + min($idle, $misses === 0 ? 1 : 2 ** min($misses, 4));
            }
        }
    } catch (\Throwable $e) {
        Log::error('ai-worker', $e->getMessage());
        $nextCheck = time() + 5; // base caida u otro problema: no saturar el log
    }
    sleep(1);
}
