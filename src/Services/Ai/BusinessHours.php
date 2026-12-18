<?php
declare(strict_types=1);

namespace Chat\Services\Ai;

use Chat\Core\ApiException;

/**
 * Horario de atencion de las personas (Administracion > IA > Horario de atencion).
 * Lo calcula el sistema, no la IA: si la IA deriva fuera de horario, se envia el mensaje configurado.
 * Se guarda como JSON en settings.ai_hours. Hora de Argentina.
 */
final class BusinessHours
{
    public const TZ = 'America/Argentina/Buenos_Aires';
    public const DAY_NAMES = ['domingo', 'lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado'];
    /** Varias versiones separadas por una linea con "---": se elige una al azar en cada envio. */
    public const DEFAULT_MESSAGE = "En este momento no tenemos agentes disponibles. Voy a transferir tu chat para que te respondan cuando vuelva a haber disponibilidad ({proximo}).\n---\nAhora estamos fuera del horario de atencion. Dejo tu consulta para que una persona del equipo te responda {proximo}.\n---\nGracias por escribirnos. En este momento no hay nadie del equipo disponible: te van a responder {proximo}.";

    /** @return array{enabled:bool, days:array<int,array<int,array{0:string,1:string}>>, closed:string[], message:string} */
    public static function config(): array
    {
        $raw = json_decode(AiSettings::get('ai_hours') ?: 'null', true);
        $raw = is_array($raw) ? $raw : [];
        try {
            return self::normalize($raw);
        } catch (ApiException $e) {
            return self::normalize(['enabled' => false]);
        }
    }

