<?php
declare(strict_types=1);

/**
 * Estima las atenciones ANTERIORES a la instalacion del registro de atenciones (migracion 008), a partir del historial:
 *  - una atencion nueva empieza cuando el cliente escribe despues de EPISODE_IDLE_HOURS sin mensajes, o despues de que
 *    un operador marco la conversacion como resuelta;
 *  - se cuentan los mensajes del cliente, de la IA y de operadores, y si hubo derivacion de la IA en ese tramo.
 * Quedan marcadas como estimadas. Se puede correr varias veces: rehace solo las estimadas.
 *
 *   php bin/backfill-episodes.php
 */
require __DIR__ . '/../src/bootstrap.php';

use Chat\Core\Db;
use Chat\Services\Episodes;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$idle = Episodes::idleHours() * 3600;
// Solo antes de la primera atencion registrada de verdad (para no duplicar)
$limit = Db::val('SELECT MIN(opened_at) FROM conversation_episodes WHERE estimated = 0') ?? gmdate('Y-m-d H:i:s');
Db::exec('DELETE FROM conversation_episodes WHERE estimated = 1');

$total = 0;
foreach (Db::all('SELECT DISTINCT conversation_id FROM messages WHERE created_at < ?', [$limit]) as $c) {
    $cid = (int) $c['conversation_id'];
    $events = [];
    foreach (Db::all('SELECT created_at, direction, is_ai FROM messages WHERE conversation_id = ? AND created_at < ? ORDER BY created_at, id', [$cid, $limit]) as $m) {
        $events[] = ['t' => strtotime($m['created_at'] . ' UTC'), 'k' => $m['direction'] === 'in' ? 'in' : ((int) $m['is_ai'] ? 'ai' : 'op')];
    }
    foreach (Db::all("SELECT created_at, operator_id, body FROM internal_notes WHERE conversation_id = ? AND kind = 'system' AND created_at < ?
                      AND (body LIKE '%marco como resuelta%' OR body LIKE 'La IA derivo la conversacion a %') ORDER BY created_at", [$cid, $limit]) as $n) {
        if (str_contains($n['body'], 'marco como resuelta')) {
            $events[] = ['t' => strtotime($n['created_at'] . ' UTC'), 'k' => 'resolved', 'op' => $n['operator_id'] !== null ? (int) $n['operator_id'] : null];
        } elseif (preg_match('/^La IA derivo la conversacion a (\w+)/', $n['body'], $mm)) {
            $events[] = ['t' => strtotime($n['created_at'] . ' UTC'), 'k' => 'handoff', 'area' => $mm[1]];
        }
    }
    usort($events, static fn ($a, $b) => $a['t'] <=> $b['t']);

    $ep = null;
    $save = static function (?array $ep) use ($cid, $idle, &$total): void {
        if (!$ep) {
            return;
        }
        $closed = $ep['closed'] ?? ($ep['last'] + $idle <= time() ? $ep['last'] + $idle : null);
        Db::exec(
            'INSERT INTO conversation_episodes (conversation_id, opened_at, last_activity_at, first_response_at, closed_at, close_reason, closed_by, in_count, ai_count, op_count, handoff_area, estimated)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,1)',
            [$cid, gmdate('Y-m-d H:i:s', $ep['open']), gmdate('Y-m-d H:i:s', $ep['last']), $ep['first'] ? gmdate('Y-m-d H:i:s', $ep['first']) : null,
             $closed ? gmdate('Y-m-d H:i:s', $closed) : null, $closed ? ($ep['reason'] ?? 'idle') : null, $ep['by'] ?? null,
             $ep['in'], $ep['ai'], $ep['op'], $ep['area'] ?? null]
        );
        $total++;
    };
    foreach ($events as $e) {
        if ($ep && in_array($e['k'], ['in', 'ai', 'op'], true) && $e['t'] - $ep['last'] > $idle) {
            $save($ep);
            $ep = null;
        }
        if ($e['k'] === 'resolved') {
            if ($ep) {
                $ep['closed'] = max($e['t'], $ep['last']);
                $ep['reason'] = 'resolved';
                $ep['by'] = $e['op'];
                $save($ep);
                $ep = null;
            }
            continue;
        }
        if ($e['k'] === 'handoff') {
            if ($ep) {
                $ep['area'] = $e['area'];
            }
            continue;
        }
        if (!$ep) {
            if ($e['k'] === 'ai') {
                continue;
            }
            $ep = ['open' => $e['t'], 'last' => $e['t'], 'first' => null, 'in' => 0, 'ai' => 0, 'op' => 0];
        }
        $ep[$e['k']]++;
        $ep['last'] = max($ep['last'], $e['t']);
        if ($e['k'] !== 'in' && $ep['first'] === null) {
            $ep['first'] = $e['t'];
        }
    }
    $save($ep);
}
echo "Atenciones estimadas: $total (anteriores a " . $limit . " UTC).\n";
