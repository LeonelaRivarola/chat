<?php
declare(strict_types=1);

namespace Chat\Services;

use Chat\Core\Config;
use Chat\Core\Db;
use Chat\Integrations\EvolutionAdapter;
use Chat\Services\Ai\BusinessHours;
use Chat\Services\Ai\HumanMode;

/**
 * Medidor de salud del numero de WhatsApp (Administracion > Estado y errores).
 *
 * Es una estimacion "a grosso modo" con lo que el chat ya guarda: WhatsApp no informa un puntaje real. Mira las
 * senales que se sabe que pesan en los bloqueos: caidas de la conexion, envios fallidos, mensajes que no llegan,
 * escribirle a gente que no escribio, mandar mucho mas de lo que se recibe, picos de volumen y, con el numero
 * recien vinculado, el "calentamiento" (empezar con poco volumen y subir de a poco durante 14 dias).
 *
 * Consumo de la base: solo se calcula al abrir la pantalla, y el resultado se guarda 10 minutos en
 * storage/wa-health.json. Las consultas recorren solo los mensajes de los ultimos 8 dias: el inicio se busca por la
 * clave primaria (busqueda binaria por id, ~20 lecturas de una fila), sin indices nuevos.
 */
final class WhatsAppHealth
{
    private const CACHE_SECONDS = 600;
    public const WARMUP_DAYS = 14;

    /** @return array<string,mixed> */
    public static function get(bool $refresh = false, ?EvolutionAdapter $wa = null): array
    {
        $file = self::file();
        if (!$refresh && is_file($file)) {
            $c = json_decode((string) @file_get_contents($file), true);
            if (is_array($c) && isset($c['at']) && time() - (int) $c['at'] < self::CACHE_SECONDS) {
                $c['cached'] = true;
                return $c;
            }
        }
        $r = self::compute($wa);
        $prev = is_file($file) ? (json_decode((string) @file_get_contents($file), true) ?: []) : [];
        $r['history'] = self::history($prev['history'] ?? [], $r['score']);
        @file_put_contents($file, json_encode($r, JSON_UNESCAPED_UNICODE), LOCK_EX);
        $r['cached'] = false;
        return $r;
    }

    /** Puntaje del dia (uno por dia, el ultimo calculado), ultimos 14 dias. */
    private static function history(array $h, int $score): array
    {
        $day = BusinessHours::now()->format('Y-m-d');
        $h = array_values(array_filter($h, static fn ($x) => is_array($x) && ($x['d'] ?? '') !== $day));
        $h[] = ['d' => $day, 's' => $score];
        return array_slice($h, -14);
    }

    private static function file(): string
    {
        return (defined('ROOT') ? ROOT : dirname(__DIR__, 2)) . '/storage/wa-health.json';
    }

