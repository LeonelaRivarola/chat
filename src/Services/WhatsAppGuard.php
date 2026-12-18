<?php
declare(strict_types=1);

namespace Chat\Services;

use Chat\Core\Config;
use Chat\Core\Db;
use Chat\Core\Log;
use Chat\Integrations\EvolutionAdapter;

/**
 * Vigilante de la conexion de WhatsApp (lo corre bin/process-events.php cada minuto).
 *
 * WhatsApp corta la conexion de vez en cuando. Casi siempre Evolution reconecta solo, pero a veces queda "trabado":
 * dice estar conectado y cada envio falla con "Connection Closed". El vigilante:
 *  1. Detecta la caida: el estado no es "open" o hubo envios con "Connection Closed" en los ultimos minutos.
 *  2. Si sigue mal despues de 1 minuto, reinicia la conexion de la instancia (API de Evolution, sin tocar Docker).
 *     Como maximo cada 5 minutos y 4 veces por hora: si no alcanza (por ejemplo, cerraron la sesion desde el
 *     celular y hay que volver a vincular) avisa en "Estado y errores" y no insiste.
 *  3. Cuando la conexion vuelve, reenvia solos los mensajes que fallaron por la caida en los ultimos 15 minutos
 *     (mas viejos no: una respuesta fuera de contexto confunde mas de lo que ayuda).
 *
 * Consumo de la base: una consulta por minuto; solo cuando hubo una caida consulta los mensajes fallidos.
 */
final class WhatsAppGuard
{
    public const CLOSED_MARK = 'wa_send_closed_at';

    /** Se llama al fallar un envio: si fue por conexion cerrada, deja la marca para el vigilante. */
    public static function onSendError(string $error): void
    {
        if (!self::isConnectionError($error)) {
            return;
        }
        try {
            Db::exec('INSERT INTO app_state (k, v) VALUES (?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE v = UTC_TIMESTAMP()', [self::CLOSED_MARK]);
        } catch (\Throwable $e) {
            // la marca es solo una ayuda
        }
    }

    /** Alguien esta vinculando, desvinculando o reiniciando a mano: el vigilante no actua por 15 minutos. */
    public static function manualAction(): void
    {
        try {
            self::set('wa_manual_at', gmdate('Y-m-d H:i:s'));
            Db::exec("DELETE FROM app_state WHERE k IN ('wa_bad_since', 'wa_gave_up')");
        } catch (\Throwable $e) {
        }
    }

    public static function isConnectionError(string $error): bool
    {
        return (bool) preg_match('/Connection Closed|Connection Terminated|Precondition Required|not connected|Timed Out|428/i', $error);
    }

    /** @return array{state:string, action:string, resent:int} */
    public static function run(?EvolutionAdapter $wa = null, ?ChatService $chat = null): array
    {
        if (Config::get('WA_GUARD', '1') === '0') {
            return ['state' => '-', 'action' => 'desactivado', 'resent' => 0];
        }
        $wa ??= EvolutionAdapter::fromConfig();
        $st = [];
        foreach (Db::all("SELECT k, v FROM app_state WHERE k IN ('wa_send_closed_at', 'wa_bad_since', 'wa_restart_at', 'wa_restarts', 'wa_gave_up', 'wa_manual_at', 'wa_presence', 'wa_linked_at')") as $r) {
            $st[$r['k']] = (string) $r['v'];
        }
        $now = time();
        $ts = static fn (string $k) => isset($st[$k]) && $st[$k] !== '' ? (int) strtotime($st[$k] . ' UTC') : 0;

        try {
            $state = $wa->connectionState()['state'];
        } catch (\Throwable $e) {
            $state = 'error';   // Evolution no responde
        }
        self::trackLinked($state, $st['wa_linked_at'] ?? null);
        $closedAt = $ts('wa_send_closed_at');
        $restartAt = $ts('wa_restart_at');
        // "Trabado": envios fallando por conexion cerrada despues del ultimo reinicio, en los ultimos 3 minutos.
        $stuck = $closedAt > 0 && $closedAt > $restartAt && $now - $closedAt <= 180;
        $bad = $state !== 'open' || $stuck;

        if (!$bad) {
            if (isset($st['wa_bad_since']) || isset($st['wa_gave_up'])) {
                Db::exec("DELETE FROM app_state WHERE k IN ('wa_bad_since', 'wa_gave_up')");
            }
            // Conexion bien: reenviar lo que fallo por la caida (solo si hubo una hace poco).
            $resent = 0;
            if ($closedAt > 0) {
                if ($now - $closedAt <= 960) {
                    $resent = self::resendFailed($chat ?? new ChatService());
                }
                // Hecho: si algun reenvio vuelve a fallar por la conexion, la marca se pone de nuevo.
                Db::exec('DELETE FROM app_state WHERE k = ?', [self::CLOSED_MARK]);
            }
            self::syncPresence($wa, $st['wa_presence'] ?? '');
            return ['state' => $state, 'action' => 'ok', 'resent' => $resent];
        }

        if ($now - $ts('wa_manual_at') < 900) {
            return ['state' => $state, 'action' => 'manual', 'resent' => 0];   // vinculacion en curso desde el panel
        }
        $badSince = $ts('wa_bad_since');
        if ($badSince === 0) {
            self::set('wa_bad_since', gmdate('Y-m-d H:i:s', $now));
            return ['state' => $state, 'action' => 'esperando', 'resent' => 0];   // a veces reconecta solo: se espera 1 minuto
        }
        // "connecting" suele ser una reconexion en curso: se le da mas tiempo antes de reiniciar.
        if ($now - $badSince < ($state === 'connecting' && !$stuck ? 300 : 60)) {
            return ['state' => $state, 'action' => 'esperando', 'resent' => 0];
        }
        // Reinicios en la ultima hora (contador "n@hora_del_primero").
        [$n, $first] = array_map('intval', explode('@', ($st['wa_restarts'] ?? '') . '@0')) + [0, 0];
        if ($now - $first > 3600) {
            [$n, $first] = [0, $now];
        }
        if ($n >= 4) {
            if (empty($st['wa_gave_up'])) {
                self::set('wa_gave_up', '1');
                Log::error('whatsapp', 'WhatsApp sigue desconectado despues de 4 reinicios automaticos (estado: ' . $state . '). Revisa en "Vincular / administrar WhatsApp": puede que haya que volver a vincular el numero.');
            }
            return ['state' => $state, 'action' => 'sin reintentos', 'resent' => 0];
        }
        if ($now - $restartAt < 300) {
            return ['state' => $state, 'action' => 'esperando reinicio', 'resent' => 0];
        }
        try {
            $wa->restart();
            $msg = 'WhatsApp ' . ($stuck && $state === 'open' ? 'estaba trabado (los envios fallaban con "Connection Closed")' : 'estaba desconectado (estado: ' . $state . ')')
                . ': se reinicio la conexion automaticamente.';
        } catch (\Throwable $e) {
            $msg = 'WhatsApp desconectado (estado: ' . $state . ') y no se pudo reiniciar la conexion: ' . mb_substr($e->getMessage(), 0, 200);
        }
        Log::error('whatsapp', $msg);
        self::set('wa_restart_at', gmdate('Y-m-d H:i:s', $now));
        self::set('wa_restarts', ($n + 1) . '@' . $first);
        Db::exec("DELETE FROM app_state WHERE k IN ('wa_bad_since', 'wa_presence')");   // al reconectar se vuelve a fijar la presencia
        return ['state' => $state, 'action' => 'reiniciado', 'resent' => 0];
    }

