<?php
declare(strict_types=1);

namespace Chat\Services;

use Chat\Core\ApiException;
use Chat\Core\Db;

/** Reportes de Administracion > Reportes. Las fechas del panel son de Argentina; en la base todo esta en UTC. */
final class Reports
{
    private const TZ = 'America/Argentina/Buenos_Aires';

    /** @return array{0:string,1:string} rango UTC [desde, hasta) a partir de fechas locales AAAA-MM-DD (inclusive) */
    public static function range(string $from, string $to): array
    {
        $tz = new \DateTimeZone(self::TZ);
        $f = \DateTimeImmutable::createFromFormat('!Y-m-d', $from, $tz);
        $t = \DateTimeImmutable::createFromFormat('!Y-m-d', $to, $tz);
        if (!$f || !$t || $t < $f) {
            throw new ApiException('Rango de fechas invalido.');
        }
        if ($f->diff($t)->days > 366) {
            throw new ApiException('El rango no puede superar un ano.');
        }
        $utc = new \DateTimeZone('UTC');
        return [$f->setTimezone($utc)->format('Y-m-d H:i:s'), $t->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s')];
    }

    public static function build(string $from, string $to): array
    {
        [$a, $b] = self::range($from, $to);
        $local = "DATE(CONVERT_TZ(%s, '+00:00', '-03:00'))";

        // Mensajes por dia
        $days = [];
        foreach (Db::all(
            'SELECT ' . sprintf($local, 'created_at') . " AS d,
                    SUM(direction = 'in') AS rin, SUM(direction = 'out' AND is_ai = 0) AS rop, SUM(direction = 'out' AND is_ai = 1) AS rai
             FROM messages WHERE created_at >= ? AND created_at < ? GROUP BY d ORDER BY d",
            [$a, $b]
        ) as $r) {
            $days[(string) $r['d']] = ['date' => (string) $r['d'], 'received' => (int) $r['rin'], 'sent_operators' => (int) $r['rop'], 'sent_ai' => (int) $r['rai'],
                'episodes' => 0, 'ai_resolved' => 0, 'handoff' => 0, 'operator' => 0];
        }

        // Atenciones abiertas en el rango
        $outcome = "CASE WHEN e.handoff_area IS NOT NULL THEN 'handoff' WHEN e.op_count > 0 THEN 'operator' WHEN e.ai_count > 0 THEN 'ai' ELSE 'none' END";
        $ep = ['total' => 0, 'open' => 0, 'ai_resolved' => 0, 'handoff' => 0, 'operator' => 0, 'no_reply' => 0, 'estimated' => 0];
        $areas = [];
        foreach (Db::all(
            'SELECT ' . sprintf($local, 'e.opened_at') . " AS d, $outcome AS outcome, e.closed_at IS NULL AS is_open, e.handoff_area, e.estimated, COUNT(*) AS n
             FROM conversation_episodes e WHERE e.opened_at >= ? AND e.opened_at < ? GROUP BY d, outcome, is_open, e.handoff_area, e.estimated",
            [$a, $b]
        ) as $r) {
            $n = (int) $r['n'];
            $ep['total'] += $n;
            $ep['estimated'] += (int) $r['estimated'] ? $n : 0;
            $d = (string) $r['d'];
            $days[$d] ??= ['date' => $d, 'received' => 0, 'sent_operators' => 0, 'sent_ai' => 0, 'episodes' => 0, 'ai_resolved' => 0, 'handoff' => 0, 'operator' => 0];
            $days[$d]['episodes'] += $n;
            if ((int) $r['is_open']) {
                $ep['open'] += $n;
                continue; // en curso: todavia no tienen resultado
            }
            match ($r['outcome']) {
                'ai' => [$ep['ai_resolved'] += $n, $days[$d]['ai_resolved'] += $n],
                'handoff' => [$ep['handoff'] += $n, $days[$d]['handoff'] += $n, $areas[$r['handoff_area']] = ($areas[$r['handoff_area']] ?? 0) + $n],
                'operator' => [$ep['operator'] += $n, $days[$d]['operator'] += $n],
                default => $ep['no_reply'] += $n,
            };
        }
        ksort($days);
        $closed = $ep['total'] - $ep['open'];
        $ep['ai_pct'] = $closed > 0 ? round($ep['ai_resolved'] * 100 / $closed, 1) : null;
        arsort($areas);
        $ep['handoff_areas'] = $areas;

        // Primera respuesta (minutos), segun quien respondio primero
        $fr = Db::one(
            "SELECT AVG(TIMESTAMPDIFF(SECOND, opened_at, first_response_at)) AS avg_s,
                    AVG(CASE WHEN op_count > 0 AND ai_count = 0 THEN TIMESTAMPDIFF(SECOND, opened_at, first_response_at) END) AS avg_op_s,
                    AVG(CASE WHEN ai_count > 0 THEN TIMESTAMPDIFF(SECOND, opened_at, first_response_at) END) AS avg_ai_s,
                    MAX(TIMESTAMPDIFF(SECOND, opened_at, first_response_at)) AS max_s
             FROM conversation_episodes WHERE opened_at >= ? AND opened_at < ? AND first_response_at IS NOT NULL AND estimated = 0",
            [$a, $b]
        ) ?? [];
        $sec = static fn ($v) => $v === null ? null : (int) round((float) $v);

        // Por operador
        $ops = Db::all(
            "SELECT o.id, o.name,
                    (SELECT COUNT(*) FROM messages m WHERE m.operator_id = o.id AND m.direction = 'out' AND m.created_at >= ? AND m.created_at < ?) AS sent,
                    (SELECT COUNT(DISTINCT m.conversation_id) FROM messages m WHERE m.operator_id = o.id AND m.direction = 'out' AND m.created_at >= ? AND m.created_at < ?) AS conversations,
                    (SELECT COUNT(*) FROM conversation_episodes e WHERE e.closed_by = o.id AND e.close_reason = 'resolved' AND e.closed_at >= ? AND e.closed_at < ?) AS resolved
             FROM operators o ORDER BY o.name",
            [$a, $b, $a, $b, $a, $b]
        );
        $ops = array_values(array_filter(array_map(static fn ($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'sent' => (int) $r['sent'],
            'conversations' => (int) $r['conversations'], 'resolved' => (int) $r['resolved']], $ops), static fn ($r) => $r['sent'] + $r['resolved'] > 0));

        $tot = ['received' => 0, 'sent_operators' => 0, 'sent_ai' => 0];
        foreach ($days as $d) {
            foreach ($tot as $k => $_) {
                $tot[$k] += $d[$k];
            }
        }
        return [
            'from' => $from, 'to' => $to,
            'messages' => $tot,
            'episodes' => $ep,
            'first_response' => ['avg_s' => $sec($fr['avg_s'] ?? null), 'avg_operator_s' => $sec($fr['avg_op_s'] ?? null), 'avg_ai_s' => $sec($fr['avg_ai_s'] ?? null), 'max_s' => $sec($fr['max_s'] ?? null)],
            'days' => array_values($days),
            'operators' => $ops,
            'idle_hours' => Episodes::idleHours(),
        ];
    }

    /** CSV (separado por punto y coma, para Excel en espanol) */
    public static function csv(array $r): string
    {
        $rows = [['Fecha', 'Mensajes recibidos', 'Enviados por operadores', 'Enviados por la IA', 'Atenciones', 'Resueltas por la IA', 'Derivadas por la IA', 'Atendidas por operadores']];
        foreach ($r['days'] as $d) {
            $rows[] = [$d['date'], $d['received'], $d['sent_operators'], $d['sent_ai'], $d['episodes'], $d['ai_resolved'], $d['handoff'], $d['operator']];
        }
        $rows[] = ['TOTAL', $r['messages']['received'], $r['messages']['sent_operators'], $r['messages']['sent_ai'], $r['episodes']['total'], $r['episodes']['ai_resolved'], $r['episodes']['handoff'], $r['episodes']['operator']];
        $rows[] = [];
        $rows[] = ['Operador', 'Mensajes enviados', 'Conversaciones en las que respondio', 'Atenciones que resolvio'];
        foreach ($r['operators'] as $o) {
            $rows[] = [$o['name'], $o['sent'], $o['conversations'], $o['resolved']];
        }
        $out = "\xEF\xBB\xBF";
        foreach ($rows as $row) {
            $out .= implode(';', array_map(static function ($v) {
                $v = (string) $v;
                if ($v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) && !is_numeric($v)) {
                    $v = "'" . $v; // evita formulas en Excel
                }
                return str_contains($v, ';') || str_contains($v, '"') || str_contains($v, "\n") ? '"' . str_replace('"', '""', $v) . '"' : $v;
            }, $row)) . "\r\n";
        }
        return $out;
    }
}