    /** @return array<string,mixed> */
    public static function compute(?EvolutionAdapter $wa = null): array
    {
        $checks = [];
        $now = time();

        // ---- 1. Conexion
        try {
            $state = ($wa ?? EvolutionAdapter::fromConfig())->connectionState()['state'];
        } catch (\Throwable $e) {
            $state = 'error';
        }
        $restarts = (int) Db::val("SELECT COUNT(*) FROM error_log WHERE source = 'whatsapp' AND created_at > UTC_TIMESTAMP() - INTERVAL 24 HOUR AND message LIKE '%reinicio la conexion%'");
        $connLvl = $state === 'open' ? ($restarts >= 3 ? 'bad' : ($restarts >= 1 ? 'warn' : 'ok')) : ($state === 'connecting' ? 'warn' : 'bad');
        $stateTxt = ['open' => 'Conectado', 'connecting' => 'Conectando', 'close' => 'Desvinculado', 'error' => 'Evolution no responde'][$state] ?? $state;
        $checks[] = [
            'key' => 'conexion', 'label' => 'Conexion', 'level' => $connLvl,
            'value' => $stateTxt . ' · ' . $restarts . ' reinicio(s) automatico(s) en 24 h',
            'tip' => $state !== 'open'
                ? 'El numero no esta conectado. Si dice "Desvinculado", hay que volver a vincularlo desde "Vincular / administrar WhatsApp".'
                : ($restarts > 0 ? 'Las caidas seguidas pueden ser de WhatsApp limitando la cuenta. Si se repiten, baja el volumen de la IA por unos dias.' : ''),
        ];

        // ---- Mensajes de los ultimos 8 dias (por clave primaria, sin escanear toda la tabla)
        $from8 = self::idSince(8 * 86400);
        $rows = $from8 === null ? [] : Db::all(
            "SELECT id, conversation_id AS c, direction AS d, status AS s, is_ai AS ai, error AS e,
                    TIMESTAMPDIFF(SECOND, created_at, UTC_TIMESTAMP()) AS age
             FROM messages WHERE id >= ?",
            [$from8]
        );

        $out24 = 0; $in24 = 0; $failed24 = 0; $ai24 = 0;
        $perMin = []; $perHour = []; $perDay = array_fill(0, 7, 0);
        $ackKnown = 0; $notDelivered = 0; $anyAck = false;
        $conv = [];   // c => [in8, out7, firstOutId, firstOutAge, lastInId]
        foreach ($rows as $m) {
            $age = (int) $m['age'];
            $c = (int) $m['c'];
            $conv[$c] ??= ['in' => 0, 'out' => 0, 'fo' => 0, 'foAge' => 0, 'li' => 0];
            if ($m['d'] === 'in') {
                $conv[$c]['in']++;
                $conv[$c]['li'] = max($conv[$c]['li'], (int) $m['id']);
                if ($age < 86400) { $in24++; }
                continue;
            }
            // saliente
            if ($age < 7 * 86400) {
                $conv[$c]['out']++;
                if ($conv[$c]['fo'] === 0) { $conv[$c]['fo'] = (int) $m['id']; $conv[$c]['foAge'] = $age; }
                $perDay[intdiv($age, 86400)]++;
            }
            if ($age >= 86400) { continue; }
            $out24++;
            if ((int) $m['ai'] === 1) { $ai24++; }
            if ($m['s'] === 'failed') { $failed24++; continue; }
            $perMin[intdiv($age, 60)] = ($perMin[intdiv($age, 60)] ?? 0) + 1;
            $perHour[intdiv($age, 3600)] = ($perHour[intdiv($age, 3600)] ?? 0) + 1;
            if (in_array($m['s'], ['delivered', 'read'], true)) { $anyAck = true; }
            if ($age > 3600 && $m['s'] !== 'pending') {
                $ackKnown++;
                if ($m['s'] === 'sent') { $notDelivered++; }
            }
        }

        // ---- 2. Envios fallidos
        $failPct = $out24 > 0 ? $failed24 / $out24 * 100 : 0;
        $checks[] = [
            'key' => 'fallidos', 'label' => 'Envios fallidos (24 h)',
            'level' => $out24 < 5 ? 'ok' : ($failPct > 10 ? 'bad' : ($failPct > 3 ? 'warn' : 'ok')),
            'value' => $failed24 . ' de ' . $out24 . ' (' . self::pct($failPct) . ')',
            'tip' => $failPct > 3 && $out24 >= 5 ? 'Muchos envios fallando suelen ser caidas de la conexion o numeros mal cargados. Revisa "Ultimos errores".' : '',
        ];

        // ---- 3. Mensajes que no llegan (quedan con un solo tilde)
        $ndPct = $ackKnown > 0 ? $notDelivered / $ackKnown * 100 : 0;
        $checks[] = $anyAck && $ackKnown >= 5 ? [
            'key' => 'entregas', 'label' => 'Mensajes sin entregar (24 h)',
            'level' => $ndPct > 30 ? 'bad' : ($ndPct > 15 ? 'warn' : 'ok'),
            'value' => $notDelivered . ' de ' . $ackKnown . ' quedaron con un tilde (' . self::pct($ndPct) . ')',
            'tip' => $ndPct > 15 ? 'Mensajes que no llegan pueden ser contactos que bloquearon el numero o telefonos apagados. Si sube, es una mala senal.' : '',
        ] : [
            'key' => 'entregas', 'label' => 'Mensajes sin entregar (24 h)', 'level' => 'na',
            'value' => 'Sin datos suficientes', 'tip' => '',
        ];

        // ---- 4. Escribirle a gente que no escribio (lo que mas penaliza WhatsApp)
        $cold = 0; $withOut = 0; $replied = 0; $replyBase = 0;
        foreach ($conv as $x) {
            if ($x['out'] === 0) { continue; }
            $withOut++;
            if ($x['in'] === 0) { $cold++; }
            if ($x['foAge'] > 7200) {   // se les da 2 horas para contestar
                $replyBase++;
                if ($x['li'] > $x['fo']) { $replied++; }
            }
        }
        $checks[] = [
            'key' => 'iniciadas', 'label' => 'Conversaciones iniciadas por la empresa (7 dias)',
            'level' => $cold === 0 ? 'ok' : ($withOut > 0 && $cold / $withOut > 0.1 || $cold > 20 ? 'bad' : 'warn'),
            'value' => $cold === 0 ? 'Ninguna: todos los que recibieron mensajes habian escrito antes' : $cold . ' persona(s) recibieron mensajes sin haber escrito en la semana',
            'tip' => $cold > 0 ? 'Escribirle primero a quien no te escribio (avisos, cobranzas, campanas) es lo que mas reportes y bloqueos genera. Hacelo solo con clientes que esperan el mensaje.' : '',
        ];

        // ---- 5. Respuesta de los clientes
        $repPct = $replyBase > 0 ? $replied / $replyBase * 100 : 100;
        $checks[] = $replyBase >= 5 ? [
            'key' => 'respuesta', 'label' => 'Clientes que contestan (7 dias)',
            'level' => $repPct < 20 ? 'bad' : ($repPct < 35 ? 'warn' : 'ok'),
            'value' => $replied . ' de ' . $replyBase . ' conversaciones (' . self::pct($repPct) . ') siguieron hablando despues de la primera respuesta',
            'tip' => $repPct < 35 ? 'Muchos mensajes que nadie contesta se parecen al spam. Respuestas mas cortas y una sola pregunta por mensaje ayudan.' : '',
        ] : [
            'key' => 'respuesta', 'label' => 'Clientes que contestan (7 dias)', 'level' => 'na',
            'value' => 'Sin datos suficientes', 'tip' => '',
        ];

        // ---- 6. Enviados contra recibidos
        $ratio = $in24 > 0 ? $out24 / $in24 : ($out24 > 0 ? 99 : 0);
        $checks[] = [
            'key' => 'proporcion', 'label' => 'Enviados por cada recibido (24 h)',
            'level' => $out24 < 10 ? 'ok' : ($ratio > 2.5 ? 'bad' : ($ratio > 1.5 ? 'warn' : 'ok')),
            'value' => $out24 . ' enviados / ' . $in24 . ' recibidos' . ($in24 > 0 ? ' (' . number_format($ratio, 1, ',', '') . ' por cada uno)' : ''),
            'tip' => $ratio > 1.5 && $out24 >= 10 ? 'Una atencion normal manda menos de lo que recibe. Mensajes largos partidos en muchos pedazos o avisos masivos suben este numero.' : '',
        ];

        // ---- 7. Ritmo: picos por minuto y salto de volumen
        $peakMin = $perMin ? max($perMin) : 0;
        $peakHour = $perHour ? max($perHour) : 0;
        $limit = max(1, (int) Config::get('AI_MAX_SENDS_PER_MINUTE', '12'));
        $prev = array_slice($perDay, 1);
        $avg = array_sum($prev) / 6;
        $spike = $perDay[0] >= 50 && $avg > 0 && $perDay[0] > 3 * $avg;
        $checks[] = [
            'key' => 'ritmo', 'label' => 'Ritmo de envio (24 h)',
            'level' => $peakMin > $limit * 2 || ($perDay[0] >= 50 && $avg > 0 && $perDay[0] > 5 * $avg) ? 'bad' : ($peakMin > $limit || $spike ? 'warn' : 'ok'),
            'value' => 'Pico: ' . $peakMin . ' por minuto y ' . $peakHour . ' por hora · hoy ' . $perDay[0] . ' (promedio diario ' . (int) round($avg) . ')',
            'tip' => $spike ? 'El volumen salto de golpe respecto de los dias anteriores: los saltos bruscos llaman la atencion. Si es un aviso masivo, repartilo en varias horas.'
                : ($peakMin > $limit ? 'Hubo rafagas por encima del tope de la IA (' . $limit . ' por minuto): seguramente envios de operadores o avisos masivos.' : ''),
        ];

        // ---- 8. Calentamiento del numero recien vinculado
        $linked = (string) (Db::val("SELECT v FROM app_state WHERE k = 'wa_linked_at'") ?? '');
        $linkedTs = preg_match('/^\d{4}-/', $linked) ? (int) strtotime($linked . ' UTC') : 0;
        $warm = null;
        if ($linkedTs > 0 && $now - $linkedTs < self::WARMUP_DAYS * 86400) {
            $day = intdiv($now - $linkedTs, 86400) + 1;
            $allow = self::warmupAllowance($day);
            $warm = ['day' => $day, 'allowance' => $allow, 'sent' => $out24];
            $checks[] = [
                'key' => 'calentamiento', 'label' => 'Numero recien vinculado',
                'level' => $out24 > 2 * $allow ? 'bad' : ($out24 > $allow ? 'warn' : 'ok'),
                'value' => 'Dia ' . $day . ' de ' . self::WARMUP_DAYS . ' · ' . $out24 . ' enviados en 24 h (sugerido hasta ' . $allow . ')',
                'tip' => $out24 > $allow ? 'Los primeros dias conviene que la IA atienda menos y que el resto lo tomen los operadores, para subir el volumen de a poco.' : '',
            ];
        }

        // ---- 9. Modo humano y horario
        $human = HumanMode::enabled();
        $hours = BusinessHours::config()['enabled'] ?? false;
        $checks[] = [
            'key' => 'humano', 'label' => 'Comportamiento humano',
            'level' => $human ? 'ok' : 'warn',
            'value' => ($human ? 'Modo humano activado' : 'Modo humano desactivado') . ' · ' . ($hours ? 'en linea solo en horario' : 'sin horario de atencion'),
            'tip' => !$human ? 'Activalo en Administracion > IA: respuestas instantaneas a toda hora son la marca tipica de un robot.'
                : (!$hours ? 'Cargando el horario de atencion, la cuenta figura desconectada fuera de horario.' : ''),
        ];

        // ---- Puntaje
        $score = 100;
        foreach ($checks as $c) {
            $score -= ['warn' => 10, 'bad' => 25][$c['level']] ?? 0;
        }
        if ($state !== 'open') {
            $score = min($score, $state === 'connecting' ? 60 : 30);
        }
        $score = max(0, $score);
        $level = $score >= 80 ? 'ok' : ($score >= 55 ? 'warn' : 'bad');
        $summary = [
            'ok' => 'Bien. No se ven senales de riesgo.',
            'warn' => 'Atencion: hay senales para corregir (mira los puntos en amarillo o rojo).',
            'bad' => 'Riesgo alto: conviene bajar el volumen de la IA y corregir los puntos en rojo cuanto antes.',
        ][$level];

        return [
            'at' => $now,
            'score' => $score,
            'level' => $level,
            'summary' => $summary,
            'state' => $state,
            'checks' => $checks,
            'warmup' => $warm,
            'ai_sent_24h' => $ai24,
        ];
    }