    /**
     * La IA va a contestar (modo humano): la cuenta pasa a "en linea" (sin eso WhatsApp no muestra el "escribiendo...")
     * y queda asi entre 30 y 90 segundos despues; luego syncPresence la vuelve a desconectada si no es horario de atencion.
     */
    public static function goOnline(?EvolutionAdapter $wa = null): void
    {
        try {
            self::set('wa_online_until', gmdate('Y-m-d H:i:s', time() + random_int(30, 90)));
            if ((string) Db::val("SELECT v FROM app_state WHERE k = 'wa_presence'") === 'available') {
                return;
            }
            self::set('wa_presence', 'available');
            ($wa ?? EvolutionAdapter::fromConfig())->setPresence('available');
        } catch (\Throwable $e) {
            // cosmetico: nunca frena una respuesta
        }
    }

    /**
     * "En linea" en el horario de atencion (Administracion > IA > Horario) y mientras la IA esta contestando; el resto
     * del tiempo la cuenta figura desconectada, como una persona que no esta todo el dia con la app abierta.
     */
    private static function syncPresence(EvolutionAdapter $wa, string $current): void
    {
        try {
            $until = (string) (Db::val("SELECT v FROM app_state WHERE k = 'wa_online_until'") ?? '');
            $replying = $until !== '' && strtotime($until . ' UTC') > time();
            $hours = \Chat\Services\Ai\BusinessHours::config()['enabled'];
            if (!$hours && $until === '') {
                return;   // sin horario y sin modo humano: no se toca
            }
            $want = ($hours && \Chat\Services\Ai\BusinessHours::isOpen()) || $replying ? 'available' : 'unavailable';
            if ($want === $current) {
                return;
            }
            self::set('wa_presence', $want);   // se anota antes: si Evolution no lo soporta, no se insiste cada minuto
            $wa->setPresence($want);
        } catch (\Throwable $e) {
            // cosmetico: nunca frena al vigilante
        }
    }

    /** Reenvia los mensajes que fallaron por la caida en los ultimos 15 minutos. */
    private static function resendFailed(ChatService $chat): int
    {
        $ids = Db::all(
            "SELECT id, error FROM messages WHERE direction = 'out' AND status = 'failed' AND created_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE ORDER BY id LIMIT 30"
        );
        $n = 0;
        foreach ($ids as $r) {
            if (!self::isConnectionError((string) $r['error'])) {
                continue;   // fallo por otra cosa (numero invalido, archivo, etc.): eso lo ve una persona
            }
            if ($chat->resendFailed((int) $r['id'])) {
                $n++;
            }
        }
        if ($n > 0) {
            Log::error('whatsapp', "Conexion recuperada: se reenviaron solos $n mensaje(s) que habian fallado por la caida.");
        }
        return $n;
    }

    /**
     * Fecha de vinculacion del numero, para el "calentamiento" del medidor de salud: al desvincularse ("close") se
     * borra, y la primera vez que vuelve a "open" se anota la hora. Si el chat ya estaba conectado cuando se instalo
     * esta version, se anota "antes" (numero ya en uso, sin calentamiento).
     */
    private static function trackLinked(string $state, ?string $cur): void
    {
        try {
            if ($state === 'close' && $cur !== '') {
                self::set('wa_linked_at', '');
            } elseif ($state === 'open' && ($cur === null || $cur === '')) {
                self::set('wa_linked_at', $cur === null ? 'antes' : gmdate('Y-m-d H:i:s'));
            }
        } catch (\Throwable $e) {
        }
    }

    private static function set(string $k, string $v): void
    {
        Db::exec('INSERT INTO app_state (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]);
    }
}