    /** Valida y normaliza lo que llega del panel. */
    public static function normalize(array $in): array
    {
        $days = [];
        for ($d = 0; $d <= 6; $d++) {
            $ranges = [];
            foreach (array_slice((array) (($in['days'] ?? [])[$d] ?? ($in['days'] ?? [])[(string) $d] ?? []), 0, 2) as $r) {
                $from = trim((string) ($r[0] ?? $r['from'] ?? ''));
                $to = trim((string) ($r[1] ?? $r['to'] ?? ''));
                if ($from === '' && $to === '') {
                    continue;
                }
                if (!self::validTime($from) || !self::validTime($to)) {
                    throw new ApiException('Horario invalido el ' . self::DAY_NAMES[$d] . ': usa el formato HH:MM.');
                }
                if ($to <= $from) {
                    throw new ApiException('El ' . self::DAY_NAMES[$d] . ' la hora de cierre tiene que ser posterior a la de apertura (' . $from . ' a ' . $to . ').');
                }
                $ranges[] = [$from, $to];
            }
            usort($ranges, static fn ($a, $b) => strcmp($a[0], $b[0]));
            if (count($ranges) === 2 && $ranges[1][0] < $ranges[0][1]) {
                throw new ApiException('El ' . self::DAY_NAMES[$d] . ' las dos franjas se superponen.');
            }
            $days[$d] = $ranges;
        }
        $closed = [];
        foreach ((array) ($in['closed'] ?? []) as $c) {
            $c = trim((string) $c);
            if ($c === '') {
                continue;
            }
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $c);
            if (!$dt || $dt->format('Y-m-d') !== $c) {
                throw new ApiException('Fecha cerrada invalida: ' . $c);
            }
            $closed[$c] = true;
        }
        $closed = array_keys($closed);
        sort($closed);
        $msg = trim((string) ($in['message'] ?? ''));
        if (mb_strlen($msg) > 2000) {
            throw new ApiException('Los mensajes de fuera de horario superan los 2000 caracteres.');
        }
        $enabled = !empty($in['enabled']) && $in['enabled'] !== '0';
        if ($enabled && !array_filter($days)) {
            throw new ApiException('Para activar el horario de atencion carga al menos un dia con horario.');
        }
        return ['enabled' => $enabled, 'days' => $days, 'closed' => array_slice($closed, 0, 120), 'message' => $msg !== '' ? $msg : self::DEFAULT_MESSAGE];
    }

    public static function toJson(array $cfg): string
    {
        return json_encode($cfg, JSON_UNESCAPED_UNICODE) ?: '';
    }

    private static function validTime(string $t): bool
    {
        return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) || $t === '24:00';
    }

    public static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone(self::TZ));
    }

    /** Hay personas atendiendo ahora. Sin horario cargado (o desactivado) siempre se considera abierto. */
    public static function isOpen(?\DateTimeImmutable $at = null, ?array $cfg = null): bool
    {
        $cfg ??= self::config();
        if (!$cfg['enabled']) {
            return true;
        }
        $at = ($at ?? self::now())->setTimezone(new \DateTimeZone(self::TZ));
        if (in_array($at->format('Y-m-d'), $cfg['closed'], true)) {
            return false;
        }
        $hm = $at->format('H:i');
        foreach ($cfg['days'][(int) $at->format('w')] ?? [] as [$from, $to]) {
            if ($hm >= $from && $hm < $to) {
                return true;
            }
        }
        return false;
    }

    /** Proxima apertura (hasta 21 dias adelante), o null. */
    public static function nextOpening(?\DateTimeImmutable $at = null, ?array $cfg = null): ?\DateTimeImmutable
    {
        $cfg ??= self::config();
        $at = ($at ?? self::now())->setTimezone(new \DateTimeZone(self::TZ));
        for ($i = 0; $i <= 21; $i++) {
            $day = $at->modify('+' . $i . ' day')->setTime(0, 0);
            if (in_array($day->format('Y-m-d'), $cfg['closed'], true)) {
                continue;
            }
            foreach ($cfg['days'][(int) $day->format('w')] ?? [] as [$from]) {
                [$h, $m] = array_map('intval', explode(':', $from));
                $open = $day->setTime($h, $m);
                if ($open > $at) {
                    return $open;
                }
            }
        }
        return null;
    }

    /** "hoy a las 16:00", "manana a las 08:00", "el lunes a las 08:00", "el 05/01 a las 08:00". */
    public static function describeOpening(?\DateTimeImmutable $open, ?\DateTimeImmutable $at = null): string
    {
        if (!$open) {
            return 'cuando vuelva a haber disponibilidad';
        }
        $at = ($at ?? self::now())->setTimezone(new \DateTimeZone(self::TZ));
        $days = (int) $at->setTime(0, 0)->diff($open->setTime(0, 0))->days;
        $when = match (true) {
            $days === 0 => 'hoy',
            $days === 1 => 'mañana',
            $days < 7 => 'el ' . str_replace('miercoles', 'miércoles', str_replace('sabado', 'sábado', self::DAY_NAMES[(int) $open->format('w')])),
            default => 'el ' . $open->format('d/m'),
        };
        return $when . ' a las ' . $open->format('H:i');
    }

    /** Mensaje para el cliente cuando la IA deriva fuera de horario. */
    public static function closedMessage(?\DateTimeImmutable $at = null, ?array $cfg = null): string
    {
        $cfg ??= self::config();
        $next = self::describeOpening(self::nextOpening($at, $cfg), $at);
        $variants = array_values(array_filter(array_map('trim', preg_split('/^\s*-{3,}\s*$/m', $cfg['message']) ?: []), static fn ($v) => $v !== ''));
        $msg = str_replace('{proximo}', $next, $variants ? $variants[array_rand($variants)] : $cfg['message']);
        return trim(preg_replace('/\s*\(\s*\)/u', '', $msg) ?? $msg);
    }

    /** Texto del horario para el prompt de la IA ("lunes a viernes 08:00 a 12:00 y 16:00 a 20:00; sabado ..."). */
    public static function describe(?array $cfg = null): string
    {
        $cfg ??= self::config();
        $parts = [];
        foreach ([1, 2, 3, 4, 5, 6, 0] as $d) {
            $r = $cfg['days'][$d] ?? [];
            $parts[] = self::DAY_NAMES[$d] . ': ' . ($r ? implode(' y ', array_map(static fn ($x) => $x[0] . ' a ' . $x[1], $r)) : 'cerrado');
        }
        $txt = implode('; ', $parts);
        $future = array_values(array_filter($cfg['closed'], static fn ($c) => $c >= self::now()->format('Y-m-d')));
        if ($future) {
            $txt .= '. Cerrado tambien: ' . implode(', ', array_map(static fn ($c) => substr($c, 8, 2) . '/' . substr($c, 5, 2), array_slice($future, 0, 15)));
        }
        return $txt;
    }
}