    /** Mensajes sugeridos por dia en el calentamiento: 20 el primer dia hasta 2000 el dia 14 (crecimiento parejo). */
    public static function warmupAllowance(int $day): int
    {
        $day = max(1, min(self::WARMUP_DAYS, $day));
        return (int) (round(20 * (100 ** (($day - 1) / (self::WARMUP_DAYS - 1))) / 10) * 10) ?: 20;
    }

    /**
     * Primer id de mensaje creado hace menos de $seconds (null si no hay). Busqueda binaria por clave primaria:
     * cada paso lee una sola fila, asi no se recorre la tabla completa (los ids crecen con el tiempo).
     */
    public static function idSince(int $seconds): ?int
    {
        $max = (int) (Db::val('SELECT MAX(id) FROM messages') ?? 0);
        if ($max === 0) {
            return null;
        }
        $limit = gmdate('Y-m-d H:i:s', time() - $seconds);
        $lastAt = (string) Db::val('SELECT created_at FROM messages WHERE id = ?', [$max]);
        if ($lastAt < $limit) {
            return null;   // nada en el periodo
        }
        $lo = 1; $hi = $max;
        for ($i = 0; $i < 64 && $lo < $hi; $i++) {
            $mid = intdiv($lo + $hi, 2);
            $r = Db::one('SELECT id, created_at FROM messages WHERE id >= ? ORDER BY id LIMIT 1', [$mid]);
            if ($r === null || (string) $r['created_at'] >= $limit) {
                $hi = $mid;
            } else {
                $lo = (int) $r['id'] + 1;
            }
        }
        return $lo;
    }

    private static function pct(float $p): string
    {
        return number_format($p, $p < 10 && $p > 0 ? 1 : 0, ',', '') . '%';
    }
}
